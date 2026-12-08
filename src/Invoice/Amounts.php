<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;

/**
 * Exact integer arithmetic on minor units for invoice lines: quantities and rates are decimal strings, so no float
 * and no bcmath (not required by the package). Rounding is half away from zero.
 *
 * total() predicts the invoice total Fakturoid will compute from a payload's lines: each line is
 * round(quantity × unit price); with prices without VAT and VAT charged, plus round(line × rate / 100) per line.
 * Whether Fakturoid rounds per line or per rate summary is unverified (docs/fakturoid-api-notes.md); FK05 compares
 * Fakturoid's total after creation.
 */
final class Amounts
{
    public const QUANTITY_PATTERN = '~^\d{1,9}(?:\.\d{1,6})?$~';

    private const RATE_SCALE = 10000;

    /** A quantity as the shortest decimal string ("2", "1.5"). */
    public static function quantity(string $quantity): string
    {
        $quantity = trim($quantity);

        if (preg_match(self::QUANTITY_PATTERN, $quantity) !== 1) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'A line quantity is not a decimal number with at most 6 places.');
        }

        $quantity = ltrim($quantity, '0');
        $quantity = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;

        return $quantity === '' || $quantity[0] === '.' ? '0' . $quantity : $quantity;
    }

    /** round(quantity × unit price) in minor units. */
    public static function times(int $unitMinor, string $quantity): int
    {
        [$whole, $fraction] = array_pad(explode('.', self::quantity($quantity)), 2, '');
        $scale = 10 ** strlen($fraction);

        return self::divRound(self::multiply($unitMinor, (int) ($whole . $fraction)), $scale);
    }

    /** round(amount × rate / 100), the VAT of a net amount. */
    public static function vat(int $netMinor, string $rate): int
    {
        return self::divRound(self::multiply($netMinor, self::scaledRate($rate)), 100 * self::RATE_SCALE);
    }

    /** round(gross / (1 + rate / 100)), the net part of a gross amount. */
    public static function netOf(int $grossMinor, string $rate): int
    {
        return self::divRound(self::multiply($grossMinor, 100 * self::RATE_SCALE), 100 * self::RATE_SCALE + self::scaledRate($rate));
    }

    /**
     * The total Fakturoid computes from the lines, in minor units of `$currency`.
     *
     * @param list<array<string, mixed>> $lines payload lines (`unit_price` and `quantity` decimal strings, `vat_rate`)
     * @param bool $addVat whether VAT is added to the line amounts (prices without VAT, VAT charged)
     */
    public static function total(array $lines, string $currency, bool $addVat): int
    {
        $total = 0;

        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'An invoice line is not an object.');
            }

            $amount = self::times(self::minor($line['unit_price'] ?? null, $currency), (string) ($line['quantity'] ?? '1'));
            $total = self::add($total, $addVat ? self::add($amount, self::vat($amount, (string) ($line['vat_rate'] ?? '0'))) : $amount);
        }

        return $total;
    }

    /** A decimal amount of the payload in minor units, exactly. */
    public static function minor(mixed $amount, string $currency): int
    {
        try {
            return Money::fromDecimalString(is_int($amount) ? (string) $amount : (is_string($amount) ? trim($amount) : ''), $currency)->amount_minor;
        } catch (MoneyException) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "A line price is not an exact {$currency} amount.");
        }
    }

    private static function scaledRate(string $rate): int
    {
        $normalized = MappingDomains::rate($rate) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, 'A line VAT rate is not a percentage.');
        [$whole, $fraction] = array_pad(explode('.', $normalized), 2, '');

        return (int) $whole * self::RATE_SCALE + (int) str_pad($fraction, 4, '0');
    }

    /** $numerator / $denominator (> 0), rounded half away from zero. */
    private static function divRound(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;

        if (2 * abs($remainder) >= $denominator) {
            $quotient += $numerator < 0 ? -1 : 1;
        }

        return $quotient;
    }

    private static function multiply(int $a, int $b): int
    {
        return self::exact($a * $b);
    }

    private static function add(int $a, int $b): int
    {
        return self::exact($a + $b);
    }

    /** An int operation that overflowed gives a float. */
    private static function exact(int|float $value): int
    {
        if (!is_int($value)) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'An invoice amount is out of range.');
        }

        return $value;
    }
}
