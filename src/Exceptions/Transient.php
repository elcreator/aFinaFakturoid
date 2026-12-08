<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * A failure that a later attempt can fix: 503 maintenance, another 5xx, a network failure, a read timeout or an
 * answer the client does not know. `sent` is false only when the request provably never left.
 */
final class Transient extends FakturoidException
{
    public const CODE = 'TRANSIENT';

    public const MAINTENANCE = 'maintenance';
    public const SERVER = 'server';
    public const NETWORK = 'network';
    public const TIMEOUT = 'timeout';
    public const INVALID_RESPONSE = 'invalid_response';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $kind,
        string $message,
        ?int $httpStatus = null,
        public readonly bool $sent = true,
        array $secrets = [],
    ) {
        parent::__construct(self::CODE, $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return true;
    }

    /** Whether this may mean Fakturoid is down (worth a probe), rather than one bad answer. */
    public function suggestsOutage(): bool
    {
        return in_array($this->kind, [self::MAINTENANCE, self::SERVER, self::NETWORK, self::TIMEOUT], true);
    }
}
