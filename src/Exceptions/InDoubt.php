<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * A write whose answer was lost after it was sent (timeout or reset). Fakturoid may have applied it: the client
 * never sends it again; the operation is recovered by a lookup (spec §18.2).
 */
final class InDoubt extends FakturoidException
{
    public const CODE = 'IN_DOUBT';

    public function __construct(string $message, ?int $httpStatus = null, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
