<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Export;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;

/**
 * The part of one `PaymentCaptured` that pays one order, as the invoice and the payment need it (spec §12.1):
 *
 * - `factRef`: what the payment is keyed by in Fakturoid operations: the canonical fact id, else the event id (one
 *   event per capture, the same on every redelivery; the provider reference is shared by all captures of a payment);
 * - `paymentId`: what the K44 document links as the payment: the Finance payment uuid when the event is Finance's,
 *   else the provider reference;
 * - `paidAt`: `captured_at`, else the event's `occurred_at`.
 */
final readonly class Capture
{
    public const DEPOSIT = 'deposit';

    public function __construct(
        public string $commerceSource,
        public string $orderLocalId,
        public Money $money,
        public string $ledgerKind,
        public string $provider,
        public ?string $methodCode,
        public \DateTimeImmutable $paidAt,
        public string $factRef,
        public string $paymentId,
        public string $eventId,
        public ?string $financePaymentId = null,
    ) {
    }

    /** The same capture for another amount in its currency (what is left after refunds). */
    public function withAmount(int $amountMinor): self
    {
        return new self($this->commerceSource, $this->orderLocalId, new Money($amountMinor, $this->money->currency), $this->ledgerKind, $this->provider,
            $this->methodCode, $this->paidAt, $this->factRef, $this->paymentId, $this->eventId, $this->financePaymentId);
    }

    /**
     * One capture per allocation of the event.
     *
     * @return list<self>
     * @throws OrderRefused MINIMISATION_POLICY_MISSING, PAYMENT_ALLOCATION_UNKNOWN
     */
    public static function fromEvent(IntegrationEvent $event): array
    {
        // `allocations` must be allowed whole: the minimiser drops an empty list allowed only by its members, and a
        // missing list cannot be told from a stripped one, so only an explicit `[]` is a payment of no order.
        foreach (['provider', 'currency', 'amount_minor', 'ledger_kind', 'allocations'] as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the payment lacks {$member}; its minimisation policy is narrower than the package needs.");
            }
        }

        if ($event->payload['allocations'] === []) {
            return [];
        }

        $fact = PaymentFact::fromEvent($event, lenient: true);
        $finance = $event->source === 'afina' && $event->source_entity_type === 'payment' ? $event->source_entity_id : null;
        $paymentId = $finance ?? (is_string($fact->details['payment_id'] ?? null) ? $fact->details['payment_id'] : null) ?? $fact->providerRef ?? $event->event_id;
        $factRef = $fact->factId ?? 'event-' . $event->event_id;
        $capturedAt = is_string($fact->details['captured_at'] ?? null) ? $fact->details['captured_at'] : $event->occurred_at;
        $paidAt = Timestamp::parse($capturedAt) ?? Timestamp::parse($event->occurred_at) ?? new \DateTimeImmutable($event->occurred_at);
        $count = count($fact->allocations);
        $captures = [];

        foreach ($fact->allocations as $allocation) {
            $amount = $allocation->amountMinor ?? ($count === 1 ? $fact->amountMinor : null);

            if ($amount === null || $amount <= 0) {
                throw new OrderRefused(OrderRefused::PAYMENT_ALLOCATION_UNKNOWN, "The payment pays {$count} orders without saying how much each; the amount of order {$allocation->orderLocalId} is unknown.");
            }

            $captures[] = new self(
                $allocation->commerceSource,
                $allocation->orderLocalId,
                new Money($amount, $fact->currency),
                $fact->ledgerKind,
                $fact->provider,
                $fact->methodCode,
                \DateTimeImmutable::createFromInterface($paidAt),
                // Several orders of one payment get one Fakturoid payment each.
                $count === 1 ? $factRef : $factRef . ':' . $allocation->orderLocalId,
                $paymentId,
                $event->event_id,
                $finance,
            );
        }

        return $captures;
    }
}
