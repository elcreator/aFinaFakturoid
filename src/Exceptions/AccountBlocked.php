<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** HTTP 402: the Fakturoid account is blocked (usually an unpaid Fakturoid invoice). Waits until it is unblocked. */
final class AccountBlocked extends FakturoidException
{
    public const CODE = 'ACCOUNT_BLOCKED';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, 402, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
