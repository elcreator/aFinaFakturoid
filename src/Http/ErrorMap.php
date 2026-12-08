<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;

/**
 * A Fakturoid error answer → the package's error (spec §20.1, A.31). Both body formats are read:
 * `{"errors": {"field": ["message"]}}` and `{"error": "code", "error_description": "text"}`.
 * An answer this map does not know is Transient, never permanent, so a misread answer never buries a delivery.
 */
final class ErrorMap
{
    /**
     * Fakturoid's 403 `error` values → the package's codes (spec §20.2). Only `upgrade_required` and
     * `document_locked` come from the card; the others are the fake's assumption (docs/fakturoid-api-notes.md).
     */
    public const POLICIES = [
        'upgrade_required' => 'PLAN_UPGRADE_REQUIRED',
        'document_locked' => 'DOCUMENT_LOCKED',
        'already_paid' => 'ALREADY_PAID',
        'subject_limit_reached' => 'PLAN_SUBJECT_LIMIT',
        'bank_account_missing' => 'BANK_ACCOUNT_MISSING',
    ];

    /** Used for a 429 without a readable reset time. */
    public const DEFAULT_RETRY_SECONDS = 60;

    /** @param list<string> $secrets */
    public function failure(int $status, string $body, RateLimitHeaders $rate, array $secrets = []): FakturoidException
    {
        $parsed = self::parse($body);
        $detail = self::detail($parsed);
        $suffix = $detail !== '' ? ": {$detail}" : '';

        return match (true) {
            $status === 400, $status === 415 => new ClientError($status, "Fakturoid refused the request (HTTP {$status}){$suffix}.", $secrets),
            $status === 401 => new AuthFailed("Fakturoid refused the access token (HTTP 401){$suffix}.", 401, $secrets),
            $status === 402 => new AccountBlocked("The Fakturoid account is blocked (HTTP 402){$suffix}.", $secrets),
            $status === 403 => $this->policy($parsed, $suffix, $secrets),
            $status === 404 => new NotFound("Fakturoid does not know the record (HTTP 404){$suffix}.", $secrets),
            $status === 422 => new ValidationFailed($parsed['errors'], "Fakturoid refused the data (HTTP 422){$suffix}.", $secrets),
            $status === 429 => new RateLimited(
                max(1, $rate->reset ?? $rate->window ?? self::DEFAULT_RETRY_SECONDS),
                "Fakturoid's request limit is reached (HTTP 429).",
            ),
            $status === 503 => new Transient(Transient::MAINTENANCE, "Fakturoid is unavailable (HTTP 503){$suffix}.", 503, true, $secrets),
            $status >= 500 => new Transient(Transient::SERVER, "Fakturoid failed (HTTP {$status}){$suffix}.", $status, true, $secrets),
            default => new Transient(Transient::UNKNOWN, "Fakturoid answered with an error the package does not know (HTTP {$status}){$suffix}.", $status, true, $secrets),
        };
    }

    /**
     * @return array{errors: array<string, list<string>>, error: ?string, description: ?string}
     */
    public static function parse(string $body): array
    {
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        $errors = [];

        foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $field => $messages) {
            $field = substr((string) preg_replace('~[^A-Za-z0-9_.\[\]]~', '', (string) $field), 0, 64);
            $list = array_values(array_filter(array_map(
                static fn ($m) => is_scalar($m) ? mb_substr((string) $m, 0, 200) : null,
                is_array($messages) ? $messages : [$messages],
            ), static fn ($m) => $m !== null && $m !== ''));

            if ($field !== '') {
                $errors[$field] = array_slice($list, 0, 5);
            }
        }

        $error = is_string($data['error'] ?? null) && preg_match('~^[a-z0-9_]{1,64}$~i', $data['error']) === 1 ? strtolower($data['error']) : null;
        $description = is_string($data['error_description'] ?? null) ? mb_substr($data['error_description'], 0, 200) : null;

        return ['errors' => array_slice($errors, 0, 20, true), 'error' => $error, 'description' => $description];
    }

    /** @param list<string> $secrets */
    private function policy(array $parsed, string $suffix, array $secrets): PolicyRefused
    {
        $policy = $parsed['error'] ?? 'forbidden';

        return new PolicyRefused(self::POLICIES[$policy] ?? 'POLICY_REFUSED', $policy, "Fakturoid refused the request (HTTP 403){$suffix}.", $secrets);
    }

    /** `code: description` or `field: message; field: message`, short. */
    private static function detail(array $parsed): string
    {
        $parts = [];

        if ($parsed['error'] !== null) {
            $parts[] = $parsed['error'] . ($parsed['description'] !== null ? ' (' . $parsed['description'] . ')' : '');
        }

        foreach ($parsed['errors'] as $field => $messages) {
            $parts[] = $field . ': ' . implode(', ', $messages);
        }

        return mb_substr(implode('; ', $parts), 0, 400);
    }
}
