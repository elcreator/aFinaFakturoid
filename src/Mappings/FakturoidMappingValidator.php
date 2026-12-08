<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;

/**
 * Checks a mapping value of a Fakturoid connection: locally (MappingDomains), then against the account, read-only:
 * number formats and bank accounts exist (a bank account under `currency:<ISO>` has that currency), an inventory
 * item exists and the plan has inventory.
 *
 * It implements the kernel's MappingValueValidator, but the kernel asks only connector classes for one (KR-5): until
 * it asks a package ConnectionSource too, the package itself runs it on import and in `fakturoid:mappings:check`.
 */
final class FakturoidMappingValidator implements MappingValueValidator
{
    public function __construct(private readonly FakturoidClients $clients)
    {
    }

    public function validateMapping(ConnectionInterface $connection, string $domain, string $siteValue, mixed $serviceValue): MappingCheck
    {
        $current = $this->clients->connections()->get($connection->id());

        return $this->check($current, $domain, $siteValue, $serviceValue, $this->lookups($current));
    }

    /** Lookups through the connection's client, for one run of checks. */
    public function lookups(Connection $connection): AccountLookups
    {
        return new AccountLookups($this->clients->forConnection($connection));
    }

    /** The local rules of the connection: its VAT rates by the account's country. */
    public function domains(Connection $connection): MappingDomains
    {
        return MappingDomains::forConnection($connection, $this->clients->settings());
    }

    /** @param AccountLookups|null $remote null checks locally only */
    public function check(Connection $connection, string $domain, string $key, mixed $value, ?AccountLookups $remote): MappingCheck
    {
        $check = $this->domains($connection)->check($domain, $key, $value);

        if (!$check->ok || $remote === null) {
            return $check;
        }

        $accepted = MappingDomains::accepted($check, $value);
        $remoteCheck = match ($domain) {
            MappingDomains::ITEM => self::item($remote, (int) $accepted['inventory_item_id']),
            MappingDomains::NUMBER_FORMAT => self::inList($remote->numberFormats(), (int) $accepted['number_format_id'], 'mapping_number_format_unknown'),
            MappingDomains::BANK_ACCOUNT => self::bankAccount($remote, (int) $accepted['bank_account_id'], $key),
            default => MappingCheck::valid(),
        };

        return $remoteCheck->ok ? $check : $remoteCheck;
    }

    private static function item(AccountLookups $remote, int $id): MappingCheck
    {
        $item = $remote->inventoryItem($id);

        return match (true) {
            is_string($item) => MappingDomains::invalid('mapping_item_plan', ['id' => $id]),
            $item === false => MappingDomains::invalid('mapping_item_unknown', ['id' => $id]),
            default => MappingCheck::valid(),
        };
    }

    /** @param list<array<string, mixed>> $rows */
    private static function inList(array $rows, int $id, string $message): MappingCheck
    {
        $ids = array_map(static fn (array $row) => (int) ($row['id'] ?? 0), $rows);

        return in_array($id, $ids, true) ? MappingCheck::valid() : MappingDomains::invalid($message, ['id' => $id, 'ids' => implode(', ', $ids) ?: '-']);
    }

    private static function bankAccount(AccountLookups $remote, int $id, string $key): MappingCheck
    {
        $rows = $remote->bankAccounts();
        $found = self::inList($rows, $id, 'mapping_bank_account_unknown');

        if (!$found->ok || !str_starts_with($key, 'currency:')) {
            return $found;
        }

        foreach ($rows as $row) {
            if ((int) ($row['id'] ?? 0) === $id && strtoupper((string) ($row['currency'] ?? '')) !== substr($key, 9)) {
                return MappingDomains::invalid('mapping_bank_account_currency', ['id' => $id, 'currency' => (string) ($row['currency'] ?? '-'), 'expected' => substr($key, 9)]);
            }
        }

        return $found;
    }
}
