<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Events\Money;
use Elcreator\aFinaFakturoid\Support\Decimal;

/**
 * A refund split by a person over the lines of the Fakturoid invoice it returns money of (ACC-13): what each line
 * charged, what earlier corrections took of it and what is left, and the correction that takes back the amounts the
 * person named. Nothing is guessed: no line gets a share the person did not give it.
 *
 * Amounts are minor units. A line's tax base and VAT follow the invoice's own price mode and rate (VAT is not charged
 * under reverse charge or by a non-payer). The correction is issued with gross prices at each line's own rate, so
 * Fakturoid charges the VAT the original line did; a line taken back in full is held in aFina's ledger with exactly
 * what was left of its base and VAT, and the difference to Fakturoid's own rounding of that line is shown.
 */
final class RefundAllocation
{
    public const LINE_PREFIX = 'fakturoid-line-';

    /**
     * The invoice's lines with what is left of each. `$taken` holds what earlier corrections took per line key, signed
     * as the line (a credit of a line takes a positive amount); `$unknown`: an earlier correction did not say which
     * lines it took, so nothing left is known.
     *
     * @param array<string, mixed> $invoice the invoice as Fakturoid answers it now
     * @param array<string, array{0: int, 1: int}> $taken base and VAT taken per line key
     * @return list<array{n: int, key: string, name: string, quantity: string, unit_name: ?string, unit_price: string, rate: string, base_minor: int, vat_minor: int,
     *     gross_minor: int, taken_minor: int, remaining_base_minor: ?int, remaining_vat_minor: ?int, remaining_minor: ?int}>
     */
    public static function positions(array $invoice, bool $charged, array $taken = [], bool $unknown = false): array
    {
        $currency = (string) ($invoice['currency'] ?? '');
        $gross = ($invoice['vat_price_mode'] ?? null) === Corrections::GROSS;
        $out = [];

        foreach (array_values(array_filter(is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [], 'is_array')) as $i => $line) {
            $quantity = (float) ($line['quantity'] ?? 1);
            $amount = Decimal::minor(number_format($quantity * (float) ($line['unit_price'] ?? 0), 2, '.', ''), $currency) ?? 0;
            $rate = self::number((float) ($line['vat_rate'] ?? 0));
            $vat = !$charged ? 0 : (int) round($gross ? $amount * (float) $rate / (100 + (float) $rate) : $amount * (float) $rate / 100);
            $base = $gross ? $amount - $vat : $amount;
            $key = self::LINE_PREFIX . (isset($line['id']) && is_scalar($line['id']) && (string) $line['id'] !== '' ? (string) $line['id'] : '#' . ($i + 1));
            [$takenBase, $takenVat] = $taken[$key] ?? [0, 0];

            $out[] = [
                'n' => $i + 1,
                'key' => $key,
                'name' => (string) ($line['name'] ?? ''),
                'quantity' => self::number($quantity),
                'unit_name' => is_string($line['unit_name'] ?? null) && $line['unit_name'] !== '' ? $line['unit_name'] : null,
                'unit_price' => (string) ($line['unit_price'] ?? '0'),
                'rate' => $rate,
                'base_minor' => $base,
                'vat_minor' => $vat,
                'gross_minor' => $base + $vat,
                'taken_minor' => $takenBase + $takenVat,
                'remaining_base_minor' => $unknown ? null : $base - $takenBase,
                'remaining_vat_minor' => $unknown ? null : $vat - $takenVat,
                'remaining_minor' => $unknown ? null : $base + $vat - $takenBase - $takenVat,
            ];
        }

        return $out;
    }

    /**
     * Reads a person's split: `<line number>=<amount>` pairs separated by `;` or new lines, such as `1=50.00; 3=-10.00`
     * (a discount line takes back a negative amount).
     *
     * @return array<int, int> minor units per line number
     * @throws AllocationRefused allocation_unreadable
     */
    public static function parse(string $text, string $currency): array
    {
        $amounts = [];

        foreach (preg_split('~[;\r\n]+~', $text) ?: [] as $pair) {
            if (trim($pair) === '') {
                continue;
            }

            if (preg_match('~^\s*#?([1-9]\d{0,3})\s*=\s*(-?)\s*(\d+(?:\.\d+)?)\s*$~', $pair, $m) !== 1 || isset($amounts[(int) $m[1]])) {
                throw new AllocationRefused('allocation_unreadable', null);
            }

            $minor = Decimal::minor($m[3], $currency) ?? throw new AllocationRefused('allocation_unreadable', (int) $m[1]);
            $amounts[(int) $m[1]] = $m[2] === '-' ? -$minor : $minor;
        }

        if ($amounts === []) {
            throw new AllocationRefused('allocation_empty', null);
        }

        ksort($amounts);

        return $amounts;
    }

