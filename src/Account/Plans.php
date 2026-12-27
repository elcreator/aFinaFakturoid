<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Account;

/**
 * Fakturoid plans: monthly request quota (A.6, spec §19.2) and features (A.24, A.33).
 *
 * The strings `account.json` returns in `plan` are not documented (A.40). They are read leniently: case,
 * diacritics, spaces and dashes are ignored ("Na každý den" → `na_kazdy_den`). When that fails, `api_calls_limit`
 * names the plan where it is unambiguous; 1,500 fits both Zdarma and Na lehko, so it names none.
 */
final class Plans
{
    public const ZDARMA = 'zdarma';
    public const NA_LEHKO = 'na_lehko';
    public const NA_KAZDY_DEN = 'na_kazdy_den';
    public const NA_MAXIMUM = 'na_maximum';
    public const TEST = 'test';

    /** The values of the connection setting `plan`; `auto` reads the account. */
    public const OPTIONS = ['auto', self::ZDARMA, self::NA_LEHKO, self::NA_KAZDY_DEN, self::NA_MAXIMUM, self::TEST];

    /** Requests a month (A.6). */
    public const LIMITS = [
        self::ZDARMA => 1500,
        self::NA_LEHKO => 1500,
        self::NA_KAZDY_DEN => 3000,
        self::NA_MAXIMUM => 20000,
        self::TEST => 10000,
    ];

    /**
     * Features by plan (A.24, A.33): webhooks, Peppol and emailed documents (`messages`) on paid plans, bank pairing from Na každý den, inventory on
     * Na maximum. What a developer test account offers is not documented; it is assumed to have everything.
     */
    public const FEATURES = [
        self::ZDARMA => ['webhooks' => false, 'pairing' => false, 'inventory' => false, 'peppol' => false, 'messages' => false],
        self::NA_LEHKO => ['webhooks' => true, 'pairing' => false, 'inventory' => false, 'peppol' => true, 'messages' => true],
        self::NA_KAZDY_DEN => ['webhooks' => true, 'pairing' => true, 'inventory' => false, 'peppol' => true, 'messages' => true],
        self::NA_MAXIMUM => ['webhooks' => true, 'pairing' => true, 'inventory' => true, 'peppol' => true, 'messages' => true],
        self::TEST => ['webhooks' => true, 'pairing' => true, 'inventory' => true, 'peppol' => true, 'messages' => true],
    ];

    private const ALIASES = [
        'zdarma' => self::ZDARMA,
        'free' => self::ZDARMA,
        'na_lehko' => self::NA_LEHKO,
        'lehko' => self::NA_LEHKO,
        'na_kazdy_den' => self::NA_KAZDY_DEN,
        'kazdy_den' => self::NA_KAZDY_DEN,
        'na_maximum' => self::NA_MAXIMUM,
        'maximum' => self::NA_MAXIMUM,
        'test' => self::TEST,
    ];

    /** A plan string from Fakturoid or the settings → a plan key, or null when it is not recognised. */
    public static function normalize(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $key = strtr(mb_strtolower(trim($raw)), ['á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z']);
        $key = trim((string) preg_replace('~[^a-z0-9]+~', '_', $key), '_');

        if (isset(self::ALIASES[$key])) {
            return self::ALIASES[$key];
        }

        return str_contains($key, 'test') ? self::TEST : null;
    }

    /** The plan a monthly limit names unambiguously. */
    public static function fromLimit(mixed $limit): ?string
    {
        return match (is_numeric($limit) ? (int) $limit : null) {
            3000 => self::NA_KAZDY_DEN,
            20000 => self::NA_MAXIMUM,
            10000 => self::TEST,
            default => null,
        };
    }

    /**
     * The plan of a connection: the setting when it names one, else the account snapshot's `plan`, else its
     * `api_calls_limit`.
     *
     * @param array<string, mixed>|null $account the stored snapshot
     */
    public static function resolve(mixed $setting, ?array $account): ?string
    {
        if (is_string($setting) && $setting !== 'auto' && isset(self::LIMITS[$setting])) {
            return $setting;
        }

        return self::normalize($account['plan'] ?? null) ?? self::fromLimit($account['api_calls_limit'] ?? null);
    }

    /** @return array{webhooks: ?bool, pairing: ?bool, inventory: ?bool, peppol: ?bool, messages: ?bool} null where the plan is unknown */
    public static function features(?string $plan): array
    {
        return self::FEATURES[$plan] ?? ['webhooks' => null, 'pairing' => null, 'inventory' => null, 'peppol' => null, 'messages' => null];
    }
}
