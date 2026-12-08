<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * The order cannot be handed to Fakturoid as it is (routing, buyer, lines or a mapping), and sending it again will not
 * help until the operator changes something: a permanent failure with the remedy of its code. Nothing was sent.
 */
final class OrderRefused extends FakturoidException
{
    public const ROUTING_AMBIGUOUS = 'ROUTING_AMBIGUOUS';
    public const SUBJECT_IDENTITY_MISSING = 'SUBJECT_IDENTITY_MISSING';
    public const SUBJECT_DATA_MISSING = 'SUBJECT_DATA_MISSING';
    public const COUNTRY_UNKNOWN = 'COUNTRY_UNKNOWN';
    public const UNMAPPED_PRODUCT = 'UNMAPPED_PRODUCT';
    public const MAPPING_INVALID = 'MAPPING_INVALID';
    public const CATCH_ALL_SUBJECT = 'CONFIG_CATCH_ALL_SUBJECT';
    public const PLAN_UPGRADE_REQUIRED = 'PLAN_UPGRADE_REQUIRED';

    // Tax and the invoice (spec §9, §10.2).
    public const VAT_STATUS_UNKNOWN = 'VAT_STATUS_UNKNOWN';
    public const INVALID_VAT_RATE = 'INVALID_VAT_RATE';
    public const PRICE_MODE_UNKNOWN = 'PRICE_MODE_UNKNOWN';
    public const PRICE_MODE_MIXED = 'PRICE_MODE_MIXED';
    public const PRICE_MISSING = 'PRICE_MISSING';
    public const DISCOUNT_MIXED_RATES = 'DISCOUNT_MIXED_RATES';
    public const EXCHANGE_RATE_REQUIRED = 'EXCHANGE_RATE_REQUIRED';
    public const REVERSE_CHARGE_NO_VAT_ID = 'REVERSE_CHARGE_NO_VAT_ID';
    public const TAX_SCENARIO_UNSUPPORTED = 'TAX_SCENARIO_UNSUPPORTED';
    public const TAXABLE_DATE_UNKNOWN = 'TAXABLE_DATE_UNKNOWN';
    public const LINE_AMOUNT_INVALID = 'LINE_AMOUNT_INVALID';
    public const PAYLOAD_HOOK_INVALID = 'PAYLOAD_HOOK_INVALID';

    public function retryable(): bool
    {
        return false;
    }
}
