<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFinaFakturoid\Delivery\OrdersSubscriber;
use Elcreator\aFinaFakturoid\Orders\OrderReader;

/**
 * Whether a cancelled order was cancelled now or long ago. An order event says only that the order changed, and tax
 * documents cannot be taken back, so a cancellation runs by itself only when
 *
 * - aFina's record of the order's statuses shows that this very event cancelled it; or
 * - it shows another event did, which was meant for this connection and came after the package began to handle that
 *   status as cancelled (watch()): its delivery was lost, ignored or still waits; or
 * - this package began that cancellation already (CancellationWaits, or a correction sent and not attached yet).
 *
 * Everything else, also an aFina without the record, is left to a person.
 */
final class CancellationOrigins
{
    private const CURSOR = 'cancelled_statuses';
    private const UNFINISHED = [DeliveryStatus::QUEUED, DeliveryStatus::RUNNING, DeliveryStatus::RETRY, DeliveryStatus::PARKED];

    /** @param OrderStatusHistoryInterface|null $history null: an aFina older than the reader */
    public function __construct(
        private readonly OrderReader $orders,
        private readonly CancellationWaits $waits,
        private readonly CheckpointRepository $checkpoints,
        private readonly DeliveryQueries $deliveries,
        private readonly ?OrderStatusHistoryInterface $history = null,
    ) {
    }

    /**
     * Notes since when each of `orders.cancelled_statuses` is handled, on every order event: a status added later
     * starts then, and one removed and added again starts anew.
     */
    public function watch(Connection $connection): void
    {
        $statuses = $this->orders->cancelledStatuses($connection);
        $known = $this->checkpoints->get(self::scope($connection))?->cursor['since'] ?? [];

        if (array_diff($statuses, array_keys($known)) === [] && array_diff(array_keys($known), $statuses) === []) {
            return;
        }

        $this->checkpoints->locked(self::scope($connection), static function (Checkpoint $current) use ($statuses): array {
            $known = $current->cursor['since'] ?? [];
            $since = [];

            foreach ($statuses as $status) {
                $since[$status] = $known[$status] ?? Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z');
            }

            // An object also when the statuses are 0, 1, 2…
            return ['since' => (object) $since];
        });
    }

    /** @param Carbon|null $sent when the correction of a cancellation was sent that is not attached yet */
    public function judge(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, ?Carbon $sent = null): CancellationOrigin
    {
        $statuses = $this->orders->cancelledStatuses($connection);
        $after = $this->history?->change($event)->after;

        // The event left the order in another status, so the cancellation came later, with an event of its own.
        if ($after !== null && !in_array($after, $statuses, true)) {
            return new CancellationOrigin(CancellationOrigin::LATER);
        }

        $last = $this->history?->lastEntered($order->source, $order->environment, $order->localId, $statuses);
        $at = $last?->at === null ? null : Carbon::instance($last->at)->startOfSecond();
        $own = $last?->eventId !== null && $last->eventId === $event->event_id;
        $delivery = $own || $last?->eventId === null ? null
            : $this->deliveries->find(OrdersSubscriber::consumerId($connection->id()), $last->eventId)?->status;

        $unfinished = in_array($delivery, self::UNFINISHED, true);

        if ($at !== null && ($own || ($delivery !== null && !$unfinished && $this->since($connection, (int) $last->after)?->lessThan($at) === true))) {
            return new CancellationOrigin(CancellationOrigin::RUN, $at);
        }

        foreach ([$this->waits->cancelledAt($connection, $order->source, $order->localId), $sent] as $begun) {
            // Begun before the latest cancellation: that was an earlier one, and the order was restored since.
            if ($begun !== null && ($at === null || $begun->greaterThanOrEqualTo($at))) {
                return new CancellationOrigin(CancellationOrigin::RUN, $at ?? $begun, $at !== null);
            }
        }

        return new CancellationOrigin($unfinished ? CancellationOrigin::LATER : CancellationOrigin::ASK, $at);
    }

    private function since(Connection $connection, int $status): ?Carbon
    {
        $since = $this->checkpoints->get(self::scope($connection))?->cursor['since'][$status] ?? null;

        return is_string($since) ? Carbon::parse($since) : null;
    }

    private static function scope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope(OrdersSubscriber::consumerId($connection->id()), self::CURSOR, $connection->id(), '', $connection->environment());
    }
}
