<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Support\Times;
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
        $row = $this->row($connection, $orderSource, $orderLocalId)->first();

        return $row === null ? null : Times::read($row, 'waiting_since', Times::LATER);
    }

    /** When the order was cancelled whose cancellation the package began; null when it began none. */
    public function cancelledAt(Connection $connection, string $orderSource, string $orderLocalId): ?Carbon
    {
        $row = $this->row($connection, $orderSource, $orderLocalId)->first();

        // Of two possible moments the earlier: a later cancellation is then asked about, never run as this one.
        return $row === null ? null : Times::read($row, 'cancelled_at', Times::EARLIER);
    }

    /** Notes that the cancellation of `$at` is begun; another one of the same order starts the wait anew. */
    public function begin(Connection $connection, string $orderSource, string $orderLocalId, Carbon $at): void
    {
        $values = Times::columns($this->db(), self::TABLE, 'cancelled_at', $at) + Times::zone($this->db(), self::TABLE);

        if ($this->db()->table(self::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'order_source' => $orderSource,
            'order_local_id' => $orderLocalId] + $values) === 1) {
            return;
        }

        $row = $this->row($connection, $orderSource, $orderLocalId)->first();

        if ($row !== null && !Times::same($row, 'cancelled_at', $at)) {
            $this->row($connection, $orderSource, $orderLocalId)->update($values + Times::columns($this->db(), self::TABLE, 'waiting_since', null));
        } elseif (isset($row->cancelled_ts) && (int) $row->cancelled_ts !== $at->getTimestamp()) {
            // A worker of an older version began this cancellation and left the seconds of the one before.
            $this->row($connection, $orderSource, $orderLocalId)->update($values);
        }
    }

    /** Starts the count of a begun cancellation's wait unless it runs already. */
    public function wait(Connection $connection, string $orderSource, string $orderLocalId): void
    {
        $row = $this->row($connection, $orderSource, $orderLocalId)->whereNull('waiting_since')->first();

        if ($row === null) {
            return;
        }

        $values = Times::columns($this->db(), self::TABLE, 'waiting_since', Carbon::now(), Times::LATER);
        // The row has one zone, the cancellation's, and since() reads the local time in it.
        $values['waiting_since'] = Times::inZoneOf($row, $values['waiting_since']);
        $this->row($connection, $orderSource, $orderLocalId)->whereNull('waiting_since')->update($values);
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
