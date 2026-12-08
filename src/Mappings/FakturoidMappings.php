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
 * the domain's `*`. Each value is checked locally on use, since the kernel stores values unchecked (KR-5): a broken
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
     * @param list<string> $keys most specific first; `*` is tried after them
     * @return array<string, mixed>|null the checked (normalized) value, null when nothing is mapped
     * @throws OrderRefused MAPPING_INVALID
     */
    public function value(Connection $connection, string $domain, array $keys): ?array
    {
        foreach ([...$keys, MappingQuery::WILDCARD] as $key) {
            $found = $this->mappings->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment()));

            if ($found === null || $found->tombstone) {
                continue;
            }

            $check = $this->domains($connection)->check($domain, $key, $found->value);

            if (!$check->ok) {
                throw new OrderRefused(OrderRefused::MAPPING_INVALID, "The mapping {$domain}:{$key} is not valid: {$check->message}");
            }

            return MappingDomains::accepted($check, $found->value);
        }

        return null;
    }

    /** The linked inventory item of a SKU (`fakturoid.item` `sku:<sku>`), without the domain's `*`. */
    public function inventoryItemId(Connection $connection, string $sku): ?int
    {
        $found = $this->mappings->getExact(new MappingQuery(MappingDomains::ITEM, 'sku:' . $sku, $connection->id(), $connection->environment()));

        if ($found === null || $found->tombstone) {
            return null;
        }

        $check = $this->domains($connection)->check(MappingDomains::ITEM, 'sku:' . $sku, $found->value);

        if (!$check->ok) {
            throw new OrderRefused(OrderRefused::MAPPING_INVALID, 'The mapping ' . MappingDomains::ITEM . ":sku:{$sku} is not valid: {$check->message}");
        }

        return (int) MappingDomains::accepted($check, $found->value)['inventory_item_id'];
    }

    /**
     * Fakturoid's payment method of an order (K45): the method code, then `kind:<kind>`, then `*`, then the default
     * of the kind. Null when the order names no method and nothing is mapped: Fakturoid's account default applies.
     *
     * @return array{payment_method: string, custom_payment_method?: string}|null
     */
    public function paymentMethod(Connection $connection, OrderSnapshot $order): ?array
    {
        $method = property_exists($order, 'paymentMethod') ? $order->paymentMethod : null;
        $keys = $method === null ? [] : array_values(array_filter([$method->code, $method->kind === null ? null : 'kind:' . $method->kind]));
        $value = $this->value($connection, MappingDomains::PAYMENT_METHOD, $keys);

        if ($value !== null) {
            return $value;
        }

        $default = $method?->kind === null ? null : (self::PAYMENT_KINDS[$method->kind] ?? null);

        return $default === null ? null : ['payment_method' => $default];
    }

    /** Fakturoid's document language for the order's language, or null for the account's default. */
    public function language(Connection $connection, ?string $lang): ?string
    {
        $lang = $lang === null ? '' : strtolower(trim($lang));
        $value = $this->value($connection, MappingDomains::LANGUAGE, preg_match(MappingDomains::KEYS[MappingDomains::LANGUAGE], $lang) === 1 && $lang !== '*' ? [$lang] : []);

        return $value['language'] ?? null;
    }

    private function domains(Connection $connection): MappingDomains
    {
        return MappingDomains::forConnection($connection, $this->settings);
    }
}
