<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mappings;

use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The package's mapping domains in the kernel's MappingRepository (spec §8.2) and the local check of their keys and
 * values: shape, allowed values and the VAT rates of the account's country. Checks against the account itself
 * (number formats, bank accounts, inventory items) are FakturoidMappingValidator's.
 *
 * A value is a JSON object with exactly the keys of its domain; a valid value may be normalized (`"12"` → 12,
 * `"21.0"` → `"21"`).
 */
final class MappingDomains
{
    public const VAT_RATE = 'fakturoid.vat_rate';
    public const ITEM = 'fakturoid.item';
    public const PAYMENT_METHOD = 'fakturoid.payment_method';
    public const NUMBER_FORMAT = 'fakturoid.number_format';
    public const BANK_ACCOUNT = 'fakturoid.bank_account';
    public const LANGUAGE = 'fakturoid.language';
    public const TAX_SCENARIO = 'fakturoid.tax_scenario';

    public const ALL = [self::VAT_RATE, self::ITEM, self::PAYMENT_METHOD, self::NUMBER_FORMAT, self::BANK_ACCOUNT, self::LANGUAGE, self::TAX_SCENARIO];

    /** Source keys by domain. */
    public const KEYS = [
        self::VAT_RATE => '~^(?:country:[A-Z]{2}:)?(?:rate:\d{1,3}(?:\.\d{1,4})?|code:[A-Za-z0-9_.\-]{1,64}|shipping|\*)$~',
        self::ITEM => '~^sku:\S(?:.{0,185}\S)?$~u',
        self::PAYMENT_METHOD => '~^(?:kind:[a-z_]{2,32}|\*|[A-Za-z0-9_.:\-]{1,64})$~',
        self::NUMBER_FORMAT => '~^(?:invoice|proforma|correction|currency:[A-Z]{3})$~',
        self::BANK_ACCOUNT => '~^(?:currency:[A-Z]{3}|\*)$~',
        self::LANGUAGE => '~^(?:[a-z]{2}(?:[_\-][A-Za-z]{2})?|\*)$~',
        self::TAX_SCENARIO => '~^(?:country:[A-Z]{2}|\*)$~',
    ];

    /** Fakturoid's `payment_method` values (A.13). */
    public const PAYMENT_METHODS = ['bank', 'cash', 'cod', 'card', 'paypal', 'custom'];

    /** Document languages; the API page lists none, these are the app's (docs/fakturoid-api-notes.md). */
    public const LANGUAGES = ['cz', 'sk', 'en', 'de', 'fr', 'it', 'es', 'ru', 'pl', 'hu', 'ro'];

    public const OSS = ['disabled', 'service', 'goods'];

    /**
     * @param array<string, list<string>> $allowedRates `tax.allowed_rates` by country
     * @param string|null $country the account's country (snapshot), whose rates a VAT rate must be one of
     */
    public function __construct(private readonly array $allowedRates = [], private readonly ?string $country = null)
    {
    }

    /** The rules of a connection: `tax.allowed_rates` and the country of its account snapshot. */
    public static function forConnection(Connection $connection, Settings $settings): self
    {
        $country = AccountSnapshots::stored($connection)['country'] ?? null;

        return new self((array) $settings->get($connection, 'tax.allowed_rates', []), is_string($country) && $country !== '' ? strtoupper($country) : null);
    }

    public static function known(string $domain): bool
    {
        return isset(self::KEYS[$domain]);
    }

    public function check(string $domain, string $key, mixed $value): MappingCheck
    {
        if (!self::known($domain)) {
            return self::invalid('mapping_domain_unknown', ['domain' => $domain]);
        }

        if (preg_match(self::KEYS[$domain], $key) !== 1 || ($domain === self::PAYMENT_METHOD && str_starts_with($key, 'kind:') && !in_array(substr($key, 5), PaymentMethod::KINDS, true))) {
            return self::invalid('mapping_key_invalid', ['domain' => $domain, 'key' => $key]);
        }

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return self::invalid('mapping_value_object', ['domain' => $domain]);
        }

