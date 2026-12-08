<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Quota;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Http\RequestGuard;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The connection around each request of its client (spec §19, §20.1):
 *
 * - before: a paused or disabled connection sends nothing at all (ConnectionInactive), and any other connection
 *   that is not active or degraded only the health reads of the connection check's client (`$checking`). Once an
 *   hour the account is refreshed (Fakturoid's request count); a used-up monthly quota under
 *   `quota.on_exhausted=defer` throttles the connection until the next month, under `continue` it is logged once a
 *   day; a throttled connection sends nothing and answers RateLimited, and the quota's own throttle is lifted once
 *   the quota no longer holds requests back. Health reads (GET of user, account, bank accounts, number formats) of
 *   the check client and of the hourly refresh pass the quota and the throttle, so the check works while it waits;
 * - after each answer: one request counted; a failure to count is logged, never thrown, so a write Fakturoid
 *   accepted is never reported as failed;
 * - a 429 whose reset is more than 15 minutes away throttles the connection; a 401 after the renewal moves it to
 *   `needs_reauth`, a 402 to `degraded` (only from active or degraded, never out of paused or disabled).
 */
final class ConnectionGuard implements RequestGuard
{
    /** GET reads of the connection check (paths below the base URL). */
    public const HEALTH_PATHS = '~^/(?:user\.json|accounts/[a-z0-9-]+/(?:account|bank_accounts|number_formats/invoices)\.json)$~';

    /** Statuses for which nothing is sent, not even by the check. */
    public const SILENT = ['paused', 'disabled'];

    /** Statuses whose connection may send business requests. */
    public const USABLE = ['active', 'degraded'];

    public const REASON_ACCESS_REFUSED = 'access_refused';
    public const REASON_ACCOUNT_BLOCKED = 'account_blocked';

    private readonly LoggerInterface $logger;

    /** @var (\Closure(Connection): void)|null */
    private ?\Closure $hourly = null;

    private bool $refreshing = false;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly QuotaBudget $quota,
        private readonly Connection $connection,
        ?LoggerInterface $logger = null,
        /** The client of the connection check (`check()`, `fakturoid:accounts`): it may read health in any status but paused or disabled. */
        private readonly bool $checking = false,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** @param callable(Connection): void $refresh the hourly account refresh (it may use the guarded client) */
    public function onHourly(callable $refresh): self
    {
        $this->hourly = \Closure::fromCallable($refresh);

        return $this;
    }

    public function before(string $method, string $path): void
    {
        $health = self::health($method, $path);

        if ($health && $this->refreshing) {
            // The hourly refresh inside before() of a request that already passed every rule.
            return;
        }

        $current = $this->connections->get($this->connection->id());

        if (in_array($current->status(), self::SILENT, true)) {
            throw new ConnectionInactive($current->status());
        }

        if ($health && $this->checking) {
            return;
        }

        if (!in_array($current->status(), self::USABLE, true)) {
            throw new ConnectionInactive($current->status());
        }

        if ($this->hourly !== null && $this->quota->claimSync($current)) {
            $this->refreshing = true;

            try {
                ($this->hourly)($current);
            } catch (\Throwable $e) {
                // The count stays the package's own until the next hour; what the refresh found out still applies.
                $this->logger->warning('afinafakturoid.account_refresh_failed', ['connection_id' => $current->id(), 'error' => (new \ReflectionClass($e))->getShortName()]);
            } finally {
                $this->refreshing = false;
            }

            // The refresh may have moved the status (401) or throttled the connection (429).
            $current = $this->connections->get($current->id());

            if (!in_array($current->status(), self::USABLE, true)) {
                throw new ConnectionInactive($current->status());
            }
        }

        $now = $this->quota->clock()->now();
        if ($this->quota->exhausted($current)) {
            if ($this->quota->onExhausted($current) === 'defer') {
                $until = $this->quota->resumeAt($current);
                $this->connections->throttle($current->id(), $until);

                throw new RateLimited(max(1, $until->getTimestamp() - $now->getTimestamp()),
                    'The monthly Fakturoid request quota of the connection is used up; requests wait until ' . $until->format('Y-m-d H:i') . ' UTC.', null, RateLimited::QUOTA_EXHAUSTED);
            }

            if ($this->quota->claimWarning($current)) {
                $usage = $this->quota->usage($current);
                $this->logger->warning('afinafakturoid.quota_exhausted', ['connection_id' => $current->id(), 'month' => $usage['month'], 'used' => $usage['used'], 'limit' => $usage['limit']]);
            }
        }

        if ($current->isThrottled($now) && $current->throttledUntil()->getTimestamp() === $this->quota->resumeAt($current)->getTimestamp()) {
            // The quota's own throttle, and the quota no longer holds requests back (a higher limit, or continue).
            $current = $this->connections->throttle($current->id(), null);
        }

        if ($current->isThrottled($now)) {
            $until = $current->throttledUntil();

            throw new RateLimited(max(1, $until->getTimestamp() - $now->getTimestamp()), 'The Fakturoid connection waits until ' . $until->format('Y-m-d H:i:s') . ' UTC; nothing is sent before.', null);
        }
    }

    public function answered(string $path, int $status): void
    {
        if (str_starts_with($path, '/__fake')) {
            return;
        }

        try {
            $this->quota->record($this->connection);
        } catch (\Throwable $e) {
            // Counting is best effort: the answer (maybe an accepted write) must reach the caller, or a retry duplicates it.
            $this->logger->error('afinafakturoid.quota_record_failed', ['connection_id' => $this->connection->id(), 'path' => $path, 'status' => $status, 'error' => (new \ReflectionClass($e))->getShortName()]);
        }
    }

    public function failed(string $path, FakturoidException $error): void
    {
        match (true) {
            $error instanceof RateLimited && $error->retryAfterSeconds > RateLimited::THROTTLE_AFTER_SECONDS => $this->connections->throttle(
                $this->connection->id(),
                $this->quota->clock()->now()->modify('+' . $error->retryAfterSeconds . ' seconds'),
            ),
            $error instanceof AuthFailed => $this->transition('needs_reauth', self::REASON_ACCESS_REFUSED),
            $error instanceof AccountBlocked => $this->transition('degraded', self::REASON_ACCOUNT_BLOCKED),
            default => null,
        };
    }

    public static function health(string $method, string $path): bool
    {
        return strtoupper($method) === 'GET' && preg_match(self::HEALTH_PATHS, $path) === 1;
    }

    private function transition(string $to, string $reason): void
    {
        try {
            $this->connections->transitionStatus($this->connection->id(), $to, $reason, ['active', 'degraded']);
        } catch (StatusTransitionException) {
            // Paused, disabled, pending or failed: that status stands.
        }
    }
}
