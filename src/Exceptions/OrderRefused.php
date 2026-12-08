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

    public function retryable(): bool
    {
        return false;
    }
}
