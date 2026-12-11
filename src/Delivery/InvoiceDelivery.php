<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Refunds\Cancellations;
use Elcreator\aFinaFakturoid\Refunds\Refund;
use Elcreator\aFinaFakturoid\Refunds\Refunds;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * What the two consumers of a connection do with an event (spec §4.1, §4.2, §10.3):
 *
 * - rule 1: an event the package published itself is acknowledged and nothing else;
 * - rule 2: a capture Fakturoid is the provider of (an internal capture of a Fakturoid payment, FK08) issues nothing
 *   and posts nothing back;
 * - the order is read through the order port, never from the event, and only an order of the configured
 *   `orders.commerce_source` (when set) is handled;
 * - a review is raised and the delivery acknowledged; every other error goes through OutcomeMapper;
 * - `refunds.v1` hands each refunded order to Refunds (spec §13.1); a cancelled order with documents in the
 *   connection goes to Cancellations (§13.3), whatever the triggers say.
 */
final class InvoiceDelivery
{
    public const SOURCE = 'afinafakturoid';

    /** How soon a delivery runs again when a review it parks on was closed while it ran (waiting()). */
    public const CLOSED_REVIEW_WAKE_SECONDS = 5;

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
    ) {
    }

    /** When the running consumer call started (waiting()). */
    private ?\Carbon\Carbon $ranFrom = null;

    /**
     * `refunds.v1`: each refunded order on its own, as the orders of one capture (each()): one that waits, fails or
     * raises a review holds back none of the others. Rule 2 does not apply: a refund of a Fakturoid bank payment (after
     * KR-17) is corrected the same way.
     */
    public function refund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        $this->ranFrom = \Carbon\Carbon::now();

        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        if ($this->refunds === null) {
            return DeliveryOutcome::succeeded(['skipped' => 'refunds']);
        }

        try {
            $refunds = Refund::fromEvent($event);
            $run = function (Refund $refund) use ($connection): array {
                if (!$this->ourSource($connection, $refund->commerceSource) && !$this->cancellations?->concerns($connection, $refund->commerceSource, $refund->orderLocalId)) {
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
        $this->ranFrom = \Carbon\Carbon::now();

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

            return $this->waiting(new WaitingFor($waits[0]->errorCode, implode(' ', array_map(static fn (WaitingFor $w) => $w->getMessage(), $waits)), $wakeOn));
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
        $this->ranFrom = \Carbon\Carbon::now();

        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);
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
        if ($event->source_entity_type !== 'order' || (!$pending && !$documents && !$inFlight && !$this->ourSource($connection, $event->source))) {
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
            if (!$pending && !$this->ourSource($connection, $event->source)) {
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
     * A cancelled order (§13.3): a proforma that may exist is recovered and held first, as before; then each document of
     * the order in the connection is cancelled or corrected, or raises its review. The day of a correction is the day of
     * the cancellation (LB-CZ-VAT-42-3), else today.
     *
     * @return array<string, mixed>
     */
    private function cancelled(Connection $connection, IntegrationEvent $event, bool $pending, OrderRefused $refusal): array
    {
        $receipt = [];

        if ($pending) {
            // A lookup still in doubt parks the whole delivery (WaitingFor); the cancellation runs again on its wake.
            try {
                $receipt = $this->recoverPending($connection, $event->source, $event->source_entity_id, $refusal) ?? [];
            } catch (ReviewRequired $e) {
                $receipt = (array) $this->reviews->settle($e, $connection)->receipt;
            }
        }

        $order = $this->orders->snapshot($event->source_entity_id);

        if ($order->source !== $event->source) {
            return $receipt + ['cancellation' => ['skipped' => 'other_source']];
        }

        $day = $this->eventDay($connection, $event) ?? \DateTimeImmutable::createFromInterface(Timestamp::parse($event->occurred_at) ?? new \DateTimeImmutable())
            ->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');

        return $receipt + ['cancellation' => $this->cancellations->order($connection, $order, $this->clients->forConnection($connection), $day)];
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
    private function recoverPending(Connection $connection, string $source, string $localId, OrderRefused $refusal): ?array
    {
        $client = $this->clients->forConnection($connection);

        try {
            $snapshot = $this->orders->snapshot($localId);
        } catch (OrderRefused $gone) {
            return $this->proformas?->recoverGone($connection, $source, $localId, $client, $gone->errorCode);
        }

        return $this->proformas?->recoverPending($connection, $snapshot, $client, $refusal->errorCode);
    }

    /** @return array<string, mixed> */
    private function capture(Connection $connection, Capture $capture): array
    {
        // An order with a proforma: its payment goes on the proforma (§12.2), whatever the order's filters say now.
        if ($this->proformas !== null && ($receipt = $this->proformas->capture($connection, $capture, $this->clients->forConnection($connection), $this->orders)) !== null) {
            return $receipt + ['order_local_id' => $capture->orderLocalId];
        }

        if (!$this->ourSource($connection, $capture->commerceSource)) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        $order = $this->orders->read($connection, $capture->orderLocalId);

        // The order port takes no source: an order of another shop with the same id is not this order.
        if ($order->source !== $capture->commerceSource) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_PAYMENT, $capture);
    }

    private function ourSource(Connection $connection, string $source): bool
    {
        $configured = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        return $configured === '' || $configured === $source;
    }

    private function fail(Connection $connection, \Throwable $e): DeliveryOutcome
    {
        if ($e instanceof ReviewRequired) {
            return $this->reviews->settle($e, $connection);
        }

        if ($e instanceof WaitingFor) {
            return $this->waiting($e);
        }

        return $this->mapper->map($e, fn (): bool => $this->clients->forConnection($connection)->ping());
    }

    /**
     * The park of a delivery waiting for review items. Closing an item wakes only a delivery already parked (KR-47), so
     * one closed while this delivery ran (after it was raised, while other orders were handled) would wake nothing: the
     * delivery then runs again in a few seconds instead of at its safety recheck. Only an item closed during this run
     * counts, so a wait that outlives its item backs off as before.
     */
    private function waiting(WaitingFor $e): DeliveryOutcome
    {
        $outcome = $this->mapper->map($e);

        if ($outcome->kind !== DeliveryOutcome::PARKED || $this->ranFrom === null) {
            return $outcome;
        }

        foreach ($e->wakeOn as $subject) {
            $id = ($subject['entity_type'] ?? null) === 'fakturoid_review' ? (int) ($subject['entity_id'] ?? 0) : 0;
            $item = $id > 0 ? $this->reviews->find($id) : null;

            // Stored to the second: the second the run started counts as during it.
            if ($item !== null && !$item->isOpen() && \Carbon\Carbon::parse($item->updatedAt)->greaterThanOrEqualTo($this->ranFrom->copy()->startOfSecond())) {
                return DeliveryOutcome::park($outcome->code, $outcome->error, $e->wakeOn, null, $outcome->remedy, \Carbon\Carbon::now()->addSeconds(self::CLOSED_REVIEW_WAKE_SECONDS));
            }
        }

        return $outcome;
    }
}
