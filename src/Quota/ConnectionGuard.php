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
 * - before: a connection that is not active or degraded sends nothing (ConnectionInactive); once an hour the
 *   account is refreshed (Fakturoid's request count); a used-up monthly quota under
 *   `quota.on_exhausted=defer` throttles the connection until the next month, under `continue` it is logged once a
 *   day; a throttled connection sends nothing and answers RateLimited, and the quota's own throttle is lifted once
 *   the quota no longer holds requests back. Health reads (user, account, bank accounts,
 *   number formats) always pass, so the connection check works while it waits;
 * - after each answer: one request counted;
 * - a 429 whose reset is more than 15 minutes away throttles the connection; a 401 after the renewal moves it to
 *   `needs_reauth`, a 402 to `degraded` (only from active or degraded, never out of paused or disabled).
 */
final class ConnectionGuard implements RequestGuard
{
    /** Reads of the connection check and health; they are never refused by the throttle or the quota. */
    public const HEALTH_PATHS = ['/user.json', '/account.json', '/bank_accounts.json', '/number_formats/invoices.json'];

    /** Statuses whose connection may send business requests. */
    public const USABLE = ['active', 'degraded'];

    public const REASON_ACCESS_REFUSED = 'access_refused';
    public const REASON_ACCOUNT_BLOCKED = 'account_blocked';

    private readonly LoggerInterface $logger;

    /** @var (\Closure(Connection): void)|null */
    private ?\Closure $hourly = null;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly QuotaBudget $quota,
        private readonly Connection $connection,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** @param callable(Connection): void $refresh the hourly account refresh (it may use the guarded client) */
    public function onHourly(callable $refresh): self
    {
        $this->hourly = \Closure::fromCallable($refresh);

        return $this;
    }

    public function before(string $path): void
    {
        if (self::health($path)) {
            return;
        }

        $current = $this->connections->get($this->connection->id());

        if (!in_array($current->status(), self::USABLE, true)) {
            throw new ConnectionInactive($current->status());
        }

        if ($this->hourly !== null && $this->quota->claimSync($current)) {
            try {
                ($this->hourly)($current);
                $current = $this->connections->get($current->id());
            } catch (\Throwable $e) {
                // The count stays the package's own until the next hour; the request itself goes on.
                $this->logger->warning('afinafakturoid.account_refresh_failed', ['connection_id' => $current->id(), 'error' => (new \ReflectionClass($e))->getShortName()]);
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
        if (!str_starts_with($path, '/__fake')) {
            $this->quota->record($this->connection);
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

    public static function health(string $path): bool
    {
        foreach (self::HEALTH_PATHS as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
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
