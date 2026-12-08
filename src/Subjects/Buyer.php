<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Subjects;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;

/**
 * The buyer of an order as Fakturoid documents name them: the same name, street and country for a new contact
 * (spec §7.2) and for an invoice's `client_*` fields (§10.2).
 */
final class Buyer
{
    /** The company name the buyer goes under: the customer's, else the billing address's. */
    public static function companyName(OrderSnapshot $order): ?string
    {
        return self::text($order->customer?->company) ?? self::text($order->billingAddress?->company);
    }

    /** The person's name: the customer's, else the billing address's. */
    public static function personName(OrderSnapshot $order): ?string
    {
        return self::text($order->customer?->name) ?? self::text($order->billingAddress?->name);
    }

    /** The company, else the person, else the email; null when the order has none of them. */
    public static function name(OrderSnapshot $order): ?string
    {
        return self::companyName($order) ?? self::personName($order) ?? self::text($order->customer?->email);
    }

    /** Address lines 1 and 2 of the billing address, joined. */
    public static function street(OrderSnapshot $order): ?string
    {
        $address = $order->billingAddress;

        return self::text(implode(', ', array_filter([self::text($address?->line1), self::text($address?->line2)])));
    }

    /** A company buyer by type, company id, or a company name on the customer or the billing address. */
    public static function isCompany(OrderSnapshot $order): bool
    {
        $customer = $order->customer;

        return self::companyName($order) !== null || ($customer !== null && ($customer->type === OrderCustomer::COMPANY
            || (property_exists($customer, 'companyId') && OrderCustomer::identifier($customer->companyId) !== null)));
    }

    /**
     * A business buyer for VAT: marked a company, or with a company id (IČO) or tax id (DIČ, VAT id); the duty to
     * document a received payment covers such buyers (LB-CZ-VAT-28-1D, LB-SK-VAT-72).
     */
    public static function isBusiness(OrderSnapshot $order): bool
    {
        $customer = $order->customer;

        // K44 added companyId and taxId; an older kernel has only vatId.
        return $customer !== null && ($customer->type === OrderCustomer::COMPANY || OrderCustomer::vatIdentifier($customer->vatId) !== null
            || (property_exists($customer, 'companyId') && OrderCustomer::identifier($customer->companyId) !== null)
            || (property_exists($customer, 'taxId') && OrderCustomer::identifier($customer->taxId) !== null));
    }

    /**
     * The billing country as ISO-2: as stored, or the stored text mapped by `subjects.country_map`; null without a
     * billing address or country.
     *
     * @param array<array-key, mixed> $countryMap `subjects.country_map`
     * @throws OrderRefused COUNTRY_UNKNOWN for text the map does not know
     */
    public static function country(OrderSnapshot $order, array $countryMap): ?string
    {
        $address = $order->billingAddress;

        if ($address === null || $address->country !== null) {
            return $address?->country;
        }

        $text = mb_strtolower(trim((string) $address->countryText));

        if ($text === '') {
            return null;
        }

        foreach ($countryMap as $from => $iso) {
            if (mb_strtolower(trim((string) $from)) === $text && is_string($iso) && preg_match('~^[A-Za-z]{2}$~', $iso) === 1) {
                return strtoupper($iso);
            }
        }

        throw new OrderRefused(OrderRefused::COUNTRY_UNKNOWN, 'The billing country of the order is not an ISO code and subjects.country_map does not map it.');
    }

    public static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
