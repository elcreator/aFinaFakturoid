<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * What a refund does in Fakturoid (spec §13.1). The order is found by its reference, never read through the
 * order port's checks: a refunded order is mostly cancelled. The invoice is read afresh, and:
 *
 * - no invoice: a proforma of the order is REFUND_ON_ADVANCE; an invoice that may exist, or an order of this
 *   connection still to be invoiced, parks the refund on the order (the invoice's K44 record wakes it; the kernel's
 *   park limit stands for "the order closed"); a cancelled, deleted or unknown order has `no_invoice`;
 * - a cancelled invoice: nothing; a final invoice that settles advances: REFUND_ON_ADVANCE; an invoice made after the
 *   refund: REFUND_BEFORE_INVOICE (it may carry the lower amount already);
 * - a non-VAT payer: a refund of the whole invoice cancels it, a partial one is PARTIAL_REFUND_NON_VAT
 *   (LB-CZ-VAT-NON-PAYER);
 * - a VAT payer: a correction (Corrections, LB-CZ-VAT-42) linked to the refund in K44, paid back on the refund's day
 *   when the invoice is paid in full (the refunded money had reached it).
 *
 * A bank transfer captured from Fakturoid (provider `fakturoid`) cannot be refunded through Finance yet (KR-17):
 * bankRefund() takes the operator's word for it and always raises REFUND_NOT_IN_SHOP.
 */
final class Refunds
{
    /** @param \Closure(OrderSnapshot): ?list<PaymentRecord> $financePayments the order's Finance payments; null: too many to read */
    public function __construct(
        private readonly OrderReader $orders,
        private readonly OrderReferences $references,
        private readonly Corrections $corrections,
        private readonly Cancellations $cancellations,
        private readonly IssueIntents $intents,
        private readonly Router $router,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly \Closure $financePayments,
    ) {
    }

    /**
     * @return array<string, mixed> the receipt
     * @throws FakturoidException
     */
    public function handle(Connection $connection, Refund $refund, FakturoidClient $client): array
    {
        $shop = $this->shopOrder($refund);
        $order = $shop ?? self::standIn($connection, $refund);
        $issued = $this->references->invoice($connection, $order);

        if ($issued === null) {
            return $this->noInvoice($connection, $order, $shop, $refund);
        }

        $invoice = (array) $client->get("invoices/{$issued->id}.json")->data;
        $base = ['invoice_id' => $issued->id, 'order_local_id' => $refund->orderLocalId];

        if (($invoice['status'] ?? null) === 'cancelled') {
            return $base + ['skipped' => 'invoice_cancelled'];
        }

        if (($invoice['document_type'] ?? 'invoice') === InvoiceIssuer::FINAL) {
            throw self::onAdvance($order, 'final_invoice');
        }

        $currency = strtoupper((string) ($invoice['currency'] ?? $issued->currency));

        if ($currency !== $refund->money->currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The refund is in {$refund->money->currency} and Fakturoid invoice {$issued->number} in {$currency}.");
        }

        $zone = $this->settings->timeZone($connection);
        $created = is_string($invoice['created_at'] ?? null) ? strtotime($invoice['created_at']) : false;
        // A refund by hand knows its day only: an invoice of the same day is not later than it.
        $later = $created !== false && ($refund->manual
            ? (new \DateTimeImmutable('@' . $created))->setTimezone($zone)->format('Y-m-d') > $refund->day($zone)
            : $created > $refund->refundedAt->getTimestamp());

        if ($later) {
            throw new ReviewRequired(ReviewRequired::REFUND_BEFORE_INVOICE, "Fakturoid invoice {$issued->number} was issued after the refund; whether it already carries the lower amount is for a person to check.",
                SubjectResolver::orderKey($order), ['invoice_id' => $issued->id, 'amount_minor' => $refund->money->amount_minor]);
        }

        $total = abs(Decimal::minor($invoice['total'] ?? null, $currency) ?? (int) $issued->totalMinor);

        if ($refund->money->amount_minor > $total) {
            throw new ReviewRequired(ReviewRequired::REFUND_EXCEEDS_INVOICE, "The refund of order {$order->localId} is larger than Fakturoid invoice {$issued->number}; no correction was issued.",
                SubjectResolver::orderKey($order), ['invoice_id' => $issued->id, 'amount_minor' => $refund->money->amount_minor, 'total_minor' => $total]);
        }

        $vatPayer = AccountSnapshots::vatPayer($connection)
            ?? throw new OrderRefused(OrderRefused::VAT_STATUS_UNKNOWN, 'The VAT status of the Fakturoid account is not known, so whether the refund corrects or cancels the invoice is not known either.');
        $day = $refund->day($zone);

        // LB-CZ-VAT-NON-PAYER: a non-payer issues no corrective tax document; only the whole invoice can be cancelled.
        if (!$vatPayer) {
            if ($refund->money->amount_minor < $total) {
                throw new ReviewRequired(ReviewRequired::PARTIAL_REFUND_NON_VAT, "A part of Fakturoid invoice {$issued->number} was refunded; an invoice of a non-VAT payer is not corrected, so a person decides.",
                    SubjectResolver::orderKey($order), ['invoice_id' => $issued->id, 'amount_minor' => $refund->money->amount_minor, 'total_minor' => $total]);
            }

            return $base + $this->cancellations->cancel($connection, $order, $issued->id, $issued->number, $client);
        }

        $lines = $this->corrections->refundLines($connection, $order, $shop, $invoice, $refund);
        $receipt = $this->corrections->issue($connection, $order, $issued, $invoice, $refund->factRef, $lines, Corrections::GROSS, $day, 'refunds.reason',
            $refund->money->amount_minor, $client);
        $this->corrections->linkRefund((string) $receipt['document_id'], $refund->refundId);

        if (($invoice['status'] ?? null) !== 'paid') {
            return $base + $receipt + ['refund_payment' => 'invoice_unpaid'];
        }

        $paymentId = $this->corrections->payRefund($connection, (int) $receipt['correction_id'], $day, $refund->factRef, $client);

        return $base + $receipt + ($paymentId === null ? ['refund_payment' => 'pending'] : ['refund_payment_id' => $paymentId]);
    }

