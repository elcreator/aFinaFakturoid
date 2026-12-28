<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Decimal;

/**
 * An invoice as Fakturoid issued it, reduced to what the package keeps (the operation result, the reference's
 * metadata) and writes to K44: ids, the number, the variable symbol, totals and the legal dates. No buyer data, no lines.
 */
final readonly class IssuedInvoice
{
    /** Whose document it is for an e-mail through aFina's ledger: asked for by this package, also when found again after a lost answer. */
    public const OWN = 'own';
    /** Found in Fakturoid without a request of this package on record. */
    public const FOUND = 'found';
    /** Only looked up for an order that changed, is gone or is another service's: aFina is told nothing about an e-mail. */
    public const UNMAILED = 'unmailed';

    public function __construct(
        public int $id,
        public string $number,
        public string $status,
        public string $currency,
        public ?int $totalMinor,
        public ?int $subtotalMinor,
        public ?string $issuedOn,
        public ?string $taxableOn,
        public ?string $dueOn,
        public ?string $numberFormatId,
        public bool $adopted = false,
        public ?string $createdAt = null,
        public ?string $exchangeRate = null,
        public ?string $variableSymbol = null,
        /** Created with its email setting on (EmailPolicy::due()); kept with the operation, so it is never decided later. */
        public bool $emailDue = false,
        /** The buyer's page without a login (`public_html_url`): a secret, so never in toArray() and what is stored from it. */
        #[\SensitiveParameter] public ?string $publicUrl = null,
        /** OWN, FOUND or UNMAILED; null as mailOrigin() tells (also what was stored before aFina's ledger). */
        public ?string $mail = null,
    ) {
    }

    public function withPublicUrl(#[\SensitiveParameter] ?string $url): self
    {
        return $url === null ? $this : new self(...['publicUrl' => $url] + get_object_vars($this));
    }

    public function mailOrigin(): string
    {
        return $this->mail ?? ($this->adopted ? self::FOUND : self::OWN);
    }

    public function withMail(string $origin): self
    {
        return new self(...['mail' => $origin] + get_object_vars($this));
    }

    /** @param array<string, mixed> $changes keys of toArray(); everything else stays, the buyer's page too */
    public function with(array $changes): self
    {
        return self::fromArray($changes + $this->toArray())->withPublicUrl($this->publicUrl);
    }

    /** @param array<string, mixed> $invoice an invoice of the API */
    public static function fromApi(array $invoice, string $currency, bool $adopted = false, bool $emailDue = false): self
    {
        $currency = is_string($invoice['currency'] ?? null) && $invoice['currency'] !== '' ? strtoupper($invoice['currency']) : $currency;
        $date = static fn (string $key): ?string => Dates::orNull($invoice[$key] ?? null);

        return new self(
            (int) ($invoice['id'] ?? 0),
            is_scalar($invoice['number'] ?? null) ? (string) $invoice['number'] : '',
            is_string($invoice['status'] ?? null) ? $invoice['status'] : 'open',
            $currency,
            Decimal::minor($invoice['total'] ?? null, $currency),
            Decimal::minor($invoice['subtotal'] ?? null, $currency),
            $date('issued_on'),
            $date('taxable_fulfillment_due'),
            $date('due_on'),
            is_scalar($invoice['number_format_id'] ?? null) && (string) $invoice['number_format_id'] !== '' ? (string) $invoice['number_format_id'] : null,
            $adopted,
            is_string($invoice['created_at'] ?? null) ? $invoice['created_at'] : null,
            self::rate($invoice['exchange_rate'] ?? null),
            is_scalar($invoice['variable_symbol'] ?? null) && (string) $invoice['variable_symbol'] !== '' ? substr((string) $invoice['variable_symbol'], 0, 32) : null,
            $emailDue,
            is_string($invoice['public_html_url'] ?? null) && $invoice['public_html_url'] !== '' ? $invoice['public_html_url'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'currency' => $this->currency,
            'total_minor' => $this->totalMinor,
            'subtotal_minor' => $this->subtotalMinor,
            'issued_on' => $this->issuedOn,
            'taxable_fulfillment_due' => $this->taxableOn,
            'due_on' => $this->dueOn,
            'number_format_id' => $this->numberFormatId,
            'adopted' => $this->adopted,
            'created_at' => $this->createdAt,
            'exchange_rate' => $this->exchangeRate,
            'variable_symbol' => $this->variableSymbol,
        ] + ($this->emailDue ? ['email_due' => true] : []) + ($this->mail === null ? [] : ['mail' => $this->mail]);
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $k): ?int => is_int($data[$k] ?? null) ? $data[$k] : null;
        $string = static fn (string $k): ?string => is_string($data[$k] ?? null) ? $data[$k] : null;

        return new self((int) ($data['id'] ?? 0), (string) ($data['number'] ?? ''), (string) ($data['status'] ?? 'open'), (string) ($data['currency'] ?? ''),
            $int('total_minor'), $int('subtotal_minor'), $string('issued_on'), $string('taxable_fulfillment_due'), $string('due_on'),
            $string('number_format_id'), (bool) ($data['adopted'] ?? false), $string('created_at'), $string('exchange_rate'), $string('variable_symbol'), ($data['email_due'] ?? false) === true,
            mail: $string('mail'));
    }

    /** The same document with unsigned totals: a correction's amounts as K44 keeps them (a credit note is told by its kind). */
    public function unsigned(): self
    {
        return new self($this->id, $this->number, $this->status, $this->currency, $this->totalMinor === null ? null : abs($this->totalMinor),
            $this->subtotalMinor === null ? null : abs($this->subtotalMinor), $this->issuedOn, $this->taxableOn, $this->dueOn, $this->numberFormatId, $this->adopted,
            $this->createdAt, $this->exchangeRate, $this->variableSymbol, $this->emailDue, $this->publicUrl, $this->mail);
    }

    /** The invoice's exchange rate as a plain decimal string, null when absent or unreadable. */
    private static function rate(mixed $rate): ?string
    {
        $text = is_float($rate) ? rtrim(rtrim(number_format($rate, 10, '.', ''), '0'), '.') : (is_scalar($rate) ? trim((string) $rate) : '');

        return preg_match('~^\d{1,12}(\.\d{1,10})?$~', $text) === 1 ? $text : null;
    }
}
