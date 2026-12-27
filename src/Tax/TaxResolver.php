<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Tax;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Subjects\Buyer;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * VAT of an invoice as the shop stored it and the merchant mapped it (spec §9). The package computes no tax and
 * decides no treatment; where neither gives an answer it refuses with a code. It never falls back to 0 %, which is
 * Fakturoid's default `vat_rate` (A.15): a 0 the shop or a mapping names is an explicit value.
 *
 * A line's rate, first found wins:
 * 1. the mapping `code:<tax code>`;
 * 2. the mapping `rate:<shop rate>` (translates a shop rate);
 * 3. the shop's rate as stored;
 * 4. the mapping `*`.
 *
 * Shipping: `rate:<shipping rate>`, the shipping rate, the mapping `shipping`, then `*`. Under OSS every key
 * carries the destination's prefix (`country:DE:rate:19`, `country:DE:*`) and the domestic keys are not used. A rate
 * must be one of `tax.allowed_rates` of the account's country, or of the destination under OSS.
 */
final class TaxResolver
{
    public function __construct(private readonly FakturoidMappings $mappings, private readonly Settings $settings)
    {
    }

    /**
     * The mapped treatment for the buyer's billing country (`country:<ISO>`, then `*`); without a mapping no OSS and
     * no reverse charge.
     *
     * @throws OrderRefused TAX_SCENARIO_UNSUPPORTED, REVERSE_CHARGE_NO_VAT_ID, COUNTRY_UNKNOWN, MAPPING_INVALID
     */
    public function scenario(Connection $connection, AccountFacts $facts, OrderSnapshot $order): TaxScenario
    {
        $country = Buyer::country($order, (array) $this->settings->get($connection, 'subjects.country_map', []));
        $key = $country === null ? '*' : "country:{$country}";
        $value = $country === null ? null : $this->mappings->value($connection, MappingDomains::TAX_SCENARIO, [$key], $order->source, false);

        if ($value === null) {
            $value = $this->mappings->value($connection, MappingDomains::TAX_SCENARIO, [], $order->source);
            $key = '*';
        }

        if ($value === null) {
            return new TaxScenario(country: $country);
        }

        $scenario = new TaxScenario((string) $value['oss'], (bool) $value['transferred_tax_liability'], $value['supply_code'] ?? null, $country, $key);
        $where = MappingDomains::TAX_SCENARIO . ':' . $key;

        $identified = $facts->vatMode === AccountFacts::IDENTIFIED_PERSON;

        if (!$facts->vatPayer && ($scenario->oss() || ($scenario->reverseCharge && !$identified))) {
            throw new OrderRefused(OrderRefused::TAX_SCENARIO_UNSUPPORTED, "The mapping {$where} asks for " . ($scenario->oss() ? 'OSS' : 'reverse charge')
                . ', but the Fakturoid account charges no VAT (' . ($facts->vatMode ?? 'vat_payer setting no') . ').');
        }

        // At home an identified person is no VAT payer.
        if ($identified && $scenario->reverseCharge && ($country === null || $country === $facts->country)) {
            throw new OrderRefused(OrderRefused::TAX_SCENARIO_UNSUPPORTED, "The mapping {$where} asks for reverse charge, which an identified person may use for buyers in other countries only, but the buyer's billing country is "
                . ($country === null ? 'not known' : "the account's own ({$country})") . '.');
        }

        if ($scenario->oss() && ($country === null || $country === $facts->country)) {
            throw new OrderRefused(OrderRefused::TAX_SCENARIO_UNSUPPORTED, "The mapping {$where} asks for OSS, but the buyer's billing country is "
                . ($country === null ? 'not known' : "the account's own ({$country})") . '.');
        }

        if ($scenario->reverseCharge && OrderCustomer::vatIdentifier($order->customer?->vatId) === null) {
            throw new OrderRefused(OrderRefused::REVERSE_CHARGE_NO_VAT_ID, "The mapping {$where} asks for reverse charge, but the buyer has no VAT id on the order.");
        }

        return $scenario;
    }

