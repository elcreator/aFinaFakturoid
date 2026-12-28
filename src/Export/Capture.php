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
 *   with several orders, `<fact>/<source>/<order>` (both url-encoded), one per order;
 * - `split`: the ref is one of several orders. Such refs are stored and keyed apart from single-order and 0.1.10 refs
 *   (`PaymentPoster::query`), since a fact id may hold any characters and so spell any split ref;
 * - `legacyRef`: with several orders, the ref 0.1.10 keyed them by (`<fact>:<order>`), so a payment it recorded is
 *   met again on a retry instead of posted twice; `legacyShared` when another order of the event had the same one;
 * - `paymentId`: what the K44 document links as the payment: the Finance payment uuid when the event is Finance's,
 *   else the provider reference;
 * - `paidAt`: `captured_at`, else the event's `occurred_at`.
 */
final readonly class Capture
{
    public const DEPOSIT = 'deposit';
    /** The longest `factRef` the references and intents store. */
    public const REF_MAX = 191;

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
        public ?string $legacyRef = null,
        public bool $legacyShared = false,
        public bool $split = false,
        /** The first order of the payment: the one a thanks for the payment names. */
        public bool $first = true,
    ) {
    }

    /** The same capture keyed by its 0.1.10 ref. */
    public function legacy(): self
    {
        return new self($this->commerceSource, $this->orderLocalId, $this->money, $this->ledgerKind, $this->provider, $this->methodCode,
            $this->paidAt, $this->legacyRef ?? $this->factRef, $this->paymentId, $this->eventId, $this->financePaymentId, first: $this->first);
    }

    /**
     * Whether this single-order ref could also be one 0.1.10 gave an order of a split fact (`<fact>:<order>`, or such
     * a ref past REF_MAX, kept as its start and hash).
     */
    public function spellsLegacy(): bool
    {
        return !$this->split && (str_contains($this->factRef, ':') || (strlen($this->factRef) === self::REF_MAX && preg_match('~/h-[0-9a-f]{32}$~', $this->factRef) === 1));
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
        $raw = is_array($event->payload['allocations']) ? count($event->payload['allocations']) : -1;
        $broken = array_filter($fact->violations, static fn (string $pointer) => str_starts_with($pointer, '/allocations'));

        // The lenient read drops an allocation that lacks a member; one dropped order must not pass for none.
        if ($raw !== count($fact->allocations) || $broken !== []) {
            throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the payment has {$raw} allocations, " . count($fact->allocations)
                . ' of them complete (' . implode(', ', array_slice(array_values($broken), 0, 5)) . '); its minimisation policy is narrower than the package needs.');
        }

        $finance = $event->source === 'afina' && $event->source_entity_type === 'payment' ? $event->source_entity_id : null;
        $paymentId = $finance ?? (is_string($fact->details['payment_id'] ?? null) ? $fact->details['payment_id'] : null) ?? $fact->providerRef ?? $event->event_id;
        $factRef = $fact->factId ?? 'event-' . $event->event_id;
        $capturedAt = is_string($fact->details['captured_at'] ?? null) ? $fact->details['captured_at'] : $event->occurred_at;
        $paidAt = Timestamp::parse($capturedAt) ?? Timestamp::parse($event->occurred_at) ?? new \DateTimeImmutable($event->occurred_at);
        $count = count($fact->allocations);
        $localIds = array_count_values(array_map(static fn ($a) => $a->orderLocalId, $fact->allocations));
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
                // Several orders of one payment get one Fakturoid payment each; the source tells apart two orders
                // of one local id.
                self::ref($count === 1 ? $factRef : $factRef . '/' . rawurlencode($allocation->commerceSource) . '/' . rawurlencode($allocation->orderLocalId)),
                $paymentId,
                $event->event_id,
                $finance,
                $count === 1 ? null : self::ref($factRef . ':' . $allocation->orderLocalId),
                $localIds[$allocation->orderLocalId] > 1,
                $count > 1,
                $captures === [],
            );
        }

        return $captures;
    }

    /** A key over REF_MAX keeps its readable start and a hash of the whole, as `InvoiceIssuer::key`; never cut. */
    public static function ref(string $ref): string
    {
        return strlen($ref) <= self::REF_MAX ? $ref : substr($ref, 0, self::REF_MAX - 35) . '/h-' . substr(hash('sha256', $ref), 0, 32);
    }
}
