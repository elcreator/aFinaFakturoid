<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** HTTP 400 or 415: the request itself is wrong (a configuration or package bug). Permanent. */
final class ClientError extends FakturoidException
{
    public function __construct(int $status, string $message, array $secrets = [])
    {
        parent::__construct('HTTP_' . $status, $message, $status, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
