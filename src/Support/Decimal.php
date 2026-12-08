<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/**
 * Amounts as Fakturoid answers them: a JSON number (`121.0`) or a decimal string (`"121.00"`); which one the API
 * sends is not documented (docs/fakturoid-api-notes.md). One converter for every comparison, so a total and a
 * payment are read the same way.
 */
final class Decimal
{
    /** Minor units of `$value` in `$currency`; null for anything that is not an amount of that currency. */
    public static function minor(mixed $value, string $currency): ?int
    {
        $exponent = CurrencyTable::exponent($currency);

        if ($exponent === null) {
            return null;
        }

        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value) && is_finite($value)) {
            $value = number_format($value, $exponent, '.', '');
        }

        if (!is_string($value)) {
            return null;
        }

        try {
            return Money::fromDecimalString(trim($value), $currency)->amount_minor;
        } catch (\Throwable) {
            return null;
        }
    }
}
