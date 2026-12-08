<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mappings;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Mapping values of a connection as deliveries use them: the first of the given keys that has a live mapping, then
 * the domain's `*`, each for the order source first, then connection-wide. Each value is checked locally on use, since the kernel stores values unchecked (KR-5): a broken
 * one is a permanent MAPPING_INVALID that names the domain and key, so saving a fixed value can requeue it.
 */
final class FakturoidMappings
{
    /** Fakturoid's payment method for the kinds of aFina's PaymentMethod, when no mapping says otherwise. */
    public const PAYMENT_KINDS = [
        PaymentMethod::BANK_TRANSFER => 'bank',
        PaymentMethod::CARD => 'card',
        PaymentMethod::CASH_ON_DELIVERY => 'cod',
        PaymentMethod::CASH => 'cash',
    ];

    public function __construct(private readonly MappingRepository $mappings, private readonly Settings $settings)
    {
    }

    /**
     * Key by key, most specific first and `*` last, the mapping of the order source before the connection-wide one
     * (empty source): a source's `*` does not hide a connection-wide mapping of a more specific key.
     *
     * @param list<string> $keys most specific first; `*` is tried after them unless `$wildcard` is false
     * @return array<string, mixed>|null the checked (normalized) value, null when nothing is mapped
     * @throws OrderRefused MAPPING_INVALID
     */
    public function value(Connection $connection, string $domain, array $keys, string $source = '', bool $wildcard = true): ?array
    {
        foreach ($wildcard ? [...$keys, MappingQuery::WILDCARD] : $keys as $key) {
            $found = $this->find($connection, $domain, $key, $source);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** The linked inventory item of a SKU (`fakturoid.item` `sku:<sku>`) for the source, else connection-wide; no `*`. */
    public function inventoryItemId(Connection $connection, string $sku, string $source = ''): ?int
    {
        $found = $this->find($connection, MappingDomains::ITEM, 'sku:' . $sku, $source);

        return $found === null ? null : (int) $found['inventory_item_id'];
    }

    /** @return array<string, mixed>|null */
    private function find(Connection $connection, string $domain, string $key, string $source): ?array
    {
        foreach (array_unique([$source, '']) as $scope) {
            $found = $this->mappings->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $scope));

            if ($found === null || $found->tombstone) {
                continue;
            }

            $check = $this->domains($connection)->check($domain, $key, $found->value);

            if (!$check->ok) {
                $where = $scope === '' ? '' : " (source {$scope})";

                throw new OrderRefused(OrderRefused::MAPPING_INVALID, "The mapping {$domain}:{$key}{$where} is not valid: {$check->message}");
            }

            return MappingDomains::accepted($check, $found->value);
        }

        return null;
    }

    /**
     * Fakturoid's payment method of an order (K45): the capture's method code when given, then the order's method
     * code, then `kind:<kind>`, then `*`, then the default of the kind. Null when the order names no method and
     * nothing is mapped: Fakturoid's account default applies.
     *
     * @param string|null $methodCode the `method_code` of the capture that paid the order
     * @return array{payment_method: string, custom_payment_method?: string}|null
     */
    public function paymentMethod(Connection $connection, OrderSnapshot $order, ?string $methodCode = null): ?array
    {
        $method = property_exists($order, 'paymentMethod') ? $order->paymentMethod : null;
        $keys = $method === null ? [] : array_values(array_filter([$method->code, $method->kind === null ? null : 'kind:' . $method->kind]));
        $methodCode = $methodCode === null ? '' : trim($methodCode);

        if ($methodCode !== '' && preg_match(MappingDomains::KEYS[MappingDomains::PAYMENT_METHOD], $methodCode) === 1 && !str_starts_with($methodCode, 'kind:') && $methodCode !== MappingQuery::WILDCARD) {
            $keys = array_values(array_unique([$methodCode, ...$keys]));
        }

        $value = $this->value($connection, MappingDomains::PAYMENT_METHOD, $keys, $order->source);

        if ($value !== null) {
            return $value;
        }

        $default = $method?->kind === null ? null : (self::PAYMENT_KINDS[$method->kind] ?? null);

        return $default === null ? null : ['payment_method' => $default];
    }

    /** Fakturoid's document language for the order's language, or null for the account's default. */
    public function language(Connection $connection, ?string $lang, string $source = ''): ?string
    {
        $lang = $lang === null ? '' : strtolower(trim($lang));
        $value = $this->value($connection, MappingDomains::LANGUAGE, preg_match(MappingDomains::KEYS[MappingDomains::LANGUAGE], $lang) === 1 && $lang !== '*' ? [$lang] : [], $source);

        return $value['language'] ?? null;
    }

    private function domains(Connection $connection): MappingDomains
    {
        return MappingDomains::forConnection($connection, $this->settings);
    }
}