    /**
     * The correction that takes back `$amounts` (minor units per line number, signed as the line), checked against what
     * is left of each line and against the refund within `$tolerance`.
     *
     * @param list<array<string, mixed>> $positions as positions() answers them
     * @param array<int, int> $amounts
     * @return array{lines: list<array<string, mixed>>, mode: string, ledger: list<array{0: ?string, 1: string, 2: int, 3: int, 4: ?int, 5: ?int}>,
     *     rows: list<array<string, mixed>>, total_minor: int, refund_minor: int, difference_minor: int}
     * @throws AllocationRefused line_unknown, line_sign, remaining_unknown, exceeds_remaining, total_differs
     */
    public static function propose(array $positions, array $amounts, int $refundMinor, int $tolerance, string $currency, bool $charged): array
    {
        $byNumber = array_column($positions, null, 'n');
        $lines = [];
        $ledger = [];
        $rows = [];

        foreach ($amounts as $n => $amount) {
            $line = $byNumber[$n] ?? throw new AllocationRefused('line_unknown', $n);

            if ($amount === 0 || $line['gross_minor'] === 0 || ($amount < 0) !== ($line['gross_minor'] < 0)) {
                throw new AllocationRefused('line_sign', $n);
            }

            if ($line['remaining_minor'] === null) {
                throw new AllocationRefused('remaining_unknown', $n);
            }

            if (abs($amount) > abs($line['remaining_minor']) || ($line['remaining_minor'] < 0) !== ($amount < 0)) {
                throw new AllocationRefused('exceeds_remaining', $n);
            }

            $rate = (float) $line['rate'];
            // What Fakturoid charges on a gross line at this rate; a line taken back in full holds exactly what was left.
            $vat = $charged ? (int) round($amount * $rate / (100 + $rate)) : 0;
            $full = $amount === $line['remaining_minor'];
            [$baseDelta, $vatDelta] = $full ? [-$line['remaining_base_minor'], -$line['remaining_vat_minor']] : [-($amount - $vat), -$vat];
            $unit = self::unitGross($line);
            $count = $unit !== null && $amount % $unit === 0 && intdiv($amount, $unit) > 0 ? intdiv($amount, $unit) : null;

            $lines[] = array_filter([
                'name' => $line['name'],
                'quantity' => $count === null ? '-1' : (string) -$count,
                'unit_name' => $count === null ? null : $line['unit_name'],
                'unit_price' => self::decimal($count === null ? $amount : $unit, $currency),
                'vat_rate' => $line['rate'],
            ], static fn ($v) => $v !== null);
            // aFina keeps a line's original amounts only when neither is negative: a discount line counts by its rate.
            $keyed = $line['base_minor'] >= 0 && $line['vat_minor'] >= 0;
            $ledger[] = [$keyed ? $line['key'] : null, $line['rate'], $baseDelta, $vatDelta, $keyed ? $line['base_minor'] : null, $keyed ? $line['vat_minor'] : null];
            $rows[] = ['n' => $n, 'name' => $line['name'], 'rate' => $line['rate'], 'amount_minor' => $amount, 'quantity' => $count, 'base_minor' => -$baseDelta,
                'vat_minor' => -$vatDelta, 'rounding_minor' => $full ? $vat + $vatDelta : 0, 'remaining_after_minor' => $line['remaining_minor'] - $amount];
        }

        $total = array_sum($amounts);

        if (abs($refundMinor - $total) > $tolerance) {
            throw new AllocationRefused('total_differs', null);
        }

        return ['lines' => $lines, 'mode' => Corrections::GROSS, 'ledger' => $ledger, 'rows' => $rows, 'total_minor' => $total, 'refund_minor' => $refundMinor,
            'difference_minor' => $refundMinor - $total];
    }

    /**
     * What the person confirms: the refund (`$ref`, its amount), the invoice's lines and what is left of them, and the
     * split. Anything of them changed in between asks for a new confirmation; a code never confirms another refund.
     *
     * @param list<array<string, mixed>> $positions
     * @param array<int, int> $amounts
     */
    public static function fingerprint(string $ref, int $invoiceId, array $positions, array $amounts, int $refundMinor): string
    {
        $lines = array_map(static fn (array $p) => [$p['key'], $p['name'], $p['quantity'], $p['unit_price'], $p['rate'], $p['gross_minor'], $p['remaining_minor']], $positions);
        ksort($amounts);

        return substr(hash('sha256', json_encode([$ref, $invoiceId, $lines, $amounts, $refundMinor], JSON_THROW_ON_ERROR)), 0, 12);
    }

    /** The line's gross unit price in minor units, when its quantity is whole and divides its gross amount. */
    private static function unitGross(array $line): ?int
    {
        $quantity = (float) $line['quantity'];

        if ($quantity <= 0 || floor($quantity) !== $quantity || $line['gross_minor'] % (int) $quantity !== 0) {
            return null;
        }

        $unit = intdiv($line['gross_minor'], (int) $quantity);

        return $unit === 0 ? null : $unit;
    }

    public static function decimal(int $minor, string $currency): string
    {
        return ($minor < 0 ? '-' : '') . (new Money(abs($minor), $currency))->toDecimalString();
    }

    /** A plain decimal string without trailing zeros: `-1`, `2.5`, `21`. */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
