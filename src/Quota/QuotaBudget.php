<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Quota;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Account\Plans;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The monthly request quota of each connection (spec §19.2–19.3, KR-10), in `fakturoid_quota`: one row per
 * connection and calendar month in `fakturoid.timezone`. Every write is one statement, so processes never lose a
 * count or take the same slot twice:
 *
 * - each answered request: `used = used + 1` (the row is created first with insert-or-ignore on its unique key);
 * - Fakturoid's own count (`account.json` `api_calls_used`, updated hourly) only ever raises `used`;
 * - the hourly refresh is claimed with a conditional `synced_at` update before it is fetched.
 *
 * The limit is `quota.monthly`: a number, or `auto` for the account's `api_calls_limit`, else the plan's (§19.2).
 */
final class QuotaBudget
{
    public const TABLE = 'fakturoid_quota';

    /** At or above this share health is `degraded: quota_low` (Fakturoid also warns at 75 %). */
    public const LOW_SHARE = 0.75;

    public const SYNC_EVERY_SECONDS = 3600;

    /**
     * account.json is updated hourly (A.9), so early in a month it may still report the month before; its count is
     * not taken during this many seconds after the month starts.
     */
    public const SYNC_GRACE_SECONDS = 7200;

    /**
     * Requests one MVP order costs: 6 to 9 (spec §19.3: subject lookup 1–3 and create 0–1, invoice lookup 1,
     * create 1, payment 1, PDF 1–2). The estimate takes the upper bound, so it errs on the safe side.
     */
    public const REQUESTS_PER_ORDER = 9;

    /** A poll starts with one cheap request (`events/paid.json`, spec §16.2). */
    public const REQUESTS_PER_POLL = 1;

    /** With `defer`, deliveries resume at this local time on the first day of the next month. */
    public const RESUME_TIME = '00:05';

    private const FORMAT = 'Y-m-d H:i:s';

    private readonly Clock $clock;

