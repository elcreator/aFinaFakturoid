<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** HTTP 401 after one token renewal: the credentials are refused. The connection needs new credentials. */
final class AuthFailed extends FakturoidException
{
    public const CODE = 'AUTH_FAILED';

    public function __construct(string $message, ?int $httpStatus = 401, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
