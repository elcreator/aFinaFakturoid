<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** HTTP 404. The caller drops a stale reference and retries once; otherwise permanent. */
final class NotFound extends FakturoidException
{
    public const CODE = 'NOT_FOUND';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, 404, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
