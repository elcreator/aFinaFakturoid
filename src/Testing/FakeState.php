<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/**
 * Everything the fake remembers, as plain arrays so the HTTP mode can keep it in a JSON file between requests.
 */
final class FakeState
{
    /** @var array<string, array{secret: string, redirect_uri?: ?string}> OAuth apps by client_id */
    public array $clients = [];

    /** @var array<string, array{client_id: string, expires_at: int}> access tokens */
    public array $tokens = [];

    /** @var array<string, array{client_id: string, redirect_uri: string, expires_at: int}> unused authorization codes */
    public array $codes = [];

    /** @var array<string, array{client_id: string}> refresh tokens that are not revoked */
    public array $grants = [];

    /** @var array<string, mixed> the user of the credentials (user.json without `accounts`) */
    public array $user = [];

    /**
     * Per account slug: `account`, `bank_accounts`, `number_formats`, `subjects`, `invoices` (with their
     * `payments`), `numbers`, `api_calls_used`, the fake's `subject_limit`, `webhooks` and `events`.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $accounts = [];

    /** Per-window limit: `q` requests per `w` seconds, the window's start and count so far. */
    public array $rate = ['q' => 400, 'w' => 60, 'started' => null, 'count' => 0];

    /** Named switches for unverified API behaviour (docs/fakturoid-api-notes.md). */
    public array $switches = [];

    /** @var list<array{fault: array, method: string, path: string, remaining: int}> */
    public array $faults = [];

    /** @var list<array<string, mixed>> */
    public array $journal = [];

    /** @var list<array<string, mixed>> webhook deliveries not yet sent (FakeWebhooks) */
    public array $deliveries = [];

    public int $sequence = 0;

    /** ISO time the clock is frozen at, or null for the real time plus `$offset`. */
    public ?string $frozenAt = null;

    public int $offset = 0;

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        $state = new self();

        foreach (get_object_vars($state) as $name => $default) {
            if (array_key_exists($name, $data)) {
                $state->{$name} = $data[$name];
            }
        }

        return $state;
    }
}
