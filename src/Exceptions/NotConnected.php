<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * The connection holds no authorization from Fakturoid (never connected, or connected with another OAuth app than
 * the stored one): the manager has to connect it. Waits until then.
 */
final class NotConnected extends FakturoidException
{
    public const CODE = 'NOT_CONNECTED';

    public function __construct(string $message = 'The Fakturoid account is not connected: click Connect on the connection\'s card in aFina → Connections.')
    {
        parent::__construct(self::CODE, $message);
    }

    public function retryable(): bool
    {
        return false;
    }
}
