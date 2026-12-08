<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * The connection is not active or degraded (pending, needs new credentials, paused, disabled, failed): the package
 * asks Fakturoid for no access grant on its behalf, so a refused secret is not tried again and again. Only the
 * connection check does that. Waits until the connection is fixed.
 */
final class ConnectionInactive extends FakturoidException
{
    public const CODE = 'CONNECTION_INACTIVE';

    public function __construct(public readonly string $status)
    {
        parent::__construct(self::CODE, "The Fakturoid connection is {$status}; nothing is sent for it until it is fixed and tested.");
    }

    public function retryable(): bool
    {
        return false;
    }
}