    public function __construct(private readonly Settings $settings, ?Clock $clock = null, private readonly ?string $db = null)
    {
        $this->clock = $clock ?? new Clock();
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    /** YYYY-MM of the connection's Fakturoid calendar. */
    public function month(Connection $connection): string
    {
        return $this->clock->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m');
    }

    /** Counts one answered request. */
    public function record(Connection $connection): void
    {
        $month = $this->open($connection);
        $this->table()->where($this->key($connection, $month))->update([
            'used' => DB::raw('used + 1'),
            'local_used' => DB::raw('local_used + 1'),
            'since_sync' => DB::raw('since_sync + 1'),
        ]);
    }

    public function used(Connection $connection): int
    {
        return (int) $this->table()->where($this->key($connection, $this->month($connection)))->value('used');
    }

    /**
     * Fakturoid's own count of the month, updated by Fakturoid hourly, so it may miss the requests since the last
     * sync: the estimate becomes that count plus them, never less than this package's own requests. Records the limit.
     */
    public function sync(Connection $connection, int $apiCallsUsed, ?int $limit): void
    {
        $month = $this->open($connection);
        $key = $this->key($connection, $month);

        if (!$this->inGrace($connection)) {
            // One statement, so a request counted meanwhile is neither lost nor counted twice.
            $estimate = DB::raw('CASE WHEN local_used > ' . $apiCallsUsed . ' + since_sync THEN local_used ELSE ' . $apiCallsUsed . ' + since_sync END');
            $this->table()->where($key)->update(['used' => $estimate, 'since_sync' => 0]);
        }

        $this->table()->where($key)->update(['limit' => $limit, 'synced_at' => $this->now()]);
    }

    /** Takes the hourly refresh of the account for this process; false when it ran within the hour. */
    public function claimSync(Connection $connection): bool
    {
        $month = $this->open($connection);
        $before = $this->clock->now()->modify('-' . self::SYNC_EVERY_SECONDS . ' seconds')->format(self::FORMAT);

        return $this->table()->where($this->key($connection, $month))
            ->where(static fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<=', $before))
            ->update(['synced_at' => $this->now()]) === 1;
    }

    /** UTC time of the last account refresh this month, if any. */
    public function syncedAt(Connection $connection): ?\DateTimeImmutable
    {
        $value = $this->table()->where($this->key($connection, $this->month($connection)))->value('synced_at');

        return $value === null ? null : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    /** Requests a month, or null when neither the settings nor the account tell. */
    public function limit(Connection $connection): ?int
    {
        $setting = $this->settings->get($connection, 'quota.monthly', 'auto');

        if (is_int($setting) || (is_string($setting) && ctype_digit($setting))) {
            return max(1, (int) $setting);
        }

        $account = AccountSnapshots::stored($connection);
        $limit = $account['api_calls_limit'] ?? null;

        if (is_int($limit) && $limit > 0) {
            return $limit;
        }

        return Plans::LIMITS[Plans::resolve($connection->config()['plan'] ?? 'auto', $account)] ?? null;
    }

    /** @return array{month: string, used: int, limit: ?int, share: ?float, orders_left: ?int} */
    public function usage(Connection $connection): array
    {
        $used = $this->used($connection);
        $limit = $this->limit($connection);

        return [
            'month' => $this->month($connection),
            'used' => $used,
            'limit' => $limit,
            'share' => $limit === null ? null : round($used / $limit, 4),
            'orders_left' => $limit === null ? null : intdiv(max(0, $limit - $used), self::REQUESTS_PER_ORDER),
        ];
    }

    public function exhausted(Connection $connection): bool
    {
        $limit = $this->limit($connection);

        return $limit !== null && $this->used($connection) >= $limit;
    }

    /** `continue` (the default: overage is billed, not blocked, A.6) or `defer`. */
    public function onExhausted(Connection $connection): string
    {
        return $this->settings->get($connection, 'quota.on_exhausted') === 'defer' ? 'defer' : 'continue';
    }

    /** UTC time deliveries resume under `defer`: the first day of the next month, 00:05 local. */
    public function resumeAt(Connection $connection): \DateTimeImmutable
    {
        $local = $this->clock->now()->setTimezone($this->settings->timeZone($connection));

        return $local->modify('first day of next month')->modify(self::RESUME_TIME)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** Takes today's "quota used up" warning for this process; false when it was logged today already. */
    public function claimWarning(Connection $connection): bool
    {
        $month = $this->open($connection);
        $today = $this->clock->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');

        return $this->table()->where($this->key($connection, $month))
            ->where(static fn ($q) => $q->whereNull('warned_on')->orWhere('warned_on', '<', $today))
            ->update(['warned_on' => $today]) === 1;
    }

    /**
     * Minutes between polls (spec §19.3): `poll.budget_share` of the requests left, spread evenly over the rest of
     * the month, never less than `poll.min_minutes`. With nothing left it is the rest of the month. An unknown limit
     * counts as the smallest plan's.
     */
    public function pollInterval(Connection $connection): int
    {
        $limit = $this->limit($connection) ?? Plans::LIMITS[Plans::ZDARMA];
        $remaining = max(0, $limit - $this->used($connection));
        $share = (float) $this->settings->get($connection, 'poll.budget_share', 0.2);
        $share = $share > 0 && $share <= 1 ? $share : 0.2;
        $minimum = max(1, (int) $this->settings->get($connection, 'poll.min_minutes', 5));
        $polls = (int) floor($remaining * $share / self::REQUESTS_PER_POLL);
        $minutesLeft = $this->minutesLeft($connection);

        return max($minimum, $polls < 1 ? $minutesLeft : (int) ceil($minutesLeft / $polls));
    }

    /** About how many more MVP orders the quota holds this month; null when the limit is unknown. */
    public function estimateOrdersLeft(Connection $connection): ?int
    {
        return $this->usage($connection)['orders_left'];
    }

    private function minutesLeft(Connection $connection): int
    {
        $now = $this->clock->now();
        $end = $now->setTimezone($this->settings->timeZone($connection))->modify('first day of next month')->setTime(0, 0);

        return max(1, (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 60));
    }

    private function inGrace(Connection $connection): bool
    {
        $local = $this->clock->now()->setTimezone($this->settings->timeZone($connection));
        $start = $local->modify('first day of this month')->setTime(0, 0);

        return $local->getTimestamp() - $start->getTimestamp() < self::SYNC_GRACE_SECONDS;
    }

    /** Creates the month's row if missing; answers the month. */
    private function open(Connection $connection): string
    {
        $month = $this->month($connection);
        $this->table()->insertOrIgnore($this->key($connection, $month) + ['used' => 0]);

        return $month;
    }

    /** @return array{connection_id: string, month: string} */
    private function key(Connection $connection, string $month): array
    {
        return ['connection_id' => $connection->id(), 'month' => $month];
    }

    private function now(): string
    {
        return $this->clock->now()->format(self::FORMAT);
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table(self::TABLE);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
