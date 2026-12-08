<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Exceptions\PaginationLimit;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The variable symbol of a proforma (spec §11.6): the Czech and Slovak payment reference, digits only, at most 10
 * (banking convention; Fakturoid documents no rule of its own, A.14). It only helps match the bank payment.
 *
 * - `proforma.variable_symbol = fakturoid` (default): none is sent and Fakturoid derives it from the number.
 * - `order`: the order's `reference` when it is all digits, else its local id when that is; leading zeros dropped
 *   (banks ignore them); 1 to 10 digits, else none (Fakturoid's, never a failure).
 *
 * collisions() asks Fakturoid for unpaid, uncancelled documents carrying the symbol; the caller never replaces it.
 */
final class VariableSymbol
{
    public const FAKTUROID = 'fakturoid';
    public const ORDER = 'order';
    public const MAX_DIGITS = 10;

    /** Statuses of documents whose symbol no payment is expected for any more. */
    public const SETTLED = ['paid', 'cancelled'];

    /**
     * Whether collisions() can be trusted: Fakturoid documents no exact `variable_symbol` filter on the invoice index,
     * and that its full-text search covers the symbol is unverified (A.41); the owner confirms it per connection.
     */
    public static function searchVerified(Connection $connection, Settings $settings): bool
    {
        return (bool) $settings->get($connection, 'proforma.vs_search_verified', false);
    }

    public static function mode(Connection $connection, Settings $settings): string
    {
        return $settings->get($connection, 'proforma.variable_symbol', self::FAKTUROID) === self::ORDER ? self::ORDER : self::FAKTUROID;
    }

    /** The symbol to send, null to let Fakturoid derive it. */
    public static function decide(string $mode, OrderSnapshot $order): ?string
    {
        return $mode === self::ORDER ? self::fromOrder($order) : null;
    }

    public static function fromOrder(OrderSnapshot $order): ?string
    {
        foreach ([$order->reference, $order->localId] as $candidate) {
            $candidate = trim((string) $candidate);

            if (preg_match('~^\d+$~', $candidate) === 1) {
                return self::normalize($candidate);
            }
        }

        return null;
    }

    /** The digits without leading zeros, null when that leaves nothing or more than MAX_DIGITS. */
    public static function normalize(string $digits): ?string
    {
        $digits = ltrim($digits, '0');

        return $digits !== '' && strlen($digits) <= self::MAX_DIGITS && ctype_digit($digits) ? $digits : null;
    }

    /** Whether two symbols name the same payment reference (leading zeros do not count). */
    public static function same(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && ltrim(trim($a), '0') === ltrim(trim($b), '0');
    }

    /**
     * Documents in Fakturoid that carry the symbol and still wait for a payment, other than the one with
     * `$ownCustomId`. Fakturoid's full-text search (`invoices/search.json?query=`) is filtered exactly here; the
     * index has no documented filter by symbol, and a search that does not index it misses a document created
     * outside the package (hence searchVerified()).
     *
     * @return list<int> their ids; a search too long to read counts as one hit (0)
     */
    public static function collisions(FakturoidClient $client, string $symbol, string $ownCustomId): array
    {
        try {
            $found = $client->paginate('invoices/search.json', ['query' => $symbol]);
        } catch (PaginationLimit) {
            return [0];
        }

        $hits = [];

        foreach ($found as $document) {
            if (!is_array($document) || !is_scalar($document['variable_symbol'] ?? null) || !self::same((string) $document['variable_symbol'], $symbol)) {
                continue;
            }

            $cancelled = is_string($document['cancelled_at'] ?? null) && $document['cancelled_at'] !== '';

            if ($cancelled || in_array($document['status'] ?? null, self::SETTLED, true) || ($document['custom_id'] ?? null) === $ownCustomId) {
                continue;
            }

            $hits[] = (int) ($document['id'] ?? 0);
        }

        return $hits;
    }
}
