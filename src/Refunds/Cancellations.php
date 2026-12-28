<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Invoice\IssueIntent;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Cancels Fakturoid documents (spec §13.2, §13.3; A.22). Documents are never deleted: deleting releases their number
 * (A.23; LB-CZ-ACC-NO-DELETE).
 *
 * - **cancel()**: `document.cancel`, a financial write. The document is read first (cancelled already → done), then
 *   `fire.json?event=cancel`; Fakturoid's refusal (403, 422) is the review CANCEL_REFUSED. Recovery reads the document.
 *   Its K44 document becomes `cancelled` at once; the inbound side finds nothing left to do.
 * - **order()**: what a cancelled order does to its documents, each read afresh, so a repeat changes nothing:
 *   - a proforma without payments or tax documents is cancelled; with them it is CANCEL_WITH_PAYMENTS (money goes back
 *     first), or nothing when the order's invoice is paid (the refund decides);
 *   - an unpaid invoice: cancelled for a non-VAT payer (LB-CZ-VAT-NON-PAYER), corrected in full for a VAT payer
 *     (`invoice.cancel_mode = correction`, LB-CZ-VAT-42) or CANCEL_NEEDS_DECISION (`review`);
 *   - a paid invoice: nothing (the refund decides); a partly paid one or a final invoice that settles advances:
 *     CANCEL_WITH_PAYMENTS;
 *   - an unpaid invoice corrected already: done when the correction is the cancel's or takes back the whole invoice;
 *     a partial refund's correction is CORRECTION_EXISTS (one correction per invoice: a person corrects the rest), and
 *     aFina's ledger holds the rest blocked (Corrections::holdCancelRest()) until its outcome is documented;
 *   - an unpaid document of an order with a Finance payment: money captured (also in part) is CANCEL_WITH_PAYMENTS; one
 *     only pending or unknown, such as an abandoned checkout, is waited for (AWAITING_PAYMENT_OUTCOME), and once the
 *     wait is over without an outcome a person decides (CANCEL_PAYMENT_UNSETTLED).
 * - **ask()**: a cancellation not known to be fresh (CancellationOrigins) writes nothing; a person is asked once.
 */
final class Cancellations
{
    public const SCOPE = 'fakturoid.document.cancel';

