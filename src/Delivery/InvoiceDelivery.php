<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryPark;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Refunds\CancellationOrigin;
use Elcreator\aFinaFakturoid\Refunds\CancellationOrigins;
use Elcreator\aFinaFakturoid\Refunds\Cancellations;
use Elcreator\aFinaFakturoid\Refunds\CancellationWaits;
use Elcreator\aFinaFakturoid\Refunds\Refund;
use Elcreator\aFinaFakturoid\Refunds\Refunds;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * What the two consumers of a connection do with an event (spec §4.1, §4.2, §10.3):
 *
 * - rule 1: an event the package published itself is acknowledged and nothing else;
 * - rule 2: a capture Fakturoid is the provider of (an internal capture of a Fakturoid payment, FK08) issues nothing
 *   and posts nothing back;
 * - the order is read through the order port, never from the event, and only an order of the configured
 *   `orders.commerce_source` (when set) is handled;
 * - an order aFina gives to another invoicing service ends the delivery as skipped, an undecided one parks it with
 *   aFina's code (NotOurOrder); of a payment of several orders only Fakturoid's are posted;
 * - a review is raised and the delivery acknowledged; every other error goes through OutcomeMapper;
 * - `refunds.v1` hands each refunded order to Refunds (spec §13.1); a cancelled order with documents in the
 *   connection goes to Cancellations (§13.3), whatever the triggers say; only a fresh cancellation runs by itself
 *   (CancellationOrigins), any other is left to a person. One that waits for an open payment gets its
 *   review once `orders.cancel_payment_wait_days` have passed since the first such wait of the order
 *   (CancellationWaits), or on the run at the park's deadline when that is earlier.
 */
final class InvoiceDelivery
{
    private const MIGRATION_RETRY_SECONDS = 300;