        return match ($domain) {
            self::VAT_RATE => $this->vatRate($value, self::destination($key)),
            self::ITEM => self::id($value, 'inventory_item_id'),
            self::PAYMENT_METHOD => self::paymentMethod($value),
            self::NUMBER_FORMAT => self::id($value, 'number_format_id'),
            self::BANK_ACCOUNT => self::id($value, 'bank_account_id'),
            self::LANGUAGE => self::language($value),
            self::TAX_SCENARIO => self::taxScenario($value),
        };
    }

    /** The value a check accepted: the normalized one, or the value as given. */
    public static function accepted(MappingCheck $check, mixed $value): mixed
    {
        return $check->normalized ? $check->value : $value;
    }

    /**
     * The rates a VAT rate mapping may name: those of the given country (an OSS destination), else of the account's
     * country, else of every configured country. A destination without a configured list allows none.
     *
     * @return list<string>
     */
    public function allowedRates(?string $destination = null): array
    {
        if ($destination !== null) {
            $lists = isset($this->allowedRates[$destination]) ? [$this->allowedRates[$destination]] : [];
        } else {
            $lists = $this->country !== null && isset($this->allowedRates[$this->country])
                ? [$this->allowedRates[$this->country]]
                : array_values($this->allowedRates);
        }
        $rates = [];

        foreach ($lists as $list) {
            foreach ((array) $list as $rate) {
                $rates[] = self::rate($rate) ?? (string) $rate;
            }
        }

        return array_values(array_unique($rates));
    }

    /** The OSS destination country of a `country:<ISO>:…` VAT rate key, else null. */
    public static function destination(string $key): ?string
    {
        return preg_match('~^country:([A-Z]{2}):~', $key, $m) === 1 ? $m[1] : null;
    }

    private function vatRate(array $value, ?string $destination = null): MappingCheck
    {
        if (($extra = self::extra($value, ['vat_rate'])) !== null) {
            return $extra;
        }

        $rate = self::rate($value['vat_rate'] ?? null);

        if ($rate === null) {
            return self::invalid('mapping_vat_rate_number', []);
        }

        $allowed = $this->allowedRates($destination);

        if (($allowed !== [] || $destination !== null) && !in_array($rate, $allowed, true)) {
            return self::invalid('mapping_vat_rate_not_allowed', ['rate' => $rate, 'rates' => $allowed === [] ? '-' : implode(', ', $allowed), 'country' => $destination ?? $this->country ?? '-']);
        }

        return $value['vat_rate'] === $rate ? MappingCheck::valid() : MappingCheck::normalized(['vat_rate' => $rate]);
    }

    private static function id(array $value, string $field): MappingCheck
    {
        if (($extra = self::extra($value, [$field])) !== null) {
            return $extra;
        }

        $id = $value[$field] ?? null;

        if (!(is_int($id) || (is_string($id) && preg_match('~^\d{1,18}$~', $id) === 1)) || (int) $id < 1) {
            return self::invalid('mapping_id_positive', ['field' => $field]);
        }

        return is_int($id) ? MappingCheck::valid() : MappingCheck::normalized([$field => (int) $id]);
    }

    private static function paymentMethod(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['payment_method', 'custom_payment_method'])) !== null) {
            return $extra;
        }

        $method = $value['payment_method'] ?? null;

        if (!in_array($method, self::PAYMENT_METHODS, true)) {
            return self::invalid('mapping_payment_method', ['methods' => implode(', ', self::PAYMENT_METHODS)]);
        }

        $custom = $value['custom_payment_method'] ?? null;

        if ($method === 'custom' && (!is_string($custom) || trim($custom) === '' || mb_strlen($custom) > 50)) {
            return self::invalid('mapping_custom_payment_method', []);
        }

        if ($method !== 'custom' && $custom !== null) {
            return self::invalid('mapping_custom_payment_method_only', []);
        }

        return MappingCheck::valid();
    }

    private static function language(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['language'])) !== null) {
            return $extra;
        }

        return in_array($value['language'] ?? null, self::LANGUAGES, true)
            ? MappingCheck::valid()
            : self::invalid('mapping_language', ['languages' => implode(', ', self::LANGUAGES)]);
    }

    private static function taxScenario(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['oss', 'transferred_tax_liability', 'supply_code'])) !== null) {
            return $extra;
        }

        if (!in_array($value['oss'] ?? null, self::OSS, true) || !is_bool($value['transferred_tax_liability'] ?? null)) {
            return self::invalid('mapping_tax_scenario', ['oss' => implode(', ', self::OSS)]);
        }

        if ($value['oss'] !== 'disabled' && $value['transferred_tax_liability']) {
            return self::invalid('mapping_tax_scenario_both', []);
        }

        $code = $value['supply_code'] ?? null;

        if ($code !== null && !(is_string($code) && preg_match('~^[A-Za-z0-9]{1,10}$~', $code) === 1)) {
            return self::invalid('mapping_supply_code', []);
        }

        return MappingCheck::valid();
    }

    /** A rate as a decimal string without trailing zeros (`"21"`, `"8.5"`), or null when it is no rate. */
    public static function rate(mixed $rate): ?string
    {
        if (is_int($rate) || is_float($rate)) {
            $rate = (string) $rate;
        }

        if (!is_string($rate) || preg_match('~^\d{1,3}(?:\.\d{1,4})?$~', trim($rate)) !== 1 || (float) $rate > 100) {
            return null;
        }

        $rate = trim($rate);

        [$whole, $fraction] = explode('.', $rate . '.');
        $fraction = rtrim($fraction, '0');

        return (string) (int) $whole . ($fraction === '' ? '' : '.' . $fraction);
    }

    /** @param list<string> $allowed */
    private static function extra(array $value, array $allowed): ?MappingCheck
    {
        $extra = array_diff(array_map('strval', array_keys($value)), $allowed);

        return $extra === [] ? null : self::invalid('mapping_value_keys', ['keys' => implode(', ', $extra), 'allowed' => implode(', ', $allowed)]);
    }

    /** @param array<string, scalar> $replace */
    public static function invalid(string $name, array $replace): MappingCheck
    {
        return MappingCheck::invalid(Lang::get($name, $replace), Lang::key($name), $replace);
    }
}