    /**
     * Whether the order's prices include VAT: each line's flag, else the totals', else `tax.prices_include_tax_default`.
     * One document has one price mode, so lines that disagree are refused.
     *
     * @throws OrderRefused PRICE_MODE_UNKNOWN, PRICE_MODE_MIXED
     */
    public function pricesIncludeTax(Connection $connection, OrderSnapshot $order): bool
    {
        $modes = [];

        foreach ($order->lines as $line) {
            $mode = $this->lineIncludesTax($connection, $order, $line);

            if ($mode === null) {
                throw new OrderRefused(OrderRefused::PRICE_MODE_UNKNOWN, "Line {$line->lineKey} does not say whether its price includes VAT, and tax.prices_include_tax_default is not set.");
            }

            $modes[$mode ? 'gross' : 'net'][] = $line->lineKey;
        }

        if (count($modes) > 1) {
            throw new OrderRefused(OrderRefused::PRICE_MODE_MIXED, 'Some lines have prices with VAT (' . implode(', ', array_slice($modes['gross'], 0, 5))
                . ') and some without (' . implode(', ', array_slice($modes['net'], 0, 5)) . '); one Fakturoid invoice has one price mode.');
        }

        if ($modes === []) {
            return $this->defaultIncludesTax($connection, $order) ?? throw new OrderRefused(OrderRefused::PRICE_MODE_UNKNOWN, 'The order does not say whether its prices include VAT, and tax.prices_include_tax_default is not set.');
        }

        return array_key_first($modes) === 'gross';
    }

    /** The price mode of one line: its own flag, else the totals', else the setting; null when none says. */
    public function lineIncludesTax(Connection $connection, OrderSnapshot $order, OrderLine $line): ?bool
    {
        return $line->pricesIncludeTax ?? $this->defaultIncludesTax($connection, $order);
    }

    /** @throws OrderRefused MAPPING_INVALID (none found), INVALID_VAT_RATE */
    public function lineRate(Connection $connection, AccountFacts $facts, TaxScenario $scenario, OrderLine $line, string $source): string
    {
        $prefix = $scenario->ratePrefix();
        $code = $line->taxCode === null ? '' : trim($line->taxCode);

        return $this->resolve($connection, $facts, $scenario, $source, "line {$line->lineKey}", $line->taxRate, $code === '' ? [] : ["{$prefix}code:{$code}"], []);
    }

    /** @throws OrderRefused MAPPING_INVALID (none found), INVALID_VAT_RATE */
    public function shippingRate(Connection $connection, AccountFacts $facts, TaxScenario $scenario, ?OrderTotals $totals, string $source): string
    {
        return $this->resolve($connection, $facts, $scenario, $source, 'shipping', $totals?->shippingTaxRate, [], [$scenario->ratePrefix() . 'shipping']);
    }

    /**
     * @param list<string> $before exact keys tried before the shop's rate (its `rate:` key is added after them)
     * @param list<string> $after exact keys tried after the shop's rate, before `*`
     */
    private function resolve(Connection $connection, AccountFacts $facts, TaxScenario $scenario, string $source, string $what, ?string $shopRate, array $before, array $after): string
    {
        $prefix = $scenario->ratePrefix();
        $rate = null;
        // A code mapping wins before the shop's rate is even read, so a broken stored rate does not hide it.
        $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys($before), $source, false);

        if ($mapped === null && $shopRate !== null && trim($shopRate) !== '') {
            $rate = MappingDomains::rate($shopRate) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, "The VAT rate of {$what} in the order is not a percentage.");
            $before[] = "{$prefix}rate:{$rate}";
            $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys(["{$prefix}rate:{$rate}"]), $source, false);
        }

        if ($mapped === null && $rate === null) {
            $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys([...$after, "{$prefix}*"]), $source, false);
        }

        if ($mapped !== null) {
            $rate = (string) $mapped['vat_rate'];
        }

        if ($rate === null) {
            $keys = implode(', ', array_map(static fn (string $k) => MappingDomains::VAT_RATE . ':' . $k, self::keys([...$before, ...$after, "{$prefix}*"])));

            throw new OrderRefused(OrderRefused::MAPPING_INVALID, "No VAT rate for {$what}: the order stores none and no mapping gives one (add one of {$keys}).");
        }

        $country = $scenario->oss() ? (string) $scenario->country : $facts->country;
        $allowed = $facts->ratesOf($country);

        if (!in_array($rate, $allowed, true)) {
            throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, "The VAT rate {$rate} % of {$what} is not one of tax.allowed_rates for {$country} ("
                . ($allowed === [] ? 'none configured' : implode(', ', $allowed)) . ').');
        }

        return $rate;
    }

    private function defaultIncludesTax(Connection $connection, OrderSnapshot $order): ?bool
    {
        $setting = $this->settings->get($connection, 'tax.prices_include_tax_default');

        return $order->totals?->pricesIncludeTax ?? (is_bool($setting) ? $setting : null);
    }

    /**
     * The keys the domain accepts (a tax code with other characters cannot be mapped), without repeats.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function keys(array $keys): array
    {
        return array_values(array_unique(array_filter($keys, static fn (string $k) => preg_match(MappingDomains::KEYS[MappingDomains::VAT_RATE], $k) === 1)));
    }
}
