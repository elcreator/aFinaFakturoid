<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * Fakturoid's per-window limit: a 429, or the client's own gate when the window is nearly spent and resets later
 * than it may wait. Nothing was applied; the request may be sent again after `retryAfterSeconds`.
 */
final class RateLimited extends FakturoidException
{
    public const CODE = 'RATE_LIMITED';

    /** Beyond this the connection is throttled instead of each delivery waiting (spec §19.1, FK02). */
    public const THROTTLE_AFTER_SECONDS = 900;

    public function __construct(public readonly int $retryAfterSeconds, string $message, ?int $httpStatus = 429)
    {
        parent::__construct(self::CODE, $message, $httpStatus);
    }

    public function retryable(): bool
    {
        return true;
    }
}
