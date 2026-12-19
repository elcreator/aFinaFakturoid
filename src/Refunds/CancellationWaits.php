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
 * Since when a cancelled order waits for an open payment (table `fakturoid_cancellation_waits`), and how long it may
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

    /** Starts the count unless it runs already, and answers its start. */
    public function begin(Connection $connection, string $orderSource, string $orderLocalId): Carbon
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'order_source' => $orderSource,
            'order_local_id' => $orderLocalId, 'waiting_since' => $now]);

        return $this->since($connection, $orderSource, $orderLocalId) ?? $now;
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
