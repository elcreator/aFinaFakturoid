<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Account;

use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Tax\AccountFacts;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * The account snapshot of a connection (spec §5.4): what the package reads from `account.json`,
 * `bank_accounts.json` and `number_formats/invoices.json`, so deliveries need not ask again.
 *
 * - The slowly changing part is the undeclared setting `account`. The kernel keeps it on every owner save and on
 *   config sync. It is written under the connection's row lock with the status and config key read there, and only
 *   when it changed: each write raises `config_revision`, which makes a settings form opened before it conflict.
 * - The hourly part (`api_calls_used`, the refresh time) lives in `fakturoid_quota`, which QuotaBudget owns.
 * - Only what the package needs is kept: no account name, company id, IBAN, address or email (`config` is shown
 *   in the manager).
 */
final class AccountSnapshots
{
    public const SETTING = 'account';

    /** account.json fields kept (A.9, A.27). */
    public const ACCOUNT_FIELDS = ['plan', 'api_calls_limit', 'vat_mode', 'currency', 'country', 'vat_price_mode', 'invoice_language', 'invoice_proforma', 'send_thank_you_email'];

    public function __construct(private readonly ConnectionRepository $connections, private readonly QuotaBudget $quota)
    {
    }

    /** @return array<string, mixed>|null the stored snapshot, null before the first refresh */
    public static function stored(Connection $connection): ?array
    {
        $account = $connection->config()[self::SETTING] ?? null;

        return is_array($account) ? $account : null;
    }

    /**
     * Reads the account, its bank accounts and number formats, stores the snapshot and Fakturoid's request count.
     *
     * @return array<string, mixed> the account.json answer as received (for the caller's message; not stored whole)
     */
    public function refresh(Connection $connection, FakturoidClient $client): array
    {
        $account = $client->get('account.json')->data;
        $banks = $client->get('bank_accounts.json')->data;
        $formats = $client->get('number_formats/invoices.json')->data;

        $snapshot = self::pick($account, self::ACCOUNT_FIELDS) + [
            'bank_accounts' => array_map(static fn (array $b) => [
                'id' => self::int($b['id'] ?? null),
                'currency' => is_string($b['currency'] ?? null) ? $b['currency'] : null,
                'pairing' => (bool) ($b['pairing'] ?? false),
                'default' => (bool) ($b['default'] ?? false),
            ], self::rows($banks)),
            'number_formats' => array_map(static fn (array $f) => [
                'id' => self::int($f['id'] ?? null),
                'format' => is_string($f['format'] ?? null) ? $f['format'] : null,
                'default' => (bool) ($f['default'] ?? false),
            ], self::rows($formats)),
        ];

        $this->finish($connection, $snapshot, $account);

        return $account;
    }

    /** The hourly refresh: `account.json` only; bank accounts and number formats stay as stored. */
    public function refreshAccount(Connection $connection, FakturoidClient $client): void
    {
        $account = $client->get('account.json')->data;
        $stored = self::stored($connection) ?? [];
        $snapshot = self::pick($account, self::ACCOUNT_FIELDS) + array_intersect_key($stored, ['bank_accounts' => 1, 'number_formats' => 1]);

        $this->finish($connection, $snapshot, $account);
    }

    /**
     * The stored snapshot with the month's request count and the time of the last refresh.
     *
     * @return array<string, mixed>|null
     */
    public function view(Connection $connection): ?array
    {
        $stored = self::stored($connection);

        if ($stored === null) {
            return null;
        }

        return $stored + [
            'api_calls_used' => $this->quota->used($connection),
            'synced_at' => $this->quota->syncedAt($connection)?->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** The plan key: the `plan` setting, or `auto` read from the snapshot (Plans::resolve). */
    public static function plan(Connection $connection): ?string
    {
        return Plans::resolve($connection->config()['plan'] ?? 'auto', self::stored($connection));
    }

    /** The VAT status as Fakturoid names it: the `vat_payer` setting, or `auto` read from `vat_mode` (A.27). */
    public static function vatMode(Connection $connection): ?string
    {
        $stored = self::stored($connection)['vat_mode'] ?? null;

        return match ($connection->config()['vat_payer'] ?? 'auto') {
            'yes' => AccountFacts::VAT_PAYER,
            'no' => AccountFacts::NON_VAT_PAYER,
            'identified' => AccountFacts::IDENTIFIED_PERSON,
            default => is_string($stored) ? $stored : null,
        };
    }

    /** Whether the merchant charges VAT; an identified person does not. */
    public static function vatPayer(Connection $connection): ?bool
    {
        $mode = self::vatMode($connection);

        return $mode === null ? null : $mode === AccountFacts::VAT_PAYER;
    }

    /** @param array<string, mixed> $snapshot */
    private function finish(Connection $connection, array $snapshot, array $account): void
    {
        $this->store($connection, $snapshot);

        $current = $this->connections->get($connection->id());

        if (is_numeric($account['api_calls_used'] ?? null)) {
            $this->quota->sync($current, (int) $account['api_calls_used'], $this->quota->limit($current));
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function store(Connection $connection, array $snapshot): void
    {
        $this->connections->withLock($connection->id(), function (Connection $current) use ($snapshot): void {
            if (self::stored($current) === $snapshot) {
                return;
            }

            $this->connections->upsert(new ConnectionChange(
                $current->provider(),
                $current->type(),
                $current->environment(),
                $current->accountKey(),
                $current->status(),
                array_replace($current->config(), [self::SETTING => $snapshot]),
                $current->configRevision(),
                $current->configKey(),
            ));
        });
    }

    /** @return array<string, mixed> */
    private static function pick(array $data, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            $value = $data[$field] ?? null;
            $out[$field] = is_scalar($value) ? $value : null;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $data): array
    {
        return is_array($data) && array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