    /**
     * A bank transfer refunded outside Finance (`fakturoid:refund`, until KR-17): the order must hold a Finance capture
     * of a Fakturoid payment; the refund goes the same way as one from Finance, and REFUND_NOT_IN_SHOP is raised once
     * Fakturoid has it (a correction or a cancel), since the shop learns nothing of it. A review instead is thrown.
     *
     * @return array<string, mixed>
     * @throws FakturoidException
     */
    public function bankRefund(Connection $connection, OrderSnapshot $order, Money $money, \DateTimeImmutable $refundedAt, FakturoidClient $client): array
    {
        $payments = ($this->financePayments)($order) ?? [];
        $bank = array_values(array_filter($payments, static fn (PaymentRecord $p) => $p->provider === 'fakturoid' && $p->currency === $money->currency));

        if ($bank === []) {
            throw new OrderRefused(OrderRefused::REFUND_NOT_BANK, "Order {$order->localId} has no bank transfer captured from Fakturoid; a gateway payment is refunded through aFina, which issues the correction itself.");
        }

        $fact = 'manual-' . substr(hash('sha256', implode('|', [$order->source, $order->localId, $money->amount_minor, $money->currency, $refundedAt->format('Y-m-d')])), 0, 24);
        $refund = new Refund($order->source, $order->localId, $money, 'fakturoid', $refundedAt, $fact, $fact, [], true);

        $receipt = $this->handle($connection, $refund, $client);

        if (!isset($receipt['correction_id']) && !isset($receipt['cancelled'])) {
            return $receipt;
        }

        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::REFUND_NOT_IN_SHOP, SubjectResolver::orderKey($order),
            ['order_local_id' => $order->localId, 'amount_minor' => $money->amount_minor, 'currency' => $money->currency, 'fact_ref' => $fact]);

        return $receipt + ['review' => ReviewRequired::REFUND_NOT_IN_SHOP, 'review_id' => $item->id];
    }

    /** @return array<string, mixed> */
    private function noInvoice(Connection $connection, OrderSnapshot $order, ?OrderSnapshot $shop, Refund $refund): array
    {
        if ($this->references->proforma($connection, $order) !== null) {
            throw self::onAdvance($order, 'proforma');
        }

        $wake = new WaitingFor(WaitingFor::AWAITING_INVOICE, "Order {$order->localId} has no Fakturoid invoice yet; the refund is handled once it is issued.",
            [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);

        foreach ([InvoiceIssuer::INVOICE, InvoiceIssuer::FINAL] as $type) {
            if ($this->intents->mayExist($connection->id(), $order->source, $order->localId, $type)) {
                throw $wake;
            }
        }

        if ($shop === null) {
            return ['skipped' => 'no_invoice', 'order_local_id' => $refund->orderLocalId];
        }

        try {
            $this->orders->read($connection, $shop->localId);
        } catch (OrderRefused) {
            return ['skipped' => 'no_invoice', 'order_local_id' => $refund->orderLocalId];
        }

        if (!$this->router->route($shop)->isFor($connection)) {
            return ['skipped' => 'other_connection', 'order_local_id' => $refund->orderLocalId];
        }

        throw $wake;
    }

    /** The order as the shop has it now under the refund's source, unchecked; null when it is not known there. */
    private function shopOrder(Refund $refund): ?OrderSnapshot
    {
        try {
            $order = $this->orders->snapshot($refund->orderLocalId);
        } catch (OrderRefused) {
            return null;
        }

        return $order->source === $refund->commerceSource ? $order : null;
    }

    /** Only the source and the id matter: the references and intents are keyed by them. */
    private static function standIn(Connection $connection, Refund $refund): OrderSnapshot
    {
        $currency = $refund->money->currency;

        return new OrderSnapshot($refund->commerceSource, $refund->orderLocalId, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '', $currency,
            new Money(0, $currency), [], true);
    }

    private static function onAdvance(OrderSnapshot $order, string $document): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::REFUND_ON_ADVANCE, "Order {$order->localId} was refunded, but its money went on a Fakturoid {$document} (advances and their tax documents); a person corrects them.",
            SubjectResolver::orderKey($order), ['order_local_id' => $order->localId, 'document' => $document]);
    }
}
