<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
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
 *   park limit stands for "the order closed"); an order aFina gave to another service is skipped; a cancelled, deleted or unknown order has `no_invoice`;
 * - a cancelled invoice: nothing, except a non-VAT payer's full refund, whose cancel (its storno, maybe the one sent
 *   for it before a lost answer) is the refund's document; a final invoice that settles advances: REFUND_ON_ADVANCE; an invoice made after the
 *   refund: REFUND_BEFORE_INVOICE (it may carry the lower amount already);
 * - a non-VAT payer: a refund of the whole invoice cancels it; a partial one is corrected where Fakturoid takes a
 *   correction from a non-payer, else PARTIAL_REFUND_NON_VAT (LB-CZ-VAT-NON-PAYER);
 * - a VAT payer: a correction (Corrections, LB-CZ-VAT-42) linked to the refund in K44, paid back on the refund's day
 *   when the invoice is paid in full (the refunded money had reached it); not while its total is under review, and a
 *   payment in doubt retries the delivery until it is found or proven absent.
 *
 * A bank transfer captured from Fakturoid (provider `fakturoid`) cannot be refunded through Finance yet (KR-17):
 * bankRefund() takes the operator's word and reason for it and raises REFUND_NOT_IN_SHOP once Fakturoid has it.
 *
 * A payment recorded in the shop (its events name no connection) that a person gives back there comes as any refund of Finance.
 * When it stands for a linked bank payment already refunded by hand for the same amount, it is probably that very
 * refund, recorded in the shop as REFUND_NOT_IN_SHOP asks: POSSIBLE_DUPLICATE_REFUND.
 */
