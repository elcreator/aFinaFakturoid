<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Export\Capture;

/**
 * The part of one `PaymentRefunded` that returns money of one order (spec §13.1), or a bank-transfer refund an
 * operator records (`fakturoid:refund`, until KR-17):
 *
 * - `factRef`: what the correction is keyed by: the refund's canonical fact id, else the event id; with several orders
 *   `<fact>/<source>/<order>` (both url-encoded), one per order, stored and keyed apart from single-order refs (`split`);
 * - `legacyRef`: with several orders, the ref 0.1.11 to 0.1.13 keyed them by (`<fact>:<source>:<order>`), so a refund
 *   handled then is met again instead of corrected twice;
 * - `refundId`: what the K44 correction links as its refund payment: the Finance refund uuid, else the fact;
 * - `refundedAt`: `refunded_at`, else the event's `occurred_at`; the day of the correction (LB-CZ-VAT-42-3);
 * - `lines`: the order lines the refund names, only when it refunds one order (Finance sends none yet);
 * - `shopPaymentId`: the Finance payment a refund of no connection returns money of: one recorded in the shop itself, not
 *   a gateway's;
 * - `reason`: the operator's reason for a refund recorded by hand, kept and stated on the correction.
 */
final readonly class Refund
{
    /** @param list<PaymentLine> $lines */
    public function __construct(
        public string $commerceSource,
        public string $orderLocalId,
        public Money $money,
        public string $provider,
        public \DateTimeImmutable $refundedAt,
        public string $factRef,
        public string $refundId,
        public array $lines = [],
        public bool $manual = false,
        public ?string $reason = null,
        public bool $split = false,
        public ?string $legacyRef = null,
        public ?string $shopPaymentId = null,
    ) {
    }

    /** The same refund keyed by its 0.1.13 ref, as a single-order one was. */
    public function legacy(): self
    {
        return new self($this->commerceSource, $this->orderLocalId, $this->money, $this->provider, $this->refundedAt, $this->legacyRef ?? $this->factRef,
            $this->refundId, $this->lines, $this->manual, $this->reason, shopPaymentId: $this->shopPaymentId);
    }

    /**
     * One refund per allocation of the event.
     *
     * @return list<self>
     * @throws OrderRefused MINIMISATION_POLICY_MISSING, PAYMENT_ALLOCATION_UNKNOWN
     */
    public static function fromEvent(IntegrationEvent $event): array
    {
        foreach (['provider', 'currency', 'amount_minor', 'allocations'] as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the refund lacks {$member}; its minimisation policy is narrower than the package needs.");
            }
        }

        if ($event->payload['allocations'] === []) {
            return [];
        }

        $fact = PaymentFact::fromEvent($event, lenient: true);
        $raw = is_array($event->payload['allocations']) ? count($event->payload['allocations']) : -1;

        if ($raw !== count($fact->allocations)) {
            throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the refund has {$raw} allocations, " . count($fact->allocations)
                . ' of them complete; its minimisation policy is narrower than the package needs.');
        }

        $factRef = $fact->factId ?? 'event-' . $event->event_id;
        $refundId = is_string($fact->details['refund_id'] ?? null) && $fact->details['refund_id'] !== '' ? $fact->details['refund_id'] : $factRef;
        $at = is_string($fact->details['refunded_at'] ?? null) ? $fact->details['refunded_at'] : $event->occurred_at;
        $refundedAt = Timestamp::parse($at) ?? Timestamp::parse($event->occurred_at) ?? new \DateTimeImmutable($event->occurred_at);
        $count = count($fact->allocations);
        $shopPaymentId = $event->source === 'afina' && $event->source_entity_type === 'payment' && $event->connection_id === null ? $event->source_entity_id : null;
        $refunds = [];

        foreach ($fact->allocations as $allocation) {
            $amount = $allocation->amountMinor ?? ($count === 1 ? $fact->amountMinor : null);

            if ($amount === null || $amount <= 0) {
                throw new OrderRefused(OrderRefused::PAYMENT_ALLOCATION_UNKNOWN, "The refund returns money of {$count} orders without saying how much each; the amount of order {$allocation->orderLocalId} is unknown.");
            }

            $refunds[] = new self(
                $allocation->commerceSource,
                $allocation->orderLocalId,
                new Money($amount, $fact->currency),
                $fact->provider,
                \DateTimeImmutable::createFromInterface($refundedAt),
                Capture::ref($count === 1 ? $factRef : $factRef . '/' . rawurlencode($allocation->commerceSource) . '/' . rawurlencode($allocation->orderLocalId)),
                $refundId,
                $count === 1 ? $fact->lines : [],
                split: $count > 1,
                legacyRef: $count === 1 ? null : Capture::ref($factRef . ':' . rawurlencode($allocation->commerceSource) . ':' . rawurlencode($allocation->orderLocalId)),
                shopPaymentId: $shopPaymentId,
            );
        }

        return $refunds;
    }

    /** The day of the refund in `$zone`: the day the correction is made on (LB-CZ-VAT-42-3). */
    public function day(\DateTimeZone $zone): string
    {
        return $this->refundedAt->setTimezone($zone)->format('Y-m-d');
    }
}
