<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Export;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Invoice\InvoiceContext;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Payments\PaymentPoster;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFinaFakturoid\Routing\RouteDecision;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Subjects\SubjectMatch;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Issues the invoice of an order and posts its payments (spec §10.3, §12.1), for every trigger:
 *
 * 1. the order goes to its routed connection only;
 * 2. an order with a proforma gets no invoice here (rule 4; the proforma is paid instead, FK08): review PROFORMA_OPEN;
 * 3. an order whose invoice exists goes straight to its payment;
 * 4. a capture issues the invoice only under `on_payment`, when it is no deposit and the captures of other providers
 *    cover the order total; otherwise it parks on the order subject (AWAITING_INVOICE, AWAITING_FULL_PAYMENT) and is
 *    woken when the invoice's K44 document is recorded, then posted as its own payment;
 * 5. subject, line links, payload (InvoiceBuilder), `invoice.create` with adoption (InvoiceIssuer), the reference and
 *    the route pin;
 * 6. the K44 document and the PDF as issued, then the payment.
 */
final class InvoiceExporter
{
    public const ON_PAYMENT = 'on_payment';
    public const ON_STATUS = 'on_status';
    public const MANUAL = 'manual';

    /** @param \Closure(OrderSnapshot): list<PaymentRecord> $payments the order's Finance payments, none without Finance */
    public function __construct(
        private readonly Router $router,
        private readonly SubjectResolver $subjects,
        private readonly LineItems $items,
        private readonly InvoiceBuilder $builder,
        private readonly InvoiceIssuer $issuer,
        private readonly OrderReferences $references,
        private readonly DocumentRecorder $documents,
        private readonly PaymentPoster $payments,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly \Closure $financePayments,
    ) {
    }

    /**
     * @return array<string, mixed> the delivery receipt: `skipped`, or the invoice, its K44 document and the payment
     * @throws FakturoidException
     */
    public function export(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?Capture $capture = null, ?\DateTimeImmutable $triggerAt = null): array
    {
        $route = $this->router->route($order);
        $invoice = $this->references->invoice($connection, $order);

        if ($invoice !== null) {
            $this->ensurePinned($connection, $order, $route);
        } elseif (!$route->isFor($connection)) {
            return ['skipped' => 'other_connection', 'connection_id' => $route->connectionId];
        }

        if ($invoice === null && $this->references->proforma($connection, $order) !== null) {
            throw new ReviewRequired(ReviewRequired::PROFORMA_OPEN, "Order {$order->localId} has a Fakturoid proforma; its payment belongs on the proforma, and no second invoice is issued.",
                SubjectResolver::orderKey($order), ['order_local_id' => $order->localId]);
        }

        $receipt = [];

        if ($invoice === null) {
            if ($capture !== null) {
                $this->mayIssue($connection, $order, $capture);
            }

            // Pinned before the create: a route that changed meanwhile cannot let two connections issue.
            $this->ensurePinned($connection, $order, $route);
            [$invoice, $drift] = $this->issue($connection, $order, $client, $trigger, $capture, $triggerAt);
            $receipt += array_filter(['drift_minor' => $drift], static fn ($v) => $v !== null && $v !== 0);
        }

        $documentId = $this->references->documentId($connection, $order);
        $pdf = null;

        if ($documentId === null) {
            ['document_id' => $documentId, 'pdf' => $pdf] = $this->documents->record($connection, $order, $invoice, $client);
        } else {
            // A document recorded earlier whose PDF never arrived gets its job again.
            $pdf = $this->documents->ensurePdf($connection, $order, $invoice, $documentId);
        }

        $receipt = ['invoice_id' => $invoice->id, 'number' => $invoice->number, 'document_id' => $documentId] + $receipt + array_filter(['adopted' => $invoice->adopted ?: null, 'pdf' => $pdf]);

        if ($capture !== null) {
            if ($this->documents->pdfPending($connection, $order, $documentId)) {
                throw new WaitingFor(WaitingFor::AWAITING_PDF, "The PDF of Fakturoid invoice {$invoice->number} is not kept yet; the payment of order {$order->localId} is posted once it is, so the PDF stays the invoice as issued.",
                    [DocumentRecorder::pdfSubject($connection->id(), $invoice->id)]);
            }

            // An intent from an earlier attempt goes through the poster whatever is left now: it may have landed.
            $posted = $this->payments->post($connection, $order, $invoice, $capture, $client, $this->remaining($order, $capture));

            if (isset($posted['skipped'])) {
                return $receipt + ['payment_skipped' => $posted['skipped']];
            }

            $this->documents->linkPayment($documentId, $capture->paymentId);
            $receipt['payment_id'] = $posted['payment_id'];

            if ($posted['adopted']) {
                $receipt['payment_adopted'] = true;
            }
        }

        return $receipt;
    }

    /**
     * The order is pinned to this connection before its invoice is created, and an invoice found here ensures the pin
     * (one written by an older version only after the create may be missing). A pin to another connection is a
     * review, never moved, and nothing is issued.
     *
     * @throws ReviewRequired ROUTE_PIN_CONFLICT
     */
    private function ensurePinned(Connection $connection, OrderSnapshot $order, RouteDecision $route): void
    {
        if (!$route->pinned) {
            try {
                $route = $this->router->pin($order, new RouteDecision($connection->id(), $route->isFor($connection) ? $route->rule : 'invoice'));
            } catch (ReferenceException) {
                // Another connection pinned the order since it was routed.
                $route = $this->router->route($order);
            }
        }

        if (!$route->isFor($connection)) {
            throw new ReviewRequired(ReviewRequired::ROUTE_PIN_CONFLICT, "Order {$order->localId} is pinned to Fakturoid connection {$route->connectionId}, not this one; nothing was issued here and the pin was not moved.",
                SubjectResolver::orderKey($order), ['order_local_id' => $order->localId, 'connection_id' => $connection->id(), 'pinned_connection_id' => $route->connectionId]);
        }
    }

