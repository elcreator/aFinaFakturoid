<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/**
 * Fakturoid's per-window limit as its headers state it (A.7), never assumed:
 * `X-RateLimit-Policy: default;q=400;w=60` and `X-RateLimit: default;r=398;t=55`.
 * The `default` policy wins when several are listed, else the first one.
 */
final class RateLimitHeaders
{
    public function __construct(
        public readonly ?int $quota = null,
        public readonly ?int $window = null,
        public readonly ?int $remaining = null,
        public readonly ?int $reset = null,
    ) {
    }

    public static function parse(?string $policy, ?string $state): self
    {
        $p = self::policy($policy);
        $s = self::policy($state);

        return new self($p['q'] ?? null, $p['w'] ?? null, $s['r'] ?? null, $s['t'] ?? null);
    }

    /** Whether the answer said how many requests are left and when the window resets. */
    public function known(): bool
    {
        return $this->remaining !== null && $this->reset !== null;
    }

    /** @return array<string, int> */
    private static function policy(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            return [];
        }

        $chosen = null;

        foreach (explode(',', $header) as $item) {
            $parts = array_map('trim', explode(';', $item));
            $values = [];

            foreach (array_slice($parts, 1) as $pair) {
                if (preg_match('~^([a-z]+)=(\d{1,9})$~i', $pair, $m) === 1) {
                    $values[strtolower($m[1])] = (int) $m[2];
                }
            }

            if ($parts[0] === 'default') {
                return $values;
            }

            $chosen ??= $values;
        }

        return $chosen ?? [];
    }
}