    /** The reviews that ask a person about the documents of a cancelled order. */
    private const ASKED = [ReviewRequired::CANCEL_UNCONFIRMED, ReviewRequired::CANCEL_WITH_PAYMENTS, ReviewRequired::CANCEL_PAYMENT_UNSETTLED,
        ReviewRequired::CANCEL_REFUSED, ReviewRequired::CANCEL_NEEDS_DECISION];

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly OrderReferences $references,
        private readonly Corrections $corrections,
        private readonly DocumentQueries $queries,
        private readonly DocumentRegistry $registry,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?IssueIntents $intents = null,
        /** @var (\Closure(OrderSnapshot): ?list<PaymentRecord>)|null the order's Finance payments; null: not checked */
        private readonly ?\Closure $financePayments = null,
    ) {
    }

    /** Whether the order has an invoice or a proforma referenced in the connection. */
    public function concerns(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        return $this->references->hasDocuments($connection, $orderSource, $orderLocalId);
    }

    /** Whether the order's proforma is referenced in the connection, so order() settles it. */
    public function hasProforma(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        return $this->references->has($connection, $orderSource, $orderLocalId, OrderReferences::ROLE_PROFORMA);
    }

    /** Whether an invoice of the order may be in Fakturoid without its reference attached yet: its create is in flight. */
    public function invoiceInFlight(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        if ($this->intents === null || $this->references->has($connection, $orderSource, $orderLocalId, OrderReferences::ROLE_INVOICE)) {
            return false;
        }

        foreach ([InvoiceIssuer::INVOICE, InvoiceIssuer::FINAL] as $type) {
            if ($this->intents->mayExist($connection->id(), $orderSource, $orderLocalId, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param (\Closure(): bool)|null $stillCancelled reads the order afresh: false when it was restored or deleted since; asked right before every write
     * @param bool $waitOver the wait for an open payment has reached its deadline: a review instead of another wait
     * @return array<string, mixed> per document: `invoice`, `proforma` receipts
     * @throws WaitingFor AWAITING_PAYMENT_OUTCOME
     * @throws FakturoidException
     */
    public function order(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $day, ?\Closure $stillCancelled = null, bool $waitOver = false): array
    {
        $receipt = [];
        $invoicePaid = false;
        $invoice = $this->references->invoice($connection, $order);
        $proforma = $this->references->issuedProforma($connection, $order);

        // Not arrow functions: the invoice step tells the proforma step by reference whether the invoice is paid.
        if ($invoice !== null) {
            $receipt['invoice'] = $this->settle($connection, $order, function () use ($connection, $order, $invoice, $client, $day, $stillCancelled, $waitOver, &$invoicePaid): array {
                return $this->invoice($connection, $order, $invoice, $client, $day, $invoicePaid, $stillCancelled, $waitOver);
            });
        }

        if ($proforma !== null) {
            try {
                $receipt['proforma'] = $this->settle($connection, $order, function () use ($connection, $order, $proforma, $client, $stillCancelled, $waitOver, &$invoicePaid): array {
                    return $this->proforma($connection, $order, $proforma, $client, $invoicePaid, $stillCancelled, $waitOver);
                });
            } catch (WaitingFor $e) {
                // A person already decides on the order's invoice: every recheck of a wait would raise that review again.
                if (!isset($receipt['invoice']['review'])) {
                    throw $e;
                }

                $receipt['proforma'] = ['skipped' => 'invoice_review', 'proforma_id' => $proforma->id];
            }
        }

        if ($receipt === []) {
            return ['skipped' => 'no_documents'];
        }

        $open = array_filter($receipt, static fn (array $r) => isset($r['review']) || ($r['skipped'] ?? null) === 'order_not_cancelled');

        // The payment settled after the wait had ended, or an old cancelled order was restored and cancelled afresh.
        foreach ($open === [] ? [ReviewRequired::CANCEL_PAYMENT_UNSETTLED, ReviewRequired::CANCEL_UNCONFIRMED] : [] as $code) {
            if (($late = $this->reviews->findOpen($connection->id(), $code, SubjectResolver::orderKey($order))) !== null) {
                $this->reviews->resolve($late->id, 'afinafakturoid', 'The order\'s documents followed its cancellation.');
            }
        }

        return $receipt;
    }

    /** When the correction of the cancelled order was sent, while it is not attached yet; null when none is in flight. */
    public function correctionSentAt(Connection $connection, OrderSnapshot $order): ?Carbon
    {
        $intent = $this->sentCorrection($connection, $order);

        // Written from the Clock, so in UTC (InvoiceIssuer::create()).
        return $intent?->sentAt === null ? null : Carbon::parse($intent->sentAt, 'UTC');
    }

    /** The day (YYYY-MM-DD) that correction was sent with; null when none is in flight, or it was sent before the day was kept. */
    public function correctionSentDay(Connection $connection, OrderSnapshot $order): ?string
    {
        $intent = $this->sentCorrection($connection, $order);
        $day = $intent?->sentAt === null ? null : ($intent->terms[Corrections::SENT_DAY] ?? null);

        return is_string($day) ? $day : null;
    }

    private function sentCorrection(Connection $connection, OrderSnapshot $order): ?IssueIntent
    {
        return $this->references->correction($connection, $order) !== null ? null
            : $this->intents?->find($connection->id(), Corrections::operationKey($connection, $order, Corrections::CANCEL));
    }

    /**
     * A cancellation not known to be fresh: the review CANCEL_UNCONFIRMED when a document of the order is still live,
     * once per cancellation, also after a person closed it, and not next to another review of the same one.
     *
     * @param Carbon|null $at when the order was cancelled; null when not known
     * @return array<string, mixed>
     * @throws FakturoidException
     */
    public function ask(Connection $connection, OrderSnapshot $order, FakturoidClient $client, ?Carbon $at): array
    {
        $subject = SubjectResolver::orderKey($order);

        foreach (self::ASKED as $code) {
            if (($ids = $this->reviews->idsSince($connection->id(), $code, $subject, $at)) !== []) {
                return ['skipped' => 'asked', 'review_id' => end($ids)];
            }
        }

        if (($live = $this->live($connection, $order, $client)) === []) {
            return ['skipped' => 'no_live_document'];
        }

        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::CANCEL_UNCONFIRMED, $subject, [
            'document_ids' => $live, 'reason' => $at === null ? 'earlier_status_unknown' : 'cancelled_earlier',
            'cancelled_on' => $at?->copy()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'),
        ]);

        return ['review' => ReviewRequired::CANCEL_UNCONFIRMED, 'review_id' => $item->id];
    }

    /** @return list<int> the order's invoice and proforma a cancellation would still have to do something about */
    private function live(Connection $connection, OrderSnapshot $order, FakturoidClient $client): array
    {
        $live = [];
        $paid = false;

        if (($issued = $this->references->invoice($connection, $order)) !== null) {
            $invoice = (array) $client->get("invoices/{$issued->id}.json")->data;
            $paid = ($invoice['status'] ?? null) === 'paid';
            $correction = $this->references->correction($connection, $order);

            if (self::cancelled($invoice)) {
                $this->lifecycle($connection, $issued->id);
            } elseif (!$paid && ($correction === null || !$this->correctsAll($connection, $order, $issued, $invoice, $correction))) {
                $live[] = $issued->id;
            }
        }

        if (($issued = $this->references->issuedProforma($connection, $order)) !== null) {
            $proforma = (array) $client->get("invoices/{$issued->id}.json")->data;

            if (self::cancelled($proforma)) {
                $this->lifecycle($connection, $issued->id);
            } elseif (!$paid || (($proforma['status'] ?? null) !== 'paid' && ($proforma['payments'] ?? []) === [])) {
                $live[] = $issued->id;
            }
        }

        return $live;
    }

    /**
     * Cancels one document: `['cancelled' => id]` (`existing` when Fakturoid had it cancelled already).
     *
     * @throws ReviewRequired CANCEL_REFUSED
     * @throws FakturoidException
     */
    public function cancel(Connection $connection, OrderSnapshot $order, int $documentId, string $number, FakturoidClient $client): array
    {
        $refused = null;
        $result = $this->runner->run(
            new OperationRequest(
                idempotencyKey: InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/document.cancel/' . $documentId),
                class: OperationClass::FINANCIAL_WRITE,
                body: ['document_id' => $documentId, 'event' => 'cancel'],
                scope: self::SCOPE,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'invoice:' . $documentId,
                recovery: RecoveryStrategy::QUERY,
            ),
            function (OperationContext $context) use ($client, $order, $documentId, $number, &$refused): array {
                try {
                    if (self::cancelled((array) $client->get("invoices/{$documentId}.json")->data)) {
                        return ['cancelled' => $documentId, 'existing' => true];
                    }

                    $client->post("invoices/{$documentId}/fire.json", null, ['event' => 'cancel']);
                } catch (ValidationFailed|PolicyRefused $e) {
                    $refused = new ReviewRequired(ReviewRequired::CANCEL_REFUSED, "Fakturoid refused to cancel document {$number} ({$e->errorCode}); nothing was deleted or changed.",
                        SubjectResolver::orderKey($order), ['document_id' => $documentId, 'error' => strtolower($e->errorCode)]);

                    throw new OperationNotSentException($refused->getMessage());
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                return ['cancelled' => $documentId];
            },
            // A cancel cannot apply twice: not cancelled after a lost answer is safe to send again.
            static function (OperationContext $context) use ($client, $documentId): Recovery {
                try {
                    return self::cancelled((array) $client->get("invoices/{$documentId}.json")->data)
                        ? Recovery::found(['cancelled' => $documentId, 'existing' => true]) : Recovery::absent();
                } catch (FakturoidException $e) {
                    return Recovery::inconclusive($e->errorCode);
                }
            },
        );

        if (!$result->succeeded()) {
            throw $refused ?? new InDoubt("Whether Fakturoid cancelled document {$number} is not known yet; it is read again before anything is sent.");
        }

        $this->lifecycle($connection, $documentId);

        return array_filter(['cancelled' => $documentId, 'existing' => ($result->result['existing'] ?? false) ?: null]);
    }

    /** @param bool $paid set when the invoice is paid in full */
    private function invoice(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, FakturoidClient $client, string $day, bool &$paid, ?\Closure $stillCancelled, bool $waitOver): array
    {
        $invoice = (array) $client->get("invoices/{$issued->id}.json")->data;

        if (self::cancelled($invoice)) {
            $this->lifecycle($connection, $issued->id);

            return ['skipped' => 'cancelled', 'invoice_id' => $issued->id];
        }

        $paid = ($invoice['status'] ?? null) === 'paid';

        // Corrected already: its record (K44, PDF) is finished first, in case it stopped between the reference and the record.
        if (($correction = $this->references->correction($connection, $order)) !== null) {
            $recorded = $this->corrections->record($connection, $order, $correction, $client);
            $recorded += $this->corrections->recordCancelInLedger($connection, $order, $issued, $correction, $recorded, $invoice);

            // A partial refund's correction leaves the rest of an unpaid invoice due, and the invoice takes no second one:
            // aFina's ledger holds the rest blocked, until a person documents its outcome (CorrectionAdoptions).
            if (!$paid && !$this->correctsAll($connection, $order, $issued, $invoice, $correction)) {
                if ($this->corrections->holdCancelRest($connection, $order, $issued)) {
                    return ['skipped' => 'correction_documented', 'invoice_id' => $issued->id] + $recorded;
                }

                throw new ReviewRequired(ReviewRequired::CORRECTION_EXISTS, "Order {$order->localId} is cancelled, but the correction {$correction->number} of its unpaid Fakturoid invoice {$issued->number} takes back only a part; "
                    . 'one invoice takes one correction, so a person corrects the rest.', SubjectResolver::orderKey($order),
                    ['invoice_id' => $issued->id, 'correction_id' => $correction->id, 'order_source' => $order->source, 'order_local_id' => $order->localId,
                        'currency' => $issued->currency]);
            }

            return ['skipped' => 'corrected', 'invoice_id' => $issued->id] + $recorded;
        }

        if ($paid) {
            return ['skipped' => 'paid', 'invoice_id' => $issued->id];
        }

        if (($invoice['document_type'] ?? 'invoice') === InvoiceIssuer::FINAL || (is_array($invoice['payments'] ?? null) && $invoice['payments'] !== [])) {
            throw self::withPayments($order, $issued);
        }

        $this->moneyInFlight($order, $issued, $waitOver);

        $vatPayer = AccountSnapshots::vatPayer($connection)
            ?? throw new OrderRefused(OrderRefused::VAT_STATUS_UNKNOWN, 'The VAT status of the Fakturoid account is not known, so whether the invoice is cancelled or corrected is not known either.');

        // LB-CZ-VAT-NON-PAYER: a non-payer's invoice is no tax document; it is cancelled, not corrected.
        if (!$vatPayer) {
            if (!self::current($stillCancelled)) {
                return ['skipped' => 'order_not_cancelled', 'invoice_id' => $issued->id];
            }

            return ['invoice_id' => $issued->id] + $this->cancel($connection, $order, $issued->id, $issued->number, $client);
        }

        if ((string) $this->settings->get($connection, 'invoice.cancel_mode', 'correction') !== 'correction') {
            throw new ReviewRequired(ReviewRequired::CANCEL_NEEDS_DECISION, "Order {$order->localId} is cancelled and its unpaid Fakturoid invoice {$issued->number} is a VAT payer's: a person decides how it is corrected.",
                SubjectResolver::orderKey($order), ['invoice_id' => $issued->id]);
        }

        if (!self::current($stillCancelled)) {
            return ['skipped' => 'order_not_cancelled', 'invoice_id' => $issued->id];
        }

        // LB-CZ-VAT-42: a VAT payer's invoice is corrected in full, never cancelled.
        return ['invoice_id' => $issued->id] + $this->corrections->issue($connection, $order, $issued, $invoice, Corrections::CANCEL, Corrections::cancelLines($invoice),
            (string) ($invoice['vat_price_mode'] ?? 'without_vat'), $day, 'orders.cancel_reason', abs((int) ($issued->totalMinor ?? 0)), $client);
    }

    /** Whether the correction is the order's cancel or takes back the whole invoice (a full refund), within the rounding tolerance. */
    private function correctsAll(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, array $invoice, IssuedInvoice $correction): bool
    {
        if ($this->references->correctionRef($connection, $order) === Corrections::CANCEL) {
            return true;
        }

        $total = Decimal::minor($invoice['total'] ?? null, (string) ($invoice['currency'] ?? $issued->currency)) ?? $issued->totalMinor;
        $tolerance = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));

        return $total !== null && $correction->totalMinor !== null && abs($correction->totalMinor) >= abs($total) - $tolerance;
    }

    private function proforma(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, FakturoidClient $client, bool $invoicePaid, ?\Closure $stillCancelled, bool $waitOver): array
    {
        $proforma = (array) $client->get("invoices/{$issued->id}.json")->data;

        if (self::cancelled($proforma)) {
            $this->lifecycle($connection, $issued->id);

            // Also after a lost answer to the package's own cancel.
            return $this->closeHold($connection, $order, ['skipped' => 'cancelled', 'proforma_id' => $issued->id]);
        }

        $payments = is_array($proforma['payments'] ?? null) ? $proforma['payments'] : [];

        if ($payments !== [] || ($proforma['status'] ?? null) === 'paid') {
            if ($invoicePaid) {
                return ['skipped' => 'paid', 'proforma_id' => $issued->id];
            }

            throw self::withPayments($order, $issued);
        }

        $this->moneyInFlight($order, $issued, $waitOver);

        if (!self::current($stillCancelled)) {
            return ['skipped' => 'order_not_cancelled', 'proforma_id' => $issued->id];
        }

        return $this->closeHold($connection, $order, ['proforma_id' => $issued->id] + $this->cancel($connection, $order, $issued->id, $issued->number, $client));
    }

    /** A hold on a cancelled proforma has nothing left to hold (owner default 2026-12-08): closed, and named in the receipt. */
    private function closeHold(Connection $connection, OrderSnapshot $order, array $receipt): array
    {
        $hold = $this->reviews->findOpen($connection->id(), ReviewRequired::PROFORMA_ORDER_CHANGED, SubjectResolver::orderKey($order));

        if ($hold !== null) {
            $this->reviews->resolve($hold->id, 'afinafakturoid', 'The proforma was cancelled with its order.');
            $receipt['hold_closed'] = $hold->id;
        }

        return $receipt;
    }

    /** @param \Closure(): array<string, mixed> $step a review ends only its own document */
    private function settle(Connection $connection, OrderSnapshot $order, \Closure $step): array
    {
        try {
            return $step();
        } catch (ReviewRequired $e) {
            $item = $this->reviews->raise($connection->id(), $connection->environment(), $e->errorCode, $e->subjectKey, $e->details);

            return ['review' => $e->errorCode, 'review_id' => $item->id];
        }
    }

    private function lifecycle(Connection $connection, int $documentId): void
    {
        $document = $this->queries->findByExternal('fakturoid', $connection->id(), $connection->environment(), (string) $documentId);

        if ($document !== null && $document->status(DocumentStatus::LIFECYCLE) === DocumentStatus::ISSUED) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, $this->clock->now(), source: 'fakturoid'));
        }
    }

    /** A restored or deleted order (read afresh right before the write) is no cancellation any more. */
    private static function current(?\Closure $stillCancelled): bool
    {
        return $stillCancelled === null || $stillCancelled();
    }

    /**
     * The order's Finance payments that Fakturoid does not show yet. Money captured (also in part) and not given back:
     * a person decides once it is posted or refunded. A payment still open (created, which aFina records before it
     * asks the provider, pending, unknown) may yet bring money or,
     * like an abandoned checkout, end without any: its outcome is waited for, until $waitOver.
     *
     * @throws ReviewRequired CANCEL_WITH_PAYMENTS, CANCEL_PAYMENT_UNSETTLED
     * @throws WaitingFor AWAITING_PAYMENT_OUTCOME
     */
    private function moneyInFlight(OrderSnapshot $order, IssuedInvoice $document, bool $waitOver): void
    {
        if ($this->financePayments === null) {
            return;
        }

        $payments = ($this->financePayments)($order);

        // Too many payments to read: whether money is in flight is not known, and nothing is guessed.
        if ($payments === null || array_filter($payments, static fn (PaymentRecord $p) => match ($p->status) {
            PaymentStatus::PARTIALLY_CAPTURED => true,
            PaymentStatus::PENDING, PaymentStatus::UNKNOWN, PaymentStatus::FAILED, PaymentStatus::CREATED => false,
            default => $p->capturedMinor > $p->refundedMinor,
        }) !== []) {
            throw self::withPayments($order, $document);
        }

        $open = array_values(array_filter($payments, static fn (PaymentRecord $p) => in_array($p->status, [PaymentStatus::CREATED, PaymentStatus::PENDING, PaymentStatus::UNKNOWN], true)));

        if ($open === []) {
            return;
        }

        if ($waitOver) {
            throw new ReviewRequired(ReviewRequired::CANCEL_PAYMENT_UNSETTLED, "Order {$order->localId} is cancelled, but its payment {$open[0]->id} is still {$open[0]->status} and the wait for it is over; "
                . "Fakturoid document {$document->number} is left for a person.", SubjectResolver::orderKey($order), ['document_id' => $document->id, 'payment_id' => $open[0]->id, 'payment_status' => $open[0]->status]);
        }

        throw new WaitingFor(WaitingFor::AWAITING_PAYMENT_OUTCOME, "Order {$order->localId} is cancelled; Fakturoid document {$document->number} waits until payment {$open[0]->id} ({$open[0]->status}) fails, expires, is cancelled or arrives.", [
            ['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId],
            ...array_map(static fn (PaymentRecord $p) => ['source' => PaymentCaptured::SOURCE, 'entity_type' => PaymentCaptured::ENTITY, 'entity_id' => $p->id], $open),
        ]);
    }

    private static function withPayments(OrderSnapshot $order, IssuedInvoice $document): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::CANCEL_WITH_PAYMENTS, "Order {$order->localId} is cancelled, but Fakturoid document {$document->number} has payments or advances; the money goes back first, then a person cancels or corrects it.",
            SubjectResolver::orderKey($order), ['document_id' => $document->id]);
    }

    /** @param array<string, mixed> $document */
    private static function cancelled(array $document): bool
    {
        return ($document['status'] ?? null) === 'cancelled' || (is_string($document['cancelled_at'] ?? null) && $document['cancelled_at'] !== '');
    }
}