final class Refunds
{
    /** The detail of a duplicate review whose resolving corrects the refund ("both are real"). */
    public const ON_RESOLVE_CORRECT = 'correct';
    /** The detail of a review whose refund a person splits over the invoice's lines (RefundAllocations). */
    public const ON_RESOLVE_ALLOCATE = 'allocate';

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
        private readonly RefundLog $log = new RefundLog(),
        private readonly ?RefundDeadlines $deadlines = null,
        private readonly OrderClaims $claims = new OrderClaims(),
        private readonly ?RefundAllocations $allocations = null,
        private readonly ?Advances $advances = null,
    ) {
    }

    /**
     * Handles one refunded order and keeps its row in `fakturoid_refunds` (its correction deadline, RefundDeadlines):
     * corrected or cancelled, a review, skipped; a park or a retry leaves it pending.
     *
     * @return array<string, mixed> the receipt
     * @throws FakturoidException
     */
    public function handle(Connection $connection, Refund $refund, FakturoidClient $client): array
    {
        $shop = $this->shopOrder($refund);
        $day = $refund->day($this->settings->timeZone($connection));
        $foreign = null;

        // An order of a refund of several that 0.1.11 to 0.1.13 handled keeps its old row and keys. A row there of
        // another refund (a single-order fact spelling `<fact>:<source>:<order>`) is a person's decision, on every
        // delivery; only one written after this refund's own row is no concern of it.
        if ($refund->split && $refund->legacyRef !== null && ($old = $this->log->find($connection->id(), $refund->legacyRef)) !== null) {
            $own = $this->log->find($connection->id(), $refund->factRef, split: true);

            if ($own === null && RefundLog::holds($old, $refund)) {
                $refund = $refund->legacy();
            } elseif ($own === null || (int) $old->id < (int) $own->id || RefundLog::holds($old, $refund)) {
                $foreign = $this->duplicate($connection, $refund, $shop, $old);
            }
        }

        $row = $this->log->track($connection, $refund, $day, RefundDeadlines::dueOn($connection, $day), RefundLog::business($shop));

        // The reverse: a single-order fact spelling an old split ref meets that refund's row. Neither it nor its
        // correction is this refund's, so nothing of it is touched.
        if (!RefundLog::holds($row, $refund)) {
            throw $this->duplicate($connection, $refund, $shop, $row);
        }

        if ($foreign === null && ($byHand = $this->recordedByHand($connection, $refund, $shop, $row)) !== null) {
            $foreign = $this->duplicate($connection, $refund, $shop, $byHand, true);
        }

        // A person resolved this refund's duplicate review as "both are real" (ReviewActions): it is corrected under its own key.
        if ($foreign !== null && ($row->decision ?? null) === RefundLog::BOTH_REAL) {
            $foreign = null;
        }

        // A person closed this refund's duplicate review (by hand in Fakturoid, or not at all): a replay follows them and sends nothing.
        if ($foreign !== null && $this->duplicateClosed($row)) {
            // A "both are real" resolve writes its decision in the transaction that closes the review: the review may
            // have closed after track() read the row, so its decision is read again.
            $row = $this->log->byId((int) $row->id) ?? $row;

            if (($row->decision ?? null) !== RefundLog::BOTH_REAL) {
                return ['skipped' => 'duplicate_resolved', 'order_local_id' => $refund->orderLocalId, 'review_id' => $row->review_id === null ? null : (int) $row->review_id];
            }

            $foreign = null;
        }

        // A person documented this refund's correction (issued by hand, or none due): a replay sends nothing and reserves nothing.
        if (in_array($row->decision ?? null, [RefundLog::ADOPTED, RefundLog::NOT_DUE], true)) {
            return ['skipped' => 'correction_documented', 'order_local_id' => $refund->orderLocalId, 'decision' => $row->decision];
        }

        // A person closed this refund's split review without a split (corrected by hand): a replay follows them and sends nothing.
        if ($foreign === null && $this->allocationClosed($row)) {
            return ['skipped' => 'review_closed', 'order_local_id' => $refund->orderLocalId, 'review_id' => $row->review_id === null ? null : (int) $row->review_id];
        }

        try {
            if ($foreign !== null) {
                throw $foreign;
            }

            $receipt = $this->correct($connection, $refund, $shop, $client, $row);
        } catch (ReviewRequired $e) {
            $allocate = $e !== $foreign && $this->allocations !== null && in_array($e->errorCode, RefundAllocations::CODES, true);
            $e->reviewId = $this->raiseOwn($connection, $row, $refund, $e, match (true) {
                $e === $foreign => self::ON_RESOLVE_CORRECT,
                $allocate => self::ON_RESOLVE_ALLOCATE,
                default => null,
            });

            // The delivery parks on the duplicate review: resolving it ("both are real") wakes it to correct, dismissing it to skip.
            // So it does on a split review: a confirmed split wakes it to correct, `by_hand` to skip. A refund by hand: its command is run again.
            if ($e === $foreign || ($allocate && !$refund->manual)) {
                throw new WaitingFor(WaitingFor::AWAITING_REVIEW, $e->getMessage() . " Waiting for review item {$e->reviewId}.", [ReviewQueue::subject($e->reviewId)]);
            }

            throw $e;
        }

        // A correction under review (its total) exists all the same: no deadline alert for it.
        $status = match (true) {
            isset($receipt['correction_id']) => RefundLog::CORRECTED,
            isset($receipt['cancelled']) => RefundLog::CANCELLED,
            default => RefundLog::SKIPPED,
        };
        $this->log->update((int) $row->id, array_filter(['status' => $status, 'invoice_id' => $receipt['invoice_id'] ?? null, 'correction_id' => $receipt['correction_id'] ?? null,
            'review_code' => $receipt['review'] ?? null, 'review_id' => $receipt['review_id'] ?? null]));

        if ($this->deadlines !== null) {
            $this->deadlines->close($connection, $this->log->find($connection->id(), $refund->factRef, split: $refund->split), 'The refund is corrected.');
        }

        // The delivery parks on the review; closing it wakes the delivery, which then pays the correction back (or not, dismissed).
        // A refund by hand has no delivery: its command is run again.
        if (($receipt['refund_payment'] ?? null) === 'review' && !$refund->manual) {
            throw new WaitingFor(WaitingFor::AWAITING_REVIEW, "The total of correction {$receipt['number']} waits for review item {$receipt['payment_review_id']}; the refund payment is posted once it is resolved.",
                [ReviewQueue::subject((int) $receipt['payment_review_id'])]);
        }

        return $receipt;
    }

    /**
     * Raises the refund's own review item, keyed by its row (not the order): two refunds of one order are closed apart,
     * and RefundDeadlines resolves a refund only once its linked item is closed. A replay keeps the item already linked.
     */
    private function raiseOwn(Connection $connection, object $row, Refund $refund, ReviewRequired $e, ?string $onResolve = null): int
    {
        // One transaction: a stop between the item and the row's link leaves neither, and the replay raises it again.
        return $this->log->transaction(function ($db) use ($connection, $row, $refund, $e, $onResolve): int {
            $linked = $row->review_id !== null ? $this->reviews->find((int) $row->review_id) : null;
            // `on_resolve`: a delivery waits for the item, so resolving it may correct the refund (ReviewActions).
            $id = $linked !== null && $linked->isOpen() && $linked->code === $e->errorCode ? $linked->id
                : $this->reviews->raise($connection->id(), $connection->environment(), $e->errorCode, RefundLog::subjectKey($row),
                    $e->details + ['order_local_id' => $refund->orderLocalId, 'fact_ref' => $refund->factRef] + ($onResolve !== null ? ['on_resolve' => $onResolve] : []))->id;
            // A split that no longer fits is asked for again.
            $this->log->update((int) $row->id, ['status' => RefundLog::REVIEW, 'review_code' => $e->errorCode, 'review_id' => $id]
                + ($onResolve === self::ON_RESOLVE_ALLOCATE ? ['allocation' => null] : []), $db);

            return $id;
        });
    }

    private function duplicateClosed(object $row): bool
    {
        if ($row->status === RefundLog::RESOLVED) {
            return true;
        }

        $item = $row->status === RefundLog::REVIEW && $row->review_id !== null ? $this->reviews->find((int) $row->review_id) : null;

        return $item !== null && !$item->isOpen() && $item->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND;
    }

    /** The refund's split review was closed by a person without a split (`by_hand`, or Resolve and Dismiss before 0.1.x). */
    private function allocationClosed(object $row): bool
    {
        if (!in_array($row->review_code ?? null, RefundAllocations::CODES, true) || ($row->allocation ?? null) !== null) {
            return false;
        }

        if ($row->status === RefundLog::RESOLVED) {
            return true;
        }

        $item = $row->status === RefundLog::REVIEW && $row->review_id !== null ? $this->reviews->find((int) $row->review_id) : null;

        return $item !== null && !$item->isOpen() && $item->code === $row->review_code;
    }

    /**
     * The refund by hand (`fakturoid:refund`) a return recorded in the shop may repeat: the shop payment it returns
     * stands for a bank payment of Fakturoid, and that much was already sent back by hand. Never for a gateway refund.
     */
    private function recordedByHand(Connection $connection, Refund $refund, ?OrderSnapshot $shop, object $row): ?object
    {
        if ($refund->shopPaymentId === null || ($byHand = $this->log->byHandBefore($row)) === null) {
            return null;
        }

        return isset($this->linkedPayments($connection, $shop ?? self::standIn($connection, $refund))[$refund->shopPaymentId]) ? $byHand : null;
    }

    private function duplicate(Connection $connection, Refund $refund, ?OrderSnapshot $shop, object $row, bool $byHand = false): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::POSSIBLE_DUPLICATE_REFUND, $byHand
            ? "The same amount of order {$refund->orderLocalId} was already refunded by hand ({$row->fact_ref}); the refund recorded in the shop is not corrected until a person decides."
            : "Refund ref {$row->fact_ref} is held by another refund (of order {$row->order_local_id}); the refund of order {$refund->orderLocalId} is not corrected until a person decides.",
            SubjectResolver::orderKey($shop ?? self::standIn($connection, $refund)), ['fact_ref' => $refund->factRef, 'held_by' => (int) $row->id, 'amount_minor' => $refund->money->amount_minor]
            + ($byHand ? ['by_hand' => true] : []));
    }

    /**
     * @return array<string, mixed> the receipt
     * @throws FakturoidException
     */
    private function correct(Connection $connection, Refund $refund, ?OrderSnapshot $shop, FakturoidClient $client, ?object $row = null): array
    {
        $order = $shop ?? self::standIn($connection, $refund);
        $issued = $this->references->invoice($connection, $order);

        if ($issued === null) {
            return $this->noInvoice($connection, $order, $shop, $refund);
        }

        $invoice = (array) $client->get("invoices/{$issued->id}.json")->data;
        $base = ['invoice_id' => $issued->id, 'order_local_id' => $refund->orderLocalId];

        if (($invoice['status'] ?? null) === 'cancelled') {
            // A non-payer's full refund whose cancel answer was lost: its cancel is found, not skipped.
            $whole = $refund->money->amount_minor >= abs(Decimal::minor($invoice['total'] ?? null, (string) ($invoice['currency'] ?? '')) ?? PHP_INT_MAX);

            return $base + (AccountSnapshots::vatPayer($connection) === false && $whole
                ? $this->cancellations->cancel($connection, $order, $issued->id, $issued->number, $client) : ['skipped' => 'invoice_cancelled']);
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

        // LB-CZ-VAT-NON-PAYER: a non-payer's whole invoice is cancelled (a storno for the whole amount).
        if (!$vatPayer && $refund->money->amount_minor >= $total) {
            return $base + $this->cancellations->cancel($connection, $order, $issued->id, $issued->number, $client);
        }

        // A person's split of the refund (RefundAllocations), checked against the invoice as it is now.
        $allocated = $row === null ? null : $this->allocations?->recheck($connection, $order, $row, $invoice);

        try {
            $lines = $allocated ?? $this->corrections->refundLines($connection, $order, $shop, $invoice, $refund);
        } catch (ReviewRequired $e) {
            // The person who splits the refund sees the invoice's lines on the item.
            if ($row === null || $this->allocations === null || !in_array($e->errorCode, RefundAllocations::CODES, true)) {
                throw $e;
            }

            throw new ReviewRequired($e->errorCode, $e->getMessage(), $e->subjectKey, $e->details + ['lines' => RefundAllocations::summary($this->allocations->case($connection, $row, $invoice))]);
        }

        try {
            $receipt = $this->corrections->issue($connection, $order, $issued, $invoice, $refund->factRef, $lines['lines'], $lines['mode'], $day, 'refunds.reason',
                $allocated['total_minor'] ?? $refund->money->amount_minor, $client, $refund->reason, $refund->split, $allocated['ledger'] ?? null);
        } catch (ValidationFailed $e) {
            // LB-CZ-VAT-NON-PAYER: a non-payer's partial refund is a follow-up document for that amount; Fakturoid may
            // offer corrections to VAT payers only (A.18), and then a person issues it.
            if ($vatPayer || $e->errorCode !== 'VALIDATION_DOCUMENT_TYPE') {
                throw $e;
            }

            throw new ReviewRequired(ReviewRequired::PARTIAL_REFUND_NON_VAT, "A part of Fakturoid invoice {$issued->number} was refunded, and Fakturoid offers no correction to a non-VAT payer; a person issues the follow-up document.",
                SubjectResolver::orderKey($order), ['invoice_id' => $issued->id, 'amount_minor' => $refund->money->amount_minor, 'total_minor' => $total]);
        }

        $this->corrections->linkRefund((string) $receipt['document_id'], substr($refund->refundId, 0, 191));
        // ACC-12: money that went back through aFina settles the correction in its ledger at once.
        $receipt += $this->corrections->settleRefund($receipt, $refund, $day);

        if (isset($receipt['review_dismissed'])) {
            return $base + $receipt + ['refund_payment' => 'review_dismissed'];
        }

        // A total a person must check first, raised now or on an earlier delivery: the refund payment waits for them.
        $review = isset($receipt['review']) ? (int) $receipt['review_id']
            : $this->reviews->findOpen($connection->id(), ReviewRequired::CORRECTION_TOTAL_MISMATCH, SubjectResolver::orderKey($order))?->id;

        if ($review !== null) {
            return $base + $receipt + ['refund_payment' => 'review', 'payment_review_id' => $review];
        }

        if (($invoice['status'] ?? null) !== 'paid') {
            return $base + $receipt + ['refund_payment' => 'invoice_unpaid'];
        }

        $paymentId = $this->corrections->payRefund($connection, (int) $receipt['correction_id'], $day, $refund->factRef, $client, $refund->split)
            ?? throw new InDoubt("Whether Fakturoid recorded the refund payment on correction {$receipt['number']} is not known yet; it is read again before anything is sent.");

        // A bank transfer sent back by hand settles it once Fakturoid recorded the payment back.
        return $base + $receipt + ['refund_payment_id' => $paymentId] + ($refund->manual ? $this->corrections->settleRefund($receipt, $refund, $day, $paymentId) : []);
    }

    /**
     * A bank transfer refunded outside Finance (`fakturoid:refund`, until KR-17): the order must hold a Finance capture
     * of a Fakturoid payment, or a payment aFina's ledger linked a Fakturoid bank payment to (a receipt recorded in the
     * shop, named by the advance row's `capture_ref`); the refund goes the same way as one from Finance, and REFUND_NOT_IN_SHOP is raised once
     * Fakturoid has it (a correction or a cancel), since the shop learns nothing of it. A review instead is thrown.
     * The refund is known by its order, amount, day and the operator's `$ref` (a bank transfer number): the same values
     * again are a repeat, another ref is another refund.
     *
     * @return array<string, mixed>
     * @throws FakturoidException
     */
    public function bankRefund(Connection $connection, OrderSnapshot $order, Money $money, \DateTimeImmutable $refundedAt, FakturoidClient $client, ?string $reason = null, ?string $ref = null): array
    {
        $payments = ($this->financePayments)($order) ?? [];
        $linked = $this->linkedPayments($connection, $order);
        $bank = array_values(array_filter($payments, static fn (PaymentRecord $p) => ($p->provider === 'fakturoid' || isset($linked[$p->id])) && $p->currency === $money->currency));

        if ($bank === []) {
            throw new OrderRefused(OrderRefused::REFUND_NOT_BANK, "Order {$order->localId} has no bank transfer captured from Fakturoid; a gateway payment is refunded through aFina, and a payment recorded in the shop on its order there; the correction follows by itself.");
        }

        $key = [$order->source, $order->localId, $money->amount_minor, $money->currency, $refundedAt->format('Y-m-d')];
        $ref = trim((string) $ref);
        // Without a ref the key stays as before, so a refund recorded earlier is still found on a repeat.
        $fact = 'manual-' . substr(hash('sha256', implode('|', $ref === '' ? $key : [...$key, 'ref:' . $ref])), 0, 24);
        // What the bank transfers have left: refunded in Finance or by hand here before (a replay of this very refund aside).
        $left = array_sum(array_map(static fn (PaymentRecord $p) => max(0, $p->capturedMinor - $p->refundedMinor), $bank))
            - $this->log->manualSum($connection->id(), $order->source, $order->localId, $money->currency, $fact)
            // One both refunded by hand and recorded in the shop is in both sums above; never more than Finance refunded.
            + min($this->recordedTwice($connection, $order, $money->currency, $fact), array_sum(array_map(static fn (PaymentRecord $p) => $p->refundedMinor, $bank)));

        // A completed refund run again corrects nothing more, and its return may have been recorded in the shop since and
        // count in Finance too. One that never completed is checked again: another refund may have used what was left.
        $done = in_array($this->log->find($connection->id(), $fact)?->status, [RefundLog::CORRECTED, RefundLog::CANCELLED], true);

        if (!$done && $money->amount_minor > $left) {
            throw new OrderRefused(OrderRefused::REFUND_EXCEEDS_BANK, "The refund of order {$order->localId} is larger than what its bank transfers captured from Fakturoid have left to refund ("
                . max(0, $left) . " minor units of {$money->currency}).");
        }

        $refund = new Refund($order->source, $order->localId, $money, 'fakturoid', $refundedAt, $fact, $fact, [], true, $reason);

        $receipt = $this->handle($connection, $refund, $client);

        if (!isset($receipt['correction_id']) && !isset($receipt['cancelled'])) {
            return $receipt;
        }

        // Keyed by the refund's row: another refund by hand of the order is another item, not a repeat of this one.
        $row = $this->log->find($connection->id(), $fact);
        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::REFUND_NOT_IN_SHOP,
            $row !== null ? RefundLog::subjectKey($row) : SubjectResolver::orderKey($order),
            array_filter(['order_local_id' => $order->localId, 'amount_minor' => $money->amount_minor, 'currency' => $money->currency, 'fact_ref' => $fact,
                'reason' => $reason === null ? null : mb_substr($reason, 0, 191)]));

        return $receipt + ['review' => ReviewRequired::REFUND_NOT_IN_SHOP, 'review_id' => $item->id];
    }

    /**
     * What the returns recorded in the shop that a person called duplicates of a refund by hand add up to. A duplicate has
     * the amount of its refund by hand, and each of those (`$fact`, the one being made, among them) takes one at most.
     */
    private function recordedTwice(Connection $connection, OrderSnapshot $order, string $currency, string $fact): int
    {
        $duplicates = [];

        foreach ($this->log->askedAsDuplicate($connection->id(), $order->source, $order->localId, $currency) as $row) {
            $item = $this->reviews->find((int) $row->review_id);

            if ($item !== null && $item->status === ReviewItem::DISMISSED && ($item->details['by_hand'] ?? null) === true) {
                $duplicates[(int) $row->amount_minor] = ($duplicates[(int) $row->amount_minor] ?? 0) + 1;
            }
        }

        $sum = 0;

        foreach ($duplicates as $amount => $count) {
            $sum += $amount * min($count, $this->log->manualCount($connection->id(), $order->source, $order->localId, $currency, $amount, $fact));
        }

        return $sum;
    }

    /** @return array<string, true> the Finance payments the order's captured bank payments stand for, by uuid */
    private function linkedPayments(Connection $connection, OrderSnapshot $order): array
    {
        $linked = [];

        foreach ($this->advances?->forOrder($connection->environment(), $order->source, $order->localId) ?? [] as $row) {
            if ($row->connection_id === $connection->id() && $row->origin === Advances::BANK && $row->capture_status === Advances::CAPTURED && (string) $row->capture_ref !== '') {
                $linked[(string) $row->capture_ref] = true;
            }
        }

        return $linked;
    }

    /** @return array<string, mixed> */
    private function noInvoice(Connection $connection, OrderSnapshot $order, ?OrderSnapshot $shop, Refund $refund): array
    {
        if ($this->references->proforma($connection, $order) !== null) {
            throw self::onAdvance($order, 'proforma');
        }

        $wake = new WaitingFor(WaitingFor::AWAITING_INVOICE, "Order {$order->localId} has no Fakturoid invoice yet; the refund is handled once it is issued.",
            [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId], ...$this->claims->wakeOn($order)]);

        foreach ([InvoiceIssuer::INVOICE, InvoiceIssuer::FINAL] as $type) {
            if ($this->intents->mayExist($connection->id(), $order->source, $order->localId, $type)) {
                throw $wake;
            }
        }

        try {
            $this->claims->refuseForeign($order);
        } catch (NotOurOrder $e) {
            return (array) $e->decision->outcome()?->receipt + ['order_local_id' => $refund->orderLocalId];
        }

        if ($shop === null) {
            return ['skipped' => 'no_invoice', 'order_local_id' => $refund->orderLocalId];
        }

        try {
            $this->orders->read($connection, $shop->localId);
        } catch (OrderRefused) {
            return ['skipped' => 'no_invoice', 'order_local_id' => $refund->orderLocalId];
        }

        try {
            $route = $this->router->route($shop);
        } catch (WaitingFor|OrderRefused $e) {
            // A refund is no reason to choose the service of the order: it waits for the invoice, whoever issues it.
            throw $this->claims->expected($shop) === null ? $e : $wake;
        }

        if (!$route->isFor($connection)) {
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
