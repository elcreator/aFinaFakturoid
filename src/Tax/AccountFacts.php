<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Tax;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * What the invoice builder needs to know about the merchant's Fakturoid account: its country and currency from the
 * account snapshot and whether it charges VAT (the `vat_payer` setting, else `vat_mode`, A.27). `identified_person`
 * (an identified person, registered for VAT on cross-border supplies only) and `non_vat_payer` charge no VAT on
 * their invoices; only the identified person may invoice another country with reverse charge.
 */
final readonly class AccountFacts
{
    public const VAT_PAYER = 'vat_payer';
    public const NON_VAT_PAYER = 'non_vat_payer';
    public const IDENTIFIED_PERSON = 'identified_person';

    /**
     * @param array<string, list<string>> $allowedRates `tax.allowed_rates` by country
     */
    public function __construct(
        public string $country,
        public string $currency,
        public bool $vatPayer,
        public ?string $vatMode = null,
        public array $allowedRates = [],
    ) {
    }

    /** @throws OrderRefused VAT_STATUS_UNKNOWN before the first account snapshot or without its country or currency */
    public static function of(Connection $connection, Settings $settings): self
    {
        $stored = AccountSnapshots::stored($connection) ?? [];
        $vatPayer = AccountSnapshots::vatPayer($connection);
        $country = is_string($stored['country'] ?? null) ? strtoupper(trim($stored['country'])) : '';
        $currency = is_string($stored['currency'] ?? null) ? strtoupper(trim($stored['currency'])) : '';

        if ($vatPayer === null || preg_match('~^[A-Z]{2}$~', $country) !== 1 || preg_match('~^[A-Z]{3}$~', $currency) !== 1) {
            throw new OrderRefused(OrderRefused::VAT_STATUS_UNKNOWN, 'The VAT status, country or currency of the Fakturoid account is not known yet: the account snapshot is missing or incomplete.');
        }

        return new self($country, $currency, $vatPayer, AccountSnapshots::vatMode($connection), (array) $settings->get($connection, 'tax.allowed_rates', []));
    }

    /**
     * The VAT rates allowed in a country (`tax.allowed_rates`), normalized; empty when none is configured.
     *
     * @return list<string>
     */
    public function ratesOf(string $country): array
    {
        $list = $this->allowedRates[$country] ?? null;

        return is_array($list) ? array_values(array_unique(array_map(static fn ($r) => MappingDomains::rate($r) ?? (string) $r, $list))) : [];
    }
}
