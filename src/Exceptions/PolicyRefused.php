<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * HTTP 403: the plan or the document's state forbids the request. `policy` is Fakturoid's `error` value as sent
 * (or `forbidden`); the error code is the package's name for it (spec §20.2), `POLICY_REFUSED` when unknown.
 */
final class PolicyRefused extends FakturoidException
{
    public function __construct(string $errorCode, public readonly string $policy, string $message, array $secrets = [])
    {
        parent::__construct($errorCode, $message, 403, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }

    public function remedy(): ?string
    {
        return parent::remedy() ?? Lang::key('remedy_policy_refused');
    }
}
