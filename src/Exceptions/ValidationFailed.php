<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

use Elcreator\aFinaFakturoid\Http\Redactor;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * HTTP 422: Fakturoid refused the data. `fields` holds field => messages as Fakturoid sent them, bounded and
 * redacted like the message (credentials and email addresses masked). The code is `VALIDATION_<FIRST FIELD>`, cut
 * below 32 characters: the kernel's SecretMask takes a longer run of word characters for a token.
 */
final class ValidationFailed extends FakturoidException
{
    /** @var array<string, list<string>> */
    public readonly array $fields;

    /** @param array<string, list<string>> $fields */
    public function __construct(array $fields, string $message, array $secrets = [])
    {
        $first = array_key_first($fields);
        $suffix = $first === null ? '' : strtoupper(trim((string) preg_replace('~[^A-Za-z0-9]+~', '_', (string) $first), '_'));
        $this->fields = array_map(static fn (array $messages) => array_map(static fn (string $m) => Redactor::text($m, $secrets, 200), $messages), $fields);

        parent::__construct($suffix === '' ? 'VALIDATION' : rtrim(substr('VALIDATION_' . $suffix, 0, 31), '_'), $message, 422, $secrets);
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