    /**
     * @throws WaitingFor when the capture must not issue the invoice
     * @throws OrderRefused CURRENCY_MISMATCH
     */
    private function mayIssue(Connection $connection, OrderSnapshot $order, Capture $capture): void
    {
        $wakeOn = [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]];
        $trigger = (string) $this->settings->get($connection, 'invoice.trigger', self::ON_PAYMENT);

        if ($trigger !== self::ON_PAYMENT) {
            throw new WaitingFor(WaitingFor::AWAITING_INVOICE, "Invoices of this connection are issued {$trigger}; the payment of order {$order->localId} is posted once its invoice exists.", $wakeOn);
        }

        if ($capture->money->currency !== $order->currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The capture is in {$capture->money->currency} and order {$order->localId} in {$order->currency}.");
        }

        if ($capture->ledgerKind === Capture::DEPOSIT) {
            throw new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "A deposit never issues the invoice; the deposit on order {$order->localId} is posted once the final payment issues it.", $wakeOn);
        }

        // `final` is no proof of the amount: without Finance only this capture counts.
        $covered = $this->covered($order, $capture);

        if ($covered === null) {
            throw $this->unknownSum($order);
        }

        if ($covered < $order->total->amount_minor) {
            throw new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "The captures of order {$order->localId} cover {$covered} of {$order->total->amount_minor} minor units; the invoice waits for the full payment.", $wakeOn);
        }
    }

    /**
     * The capture's Finance payment, captured less refunded (what all its captures may post together); null when
     * Finance has no record of it. A refund after posting is FK09's.
     */
    private function remaining(OrderSnapshot $order, Capture $capture): ?int
    {
        if ($capture->financePaymentId === null) {
            return null;
        }

        $all = ($this->financePayments)($order);

        // Too many records to read: what is left of the payment is not known, and posting it whole could be wrong.
        if ($all === null) {
            throw $this->unknownSum($order);
        }

        foreach ($all as $p) {
            if ($p->id === $capture->financePaymentId && $p->currency === $capture->money->currency) {
                return max(0, $p->capturedMinor - $p->refundedMinor);
            }
        }

        return null;
    }

    private function unknownSum(OrderSnapshot $order): WaitingFor
    {
        return new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "Order {$order->localId} has more payment records in aFina Finance than are read (" . (OrderPayments::PAGE * OrderPayments::MAX_PAGES)
            . '); their sum is not known, so nothing is issued or posted automatically. Issue the invoice with fakturoid:invoice and record the payment in Fakturoid by hand.',
            [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);
    }

    /** The captured sum of the order less refunds, by other providers than Fakturoid, in its currency; null: not known. */
    private function covered(OrderSnapshot $order, Capture $capture): ?int
    {
        $all = ($this->financePayments)($order);

        if ($all === null) {
            return null;
        }

        $records = array_values(array_filter($all,
            static fn (PaymentRecord $p) => $p->provider !== 'fakturoid' && $p->currency === $order->currency));
        $sum = array_sum(array_map(static fn (PaymentRecord $p) => max(0, $p->capturedMinor - $p->refundedMinor), $records));
        $listed = $capture->financePaymentId !== null && in_array($capture->financePaymentId, array_map(static fn (PaymentRecord $p) => $p->id, $records), true);

        if (!$listed && $capture->money->currency === $order->currency) {
            $sum += $capture->money->amount_minor;
        }

        return $sum;
    }

    /**
     * @return array{IssuedInvoice, ?int} the invoice and the drift of Fakturoid's total from the order total (created only)
     * @throws FakturoidException
     */
    private function issue(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt): array
    {
        $match = $this->subjects->resolve($connection, $order, $client);
        $links = [];

        foreach ($order->lines as $line) {
            $link = $this->items->link($connection, $order->source, $line, $client);

            if ($link !== []) {
                $links[$line->lineKey] = $link;
            }
        }

        $draft = $this->builder->build($connection, $order, new InvoiceContext(
            subjectId: $match->subjectId,
            now: $this->clock->now(),
            paymentDate: $capture?->paidAt,
            triggerDate: $triggerAt ?? $capture?->paidAt,
            trigger: $trigger,
            paymentMethodCode: $capture?->methodCode,
            links: $links,
            sharedSubject: $match->via === SubjectMatch::CATCH_ALL,
        ));

        try {
            $invoice = $this->issuer->issue($connection, $order, $draft, $client);
        } catch (ValidationFailed $e) {
            if ($e->errorCode === 'VALIDATION_SUBJECT_ID' && $match->via === SubjectMatch::REFERENCE) {
                throw $this->subjects->staleReference($order, $match->subjectId);
            }

            throw $e;
        }

        $this->references->attachInvoice($connection, $order, $invoice);

        return [$invoice, $invoice->adopted || $invoice->totalMinor === null ? null : $invoice->totalMinor - $draft->total->amount_minor];
    }
}
