<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * HTTP 422: Fakturoid refused the data. `fields` holds field => messages as Fakturoid sent them (bounded and
 * redacted; Fakturoid's messages describe the rule, not the value). The code is `VALIDATION_<FIRST FIELD>`.
 */
final class ValidationFailed extends FakturoidException
{
    /** @param array<string, list<string>> $fields */
    public function __construct(public readonly array $fields, string $message, array $secrets = [])
    {
        $first = array_key_first($fields);
        $suffix = $first === null ? '' : strtoupper(trim((string) preg_replace('~[^A-Za-z0-9]+~', '_', (string) $first), '_'));

        parent::__construct($suffix === '' ? 'VALIDATION' : substr('VALIDATION_' . $suffix, 0, 64), $message, 422, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }

    public function messageKey(): string
    {
        return Lang::key('error_validation');
    }

    public function remedy(): ?string
    {
        return Lang::key('remedy_validation');
    }
}
