<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The cancellations this package began and has not finished (table `fakturoid_cancellation_waits`): when the order was
 * cancelled, which dates its correction, since when it waits for an open payment, and how long it may
 * (`orders.cancel_payment_wait_days`). The kernel's own park start does not serve: it is kept per delivery, so each
 * order event has another one, and a retry clears it.
 */
final class CancellationWaits
{
    public const TABLE = 'fakturoid_cancellation_waits';
    public const DEFAULT_DAYS = 10;

    public function __construct(private readonly Settings $settings, private readonly ?string $db = null)
    {
    }

    /** The limit in days; a value that is no positive whole number is the default, never an endless wait. */
    public function days(Connection $connection): int
    {
        $days = $this->settings->get($connection, 'orders.cancel_payment_wait_days', self::DEFAULT_DAYS);
        $days = is_int($days) || is_string($days) ? filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return $days === false ? self::DEFAULT_DAYS : $days;
    }

    public function since(Connection $connection, string $orderSource, string $orderLocalId): ?Carbon
    {
        $since = $this->row($connection, $orderSource, $orderLocalId)->value('waiting_since');

        return $since === null ? null : Carbon::parse($since);
    }

    /** When the order was cancelled whose cancellation the package began; null when it began none. */
    public function cancelledAt(Connection $connection, string $orderSource, string $orderLocalId): ?Carbon
    {
        $at = $this->row($connection, $orderSource, $orderLocalId)->value('cancelled_at');

        return $at === null ? null : Carbon::parse($at);
    }

    /** Notes that the cancellation of `$at` is begun; another one of the same order starts the wait anew. */
    public function begin(Connection $connection, string $orderSource, string $orderLocalId, Carbon $at): void
    {
        $at = $at->copy()->setTimezone(Carbon::now()->getTimezone());
        $this->db()->table(self::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'order_source' => $orderSource,
            'order_local_id' => $orderLocalId, 'cancelled_at' => $at]);
        $this->row($connection, $orderSource, $orderLocalId)->where('cancelled_at', '!=', $at)->update(['cancelled_at' => $at, 'waiting_since' => null]);
    }

    /** Starts the count of a begun cancellation's wait unless it runs already. */
    public function wait(Connection $connection, string $orderSource, string $orderLocalId): void
    {
        $this->row($connection, $orderSource, $orderLocalId)->whereNull('waiting_since')->update(['waiting_since' => Carbon::now()]);
    }

    public function end(Connection $connection, string $orderSource, string $orderLocalId): void
    {
        $this->row($connection, $orderSource, $orderLocalId)->delete();
    }

    private function row(Connection $connection, string $orderSource, string $orderLocalId): Builder
    {
        return $this->db()->table(self::TABLE)
            ->where(['connection_id' => $connection->id(), 'order_source' => $orderSource, 'order_local_id' => $orderLocalId]);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
