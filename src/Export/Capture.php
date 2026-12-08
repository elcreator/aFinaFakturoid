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
 * - `factRef`: what the payment is keyed by in Fakturoid operations: the canonical fact id, else a hash of the
 *   provider reference, else the event id;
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

    /**
     * One capture per allocation of the event.
     *
     * @return list<self>
     * @throws OrderRefused MINIMISATION_POLICY_MISSING, PAYMENT_ALLOCATION_UNKNOWN
     */
    public static function fromEvent(IntegrationEvent $event): array
    {
        // Members every capture has; an empty `allocations` (a payment of no order) may be dropped from the view.
        foreach (['provider', 'currency', 'amount_minor', 'ledger_kind'] as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the payment lacks {$member}; its minimisation policy is narrower than the package needs.");
            }
        }

        if (!array_key_exists('allocations', $event->payload)) {
            return [];
        }

        $fact = PaymentFact::fromEvent($event, lenient: true);
        $finance = $event->source === 'afina' && $event->source_entity_type === 'payment' ? $event->source_entity_id : null;
        $paymentId = $finance ?? (is_string($fact->details['payment_id'] ?? null) ? $fact->details['payment_id'] : null) ?? $fact->providerRef ?? $event->event_id;
        $factRef = $fact->factId ?? ($fact->providerRef !== null ? 'ref-' . substr(hash('sha256', $fact->providerRef), 0, 32) : 'event-' . $event->event_id);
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