    public const SOURCE = 'afinafakturoid';
    private const DEADLINE_MARGIN_SECONDS = 300;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly OrderReader $orders,
        private readonly InvoiceExporter $exporter,
        private readonly OutcomeMapper $mapper,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly ?ProformaExporter $proformas = null,
        private readonly ?FinalInvoices $finals = null,
        private readonly ?Refunds $refunds = null,
        private readonly ?Cancellations $cancellations = null,
        private readonly ?DeliveryQueries $deliveries = null,
        private readonly ?Parking $parking = null,
        private readonly ?CancellationWaits $waits = null,
        private readonly ?CancellationOrigins $origins = null,
        private readonly OrderClaims $claims = new OrderClaims(),
        private readonly ?EmailPolicy $emails = null,
    ) {
    }

    /** Nothing issued for an event of the shop's history is emailed. */
    private function withEmailPolicy(IntegrationEvent $event, \Closure $handle): DeliveryOutcome
    {
        return $this->emails === null ? $handle() : $this->emails->during($event, $handle);
    }

    /**
     * `refunds.v1`: each refunded order on its own, as the orders of one capture (each()): one that waits, fails or
     * raises a review holds back none of the others. Rule 2 does not apply: a refund of a Fakturoid bank payment (after
     * KR-17) is corrected the same way.
     */
    public function refund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        return $this->withEmailPolicy($event, fn (): DeliveryOutcome => $this->onRefund($connectionId, $event));
    }

    private function onRefund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        // Between the update of aFina and its migrations nobody can tell such a refund, and a correction cannot be taken back.
        if ($event->source === 'afina' && class_exists(MirroredRefunds::class) && !MirroredRefunds::installed(DB::connection())) {
            return $this->mapper->map(new WaitingFor(WaitingFor::AWAITING_AFINA_MIGRATION, "aFina's migrations have not run, so it cannot tell whether the refund needs a correction.",
                [['source' => 'afina', 'entity_type' => 'payment', 'entity_id' => $event->source_entity_id]], wakeAt: Carbon::now()->addSeconds(self::MIGRATION_RETRY_SECONDS)));
        }

        // Money an accounting service took away, taken out of aFina too: nothing was sold back. An aFina before 0.1.96 cannot tell.
        if (class_exists(MirroredRefunds::class) && (new MirroredRefunds())->follows($event)) {
            return DeliveryOutcome::succeeded(['skipped' => 'follows_accounting_service']);
        }

        $connection = $this->connections->get($connectionId);

        if ($this->refunds === null) {
            return DeliveryOutcome::succeeded(['skipped' => 'refunds']);
        }

        try {
            $refunds = Refund::fromEvent($event);
            $run = function (Refund $refund) use ($connection): array {
                if (!$this->orders->ourSource($connection, $refund->commerceSource) && !$this->cancellations?->concerns($connection, $refund->commerceSource, $refund->orderLocalId)) {
                    return ['skipped' => 'other_source', 'order_local_id' => $refund->orderLocalId];
                }

                return $this->refunds->handle($connection, $refund, $this->clients->forConnection($connection));
            };

            return match (count($refunds)) {
                0 => DeliveryOutcome::succeeded(['skipped' => 'no_order']),
                1 => DeliveryOutcome::succeeded($run($refunds[0])),
                default => $this->each($connection, $refunds, $run, static fn (Refund $r) => [$r->commerceSource, $r->orderLocalId]),
            };
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /** `payments.v1`: a capture issues the invoice (`on_payment`) and is posted as a payment on it. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        return $this->withEmailPolicy($event, fn (): DeliveryOutcome => $this->onPayment($connectionId, $event));
    }

    private function onPayment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        try {
            $captures = Capture::fromEvent($event);

            if (($captures[0] ?? null)?->provider === 'fakturoid') {
                return DeliveryOutcome::succeeded(['skipped' => 'fakturoid_capture']);
            }

            if ($captures === []) {
                return DeliveryOutcome::succeeded(['skipped' => 'no_order']);
            }

            if (count($captures) === 1) {
                return DeliveryOutcome::succeeded($this->capture($connection, $captures[0]));
            }

            return $this->each($connection, $captures, fn (Capture $capture) => $this->capture($connection, $capture),
                static fn (Capture $c) => [$c->commerceSource, $c->orderLocalId]);
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /**
     * A payment or a refund of several orders: each order on its own, so one that waits or fails holds back none of the others.
     * An order that fails permanently gets a review on its own subject with the failure's code (durable and visible),
     * and the event still parks on the subjects of the waiting orders; it fails permanently only when none is left
     * waiting. A failure that may pass retries the whole event. When it runs again, the orders already done are found
     * by their references and payments, without a write to Fakturoid.
     *
     * @template T of object
     * @param list<T> $items
     * @param \Closure(T): array<string, mixed> $run
     * @param \Closure(T): array{0: string, 1: string} $order the item's order source and local id
     */
    private function each(Connection $connection, array $items, \Closure $run, \Closure $order): DeliveryOutcome
    {
        $receipts = [];
        $waits = [];
        $retry = null;
        $permanent = null;

        foreach ($items as $item) {
            [$source, $localId] = $order($item);

            try {
                $receipts[] = $run($item);
            } catch (WaitingFor $e) {
                $waits[] = $e;
                $receipts[] = ['order_local_id' => $localId, 'waiting' => $e->errorCode];
            } catch (NotOurOrder $e) {
                if ($e->undecided()) {
                    $waits[] = $e->wait();
                    $receipts[] = ['order_local_id' => $localId, 'waiting' => $e->errorCode];
                } else {
                    $receipts[] = ['order_local_id' => $localId] + (array) $e->decision->outcome()?->receipt;
                }
            } catch (ReviewRequired $e) {
                $receipts[] = ['order_local_id' => $localId] + (array) $this->reviews->settle($e, $connection)->receipt;
            } catch (\Throwable $e) {
                $outcome = $this->fail($connection, $e);

                if ($outcome->kind !== DeliveryOutcome::PERMANENT) {
                    $retry ??= $outcome;

                    continue;
                }

                $permanent ??= $outcome;
                $code = strtoupper((string) $outcome->code);
                $code = preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) === 1 ? $code : 'DELIVERY_FAILED';
                $review = $this->reviews->raise($connection->id(), $connection->environment(), $code,
                    substr("order:{$source}:{$localId}", 0, 128), ['order_local_id' => $localId]);
                $receipts[] = ['order_local_id' => $localId, 'failed' => $code, 'review_id' => $review->id];
            }
        }

        if ($retry !== null) {
            return $retry;
        }

        if ($waits !== []) {
            $wakeOn = array_values(array_unique(array_merge(...array_map(static fn (WaitingFor $w) => $w->wakeOn, $waits)), SORT_REGULAR));

            return $this->mapper->map(new WaitingFor($waits[0]->errorCode, implode(' ', array_map(static fn (WaitingFor $w) => $w->getMessage(), $waits)), $wakeOn, remedyKey: $waits[0]->remedy()));
        }

        return $permanent ?? DeliveryOutcome::succeeded(['orders' => $receipts]);
    }

    /**
     * `orders.v1` (under `invoice.trigger=on_status` or `proforma.trigger=on_order`): an order whose payment method asks
     * for a proforma gets one (OrderCreated, or OrderUpdated when the method came later, K45); otherwise an order
     * reaching one of `invoice.supply_statuses` issues its invoice.
     */
    public function order(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        return $this->withEmailPolicy($event, fn (): DeliveryOutcome => $this->onOrder($connectionId, $event));
    }

    private function onOrder(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);
        $this->origins?->watch($connection);
        $onStatus = (string) $this->settings->get($connection, 'invoice.trigger', InvoiceExporter::ON_PAYMENT) === InvoiceExporter::ON_STATUS;
        $onOrder = $this->proformas !== null && ProformaTrigger::automatic($connection, $this->settings);
        // A proforma that may exist is looked up whatever the triggers, the payment method or the order say now.
        $pending = $this->proformas !== null && $event->source_entity_type === 'order' && $this->proformas->pending($connection, $event->source, $event->source_entity_id);
        // Documents of the order in this connection: its cancellation concerns them whatever the triggers (§13.3).
        $documents = $this->cancellations !== null && $event->source_entity_type === 'order' && $this->cancellations->concerns($connection, $event->source, $event->source_entity_id);
        // An invoice whose create is in flight: its cancellation waits until the reference is attached.
        $inFlight = $this->cancellations !== null && $event->source_entity_type === 'order' && $this->cancellations->invoiceInFlight($connection, $event->source, $event->source_entity_id);

        if (!$onStatus && !$onOrder && !$pending && !$documents && !$inFlight) {
            return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
        }

        // The intent was made for this source: a source setting changed since does not stop its lookup.
        if ($event->source_entity_type !== 'order' || (!$pending && !$documents && !$inFlight && !$this->orders->ourSource($connection, $event->source))) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        try {
            try {
                $order = $this->orders->read($connection, $event->source_entity_id);
            } catch (OrderRefused $e) {
                if ($e->errorCode === OrderRefused::ORDER_CANCELLED && $inFlight) {
                    return $this->mapper->map(new WaitingFor(WaitingFor::AWAITING_INVOICE, "The invoice of order {$event->source_entity_id} may be issued but is not attached yet; its cancellation is handled once it is.",
                        [['source' => $event->source, 'entity_type' => 'order', 'entity_id' => $event->source_entity_id]]));
                }

                if ($e->errorCode === OrderRefused::ORDER_CANCELLED && $this->cancellations !== null && ($pending || $documents)) {
                    return DeliveryOutcome::succeeded($this->cancelled($connection, $event, $pending, $e));
                }

                if ($pending && ($receipt = $this->recoverPending($connection, $event->source, $event->source_entity_id, $e)) !== null) {
                    return DeliveryOutcome::succeeded($receipt);
                }

                // Most updates of a cancelled, deleted or unknown order are no invoice trigger at all.
                if (in_array($e->errorCode, [OrderRefused::ORDER_CANCELLED, OrderRefused::ORDER_DELETED, OrderRefused::ORDER_NOT_FOUND], true)) {
                    return DeliveryOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
                }

                throw $e;
            }

            if ($documents) {
                $this->waits?->end($connection, $event->source, $event->source_entity_id);
            }

            // A cancellation that waited for a payment and whose order was restored meanwhile: the restoring event, delivered
            // next, acts on the live order. This one would date it by the cancellation.
            if ($documents && $this->park($connection, $event)?->code === WaitingFor::AWAITING_PAYMENT_OUTCOME) {
                return DeliveryOutcome::succeeded(['skipped' => 'order_not_cancelled']);
            }

            if ($order->source !== $event->source) {
                // The shop now names the id under another source: the proforma of the event's source is looked up
                // from its intent and held, never sent again.
                if ($pending && ($receipt = $this->proformas->recoverGone($connection, $event->source, $event->source_entity_id, $this->clients->forConnection($connection),
                    ProformaExporter::SOURCE_CHANGED)) !== null) {
                    return DeliveryOutcome::succeeded($receipt);
                }

                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            // Documents alone let only a cancellation through; a live order goes no further without its source and a trigger.
            if (!$pending && !$this->orders->ourSource($connection, $event->source)) {
                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            if (!$onStatus && !$onOrder && !$pending) {
                return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
            }

            $proforma = $pending || ($onOrder && ProformaTrigger::qualifies($connection, $this->settings, $order))
                ? $this->proformas->issue($connection, $order, $this->clients->forConnection($connection), ProformaExporter::ON_ORDER)
                : null;

            // The supply of an order with a tax-document proforma is its final invoice (FK08, §11.4), dated by the event (LB-CZ-VAT-21).
            if ($proforma !== null && !isset($proforma['skipped']) && $this->finals !== null && FinalInvoices::trigger($connection, $this->settings) === FinalInvoices::ON_STATUS
                && $this->finals->applies($connection, $order) && $this->orders->supplied($connection, $order)) {
                return DeliveryOutcome::succeeded($proforma + ['final' => $this->finals->settle($connection, $order, $this->clients->forConnection($connection),
                    FinalInvoices::ON_STATUS, $this->eventDay($connection, $event))]);
            }

            // A skipped proforma (paid, invoiced, another connection) leaves the order to the invoice's trigger.
            if (!$onStatus) {
                return DeliveryOutcome::succeeded($proforma ?? ['skipped' => 'payment_method']);
            }

            if ($proforma !== null && !isset($proforma['skipped'])) {
                return DeliveryOutcome::succeeded($proforma);
            }

            if (!$this->orders->supplied($connection, $order)) {
                return DeliveryOutcome::succeeded(['skipped' => 'status']);
            }

            $triggerAt = Timestamp::parse($event->occurred_at);

            return DeliveryOutcome::succeeded($this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_STATUS, null,
                $triggerAt === null ? null : \DateTimeImmutable::createFromInterface($triggerAt)));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /**
     * A cancelled order (§13.3): a proforma that may exist without a reference is recovered and held first; then each
     * document of the order in the connection is cancelled or corrected, or raises its review, or waits for an open
     * payment. A referenced proforma is held only when it stays uncancelled, so a wait asks nobody. A cancellation not known
     * to be fresh writes nothing and is left to a person. The day of a correction is the day the order was cancelled
     * (LB-CZ-VAT-42-3), not the day of a later event.
     *
     * @return array<string, mixed>
     */
    private function cancelled(Connection $connection, IntegrationEvent $event, bool $pending, OrderRefused $refusal): array
    {
        $attached = $pending && $this->cancellations->hasProforma($connection, $event->source, $event->source_entity_id);
        $receipt = $pending ? $this->recovered($connection, $event, $refusal, !$attached) : [];
        $hold = fn (): array => $attached ? $this->recovered($connection, $event, $refusal, true) : $receipt;
        $order = $this->orders->snapshot($event->source_entity_id);

        // Checked here too, not only right before a write: another shop's or environment's order raises no review and waits for nothing.
        if ($order->source !== $event->source || !$this->orders->ourSource($connection, $order->source)) {
            return $hold() + ['cancellation' => ['skipped' => 'other_source']];
        }

        if ($order->environment !== $connection->environment()) {
            return $hold() + ['cancellation' => ['skipped' => 'other_environment']];
        }

        $sentAt = $this->cancellations->correctionSentAt($connection, $order);
        $origin = $this->origins?->judge($connection, $event, $order, $sentAt) ?? new CancellationOrigin(CancellationOrigin::ASK);

        if ($origin->verdict === CancellationOrigin::LATER) {
            return $receipt + ['cancellation' => ['skipped' => 'later_event']];
        }

        if ($origin->verdict === CancellationOrigin::ASK) {
            return $receipt + ['cancellation' => $this->cancellations->ask($connection, $order, $this->clients->forConnection($connection), $origin->at)];
        }

        // aFina's record of the change is gone: a correction already sent keeps the day it was sent with.
        $day = !$origin->recorded && $sentAt?->greaterThanOrEqualTo($origin->at) ? $this->cancellations->correctionSentDay($connection, $order) : null;
        $day ??= $origin->at->copy()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
        $this->waits?->begin($connection, $event->source, $event->source_entity_id, $origin->at);

        try {
            $cancellation = $this->cancellations->order($connection, $order, $this->clients->forConnection($connection), $day,
                fn (): bool => $this->orders->stillCancelled($connection, $event->source_entity_id, $event->source), $this->waitOver($connection, $event));
        } catch (WaitingFor $e) {
            throw $this->limited($connection, $event, $e);
        }

        // An unsettled payment keeps its start: a later event of the order asks again instead of waiting anew.
        if (!in_array(ReviewRequired::CANCEL_PAYMENT_UNSETTLED, array_column($cancellation, 'review'), true)) {
            $this->waits?->end($connection, $event->source, $event->source_entity_id);
        }

        $proforma = $cancellation['proforma'] ?? [];
        $settled = isset($proforma['cancelled']) || in_array($proforma['skipped'] ?? null, ['cancelled', 'order_not_cancelled'], true);

        return ($settled ? $receipt : $hold()) + ['cancellation' => $cancellation];
    }

    /** @return array<string, mixed> the receipt of recoverPending(), or of its review; a lookup still in doubt parks the delivery (WaitingFor) */
    private function recovered(Connection $connection, IntegrationEvent $event, OrderRefused $refusal, bool $hold): array
    {
        try {
            return $this->recoverPending($connection, $event->source, $event->source_entity_id, $refusal, $hold) ?? [];
        } catch (ReviewRequired $e) {
            return (array) $this->reviews->settle($e, $connection)->receipt;
        }
    }

    /** What the event's orders.v1 delivery was parked for before this run; null when it was not. */
    private function park(Connection $connection, IntegrationEvent $event): ?DeliveryPark
    {
        return $this->deliveries?->find(OrdersSubscriber::consumerId($connection->id()), $event->event_id)?->park;
    }

    /**
     * The wait for an open payment, counted from the order's first one. The kernel's rechecks go on (a payment may end
     * without an event); only the one that would come after the limit is moved to it, so the review is not late. Not the
     * park's `until`: the kernel would keep it for every later wait of the delivery.
     */
    private function limited(Connection $connection, IntegrationEvent $event, WaitingFor $wait): WaitingFor
    {
        if ($this->waits === null) {
            return $wait;
        }

        $this->waits->wait($connection, $event->source, $event->source_entity_id);
        $end = $this->waitEnd($connection, $event);
        $now = Carbon::now();
        $recheck = $this->parking === null ? null : $now->copy()->addSeconds($this->parking->recheckSeconds($this->park($connection, $event)?->rechecks ?? 0));

        if ($end === null || ($recheck !== null && $end->greaterThan($recheck))) {
            return $wait;
        }

        // The kernel ignores a time already past, such as a limit reached during this run.
        return new WaitingFor($wait->errorCode, $wait->getMessage(), $wait->wakeOn, $end->max($now->copy()->addSecond()));
    }

    /** When the order's wait for an open payment ends: after its own limit, or the kernel's for this consumer when that is shorter. */
    private function waitEnd(Connection $connection, IntegrationEvent $event): ?Carbon
    {
        $days = $this->waits?->days($connection);

        return $days === null ? null : $this->waits->since($connection, $event->source, $event->source_entity_id)
            ?->addDays($this->parking === null ? $days : min($days, $this->parking->maxDays(OrdersSubscriber::consumerId($connection->id()))));
    }

    /**
     * Whether the wait for an open payment has ended: its own limit (waitEnd()), or the delivery's park is at its
     * deadline, as the kernel counts it (a limit lowered meanwhile applies at once): its worker buries a delivery that
     * parks again then (parked_expired). The latter a little early, as this run takes time.
     */
    private function waitOver(Connection $connection, IntegrationEvent $event): bool
    {
        if ($this->waitEnd($connection, $event)?->lessThanOrEqualTo(Carbon::now())) {
            return true;
        }

        $park = $this->park($connection, $event);

        if ($this->parking === null || $park?->since === null) {
            return false;
        }

        return $this->parking->deadline(OrdersSubscriber::consumerId($connection->id()), $park->since, $park->until) <= Carbon::now()->addSeconds(self::DEADLINE_MARGIN_SECONDS);
    }

    /** The day of the event in `fakturoid.timezone`; null when its time is not readable (never today instead). */
    private function eventDay(Connection $connection, IntegrationEvent $event): ?string
    {
        $at = Timestamp::parse($event->occurred_at);

        return $at === null ? null : \DateTimeImmutable::createFromInterface($at)
            ->setTimezone(new \DateTimeZone((string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague')))->format('Y-m-d');
    }

    /**
     * The proforma of an order the reader refuses (cancelled, deleted, another environment), from the unchecked
     * snapshot, or from its intent when the shop no longer knows the order; null when there is none to finish.
     *
     * @return array<string, mixed>|null
     */
    private function recoverPending(Connection $connection, string $source, string $localId, OrderRefused $refusal, bool $hold = true): ?array
    {
        $client = $this->clients->forConnection($connection);

        try {
            $snapshot = $this->orders->snapshot($localId);
        } catch (OrderRefused $gone) {
            return $this->proformas?->recoverGone($connection, $source, $localId, $client, $gone->errorCode);
        }

        return $this->proformas?->recoverPending($connection, $snapshot, $client, $refusal->errorCode, $hold);
    }

    /** @return array<string, mixed> */
    private function capture(Connection $connection, Capture $capture): array
    {
        // An order with a proforma: its payment goes on the proforma (§12.2), whatever the order's filters say now.
        if ($this->proformas !== null && ($receipt = $this->proformas->capture($connection, $capture, $this->clients->forConnection($connection), $this->orders)) !== null) {
            return $receipt + ['order_local_id' => $capture->orderLocalId];
        }

        if (!$this->orders->ourSource($connection, $capture->commerceSource)) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        try {
            $order = $this->orders->read($connection, $capture->orderLocalId);
        } catch (OrderRefused $e) {
            // What stops an order here is no failure when another service has it.
            $this->claims->refuseForeign(OrderClaims::standIn($connection, $capture->commerceSource, $capture->orderLocalId, $capture->money->currency));

            throw $e;
        }

        // The order port takes no source: an order of another shop with the same id is not this order.
        if ($order->source !== $capture->commerceSource) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_PAYMENT, $capture);
    }

    private function fail(Connection $connection, \Throwable $e): DeliveryOutcome
    {
        if ($e instanceof ReviewRequired) {
            return $this->reviews->settle($e, $connection);
        }

        if ($e instanceof WaitingFor) {
            return $this->mapper->map($e);
        }

        return $this->mapper->map($e, fn (): bool => $this->clients->forConnection($connection)->ping());
    }
}
