<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;

/**
 * A package error → the kernel's DeliveryOutcome (spec §20.1, aFina docs/integration.md §4):
 *
 * - RateLimited: a deferred wait until the window resets (no attempt spent);
 * - AuthFailed, AccountBlocked, ConnectionInactive, NotConnected: an inactive wait (no attempt spent; the consumer pauses until
 *   the connection is fixed);
 * - Transient: a plain retry. Only when it looks like an outage and the probe (a cheap `GET /user.json`) fails too
 *   is the service treated as unavailable: an inactive wait, exactly what the kernel makes of a
 *   ServiceUnavailableException. One bad answer never pauses the consumer;
 * - InDoubt: a retry; the next attempt goes through the OperationRunner, which looks the document up first;
 * - WaitingFor: a park until one of its subjects has news (or the kernel's recheck, or `wakeParked`), with its remedy;
 * - NotOurOrder: aFina's own outcome, skipped for another service's order and a park for an undecided one;
 * - everything else (validation, policy, not found, client and configuration errors): permanent with a remedy.
 */
final class OutcomeMapper
{
    public const SERVICE_UNAVAILABLE = 'SERVICE_UNAVAILABLE';

    /** @param (callable(): bool)|null $probe true when Fakturoid answers, e.g. FakturoidClient::ping() */
    public function map(\Throwable $error, ?callable $probe = null): DeliveryOutcome
    {
        if (!$error instanceof FakturoidException) {
            return DeliveryOutcome::retry(SecretMask::redact($error->getMessage()));
        }

        if ($error instanceof NotOurOrder && ($outcome = $error->decision->outcome()) !== null) {
            return $outcome;
        }

        $reason = $error->deliveryReason();

        return match (true) {
            $error instanceof RateLimited => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, max(1, $error->retryAfterSeconds)),
            $error instanceof AuthFailed, $error instanceof AccountBlocked, $error instanceof ConnectionInactive, $error instanceof NotConnected => DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, $reason),
            $error instanceof Transient => $error->suggestsOutage() && $probe !== null && !self::answers($probe)
                ? DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, self::SERVICE_UNAVAILABLE . ': Fakturoid does not answer even a cheap read. ' . $reason)
                : DeliveryOutcome::retry($reason),
            $error instanceof InDoubt => DeliveryOutcome::retry($reason),
            $error instanceof WaitingFor => DeliveryOutcome::park($error->errorCode, $reason, $error->wakeOn, null, $error->remedy(), $error->wakeAt),
            default => DeliveryOutcome::permanent($reason, $error->remedy() ?? '', strtolower($error->errorCode)),
        };
    }

    private static function answers(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (\Throwable) {
            return false;
        }
    }
}
