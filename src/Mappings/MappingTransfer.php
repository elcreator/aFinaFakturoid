<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connectors\MappingCheckFailed;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Support\Facades\DB;

/**
 * Export, import and check of a connection's `fakturoid.*` mappings (spec §8.2). Mapping values hold no secrets.
 *
 * - export(): every live mapping, through the kernel's pages to the last cursor;
 * - plan(): each row of an export file checked (domain, key, value, and against the account unless remote is off)
 *   and compared with what is stored: create, update, unchanged, conflict (managed by config or hosting) or invalid;
 * - apply(): writes create and update rows in one transaction, only when no row is invalid, with the stored revision;
 * - check(): every stored mapping checked like an imported one.
 */
final class MappingTransfer
{
    public const FORMAT = 'afinafakturoid.mappings';
    public const VERSION = 1;

    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const UNCHANGED = 'unchanged';
    public const CONFLICT = 'conflict';
    public const INVALID = 'invalid';
    public const VALID = 'valid';

    public function __construct(private readonly MappingRepository $mappings, private readonly FakturoidMappingValidator $validator, private readonly int $pageSize = 500)
    {
    }

    /**
     * @param list<string>|null $domains null: every Fakturoid domain
     * @return array{format: string, version: int, environment: string, account_slug: string, mappings: list<array<string, mixed>>}
     */
    public function export(Connection $connection, ?array $domains = null): array
    {
        $rows = [];

        foreach ($this->stored($connection, $domains) as $mapping) {
            $rows[] = ['domain' => $mapping->domain, 'key' => $mapping->sourceKey, 'value' => $mapping->value] + ($mapping->source === '' ? [] : ['source' => $mapping->source]);
        }

        return ['format' => self::FORMAT, 'version' => self::VERSION, 'environment' => $connection->environment(), 'account_slug' => $connection->accountKey(), 'mappings' => $rows];
    }

    /**
     * @param array<string, mixed> $file a decoded export
     * @return list<array{domain: string, key: string, source: string, value: mixed, status: string, message: string, revision: ?int}>
     * @throws \InvalidArgumentException when the file is not an export of this package
     */
    public function plan(Connection $connection, array $file, ?AccountLookups $remote): array
    {
        if (($file['format'] ?? null) !== self::FORMAT || ($file['version'] ?? null) !== self::VERSION || !is_array($file['mappings'] ?? null) || !array_is_list($file['mappings'])) {
            throw new \InvalidArgumentException('Not a mapping export of aFinaFakturoid.');
        }

        $plan = [];
        $seen = [];

        foreach ($file['mappings'] as $i => $row) {
            $domain = is_array($row) && is_string($row['domain'] ?? null) ? $row['domain'] : '';
            $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';
            $source = is_array($row) && is_string($row['source'] ?? null) ? $row['source'] : '';
            $value = is_array($row) ? ($row['value'] ?? null) : null;
            $entry = ['domain' => $domain, 'key' => $key, 'source' => $source, 'value' => $value, 'status' => self::INVALID, 'message' => '', 'revision' => null];

            if (isset($seen["{$domain}\n{$key}\n{$source}"])) {
                $plan[] = ['message' => Lang::get('console_mappings_repeated', ['row' => $i, 'mapping' => "{$domain}:{$key}"])] + $entry;

                continue;
            }

            $seen["{$domain}\n{$key}\n{$source}"] = true;
            [$ok, $accepted, $message] = $this->validate($connection, $domain, $key, $value, $remote);

            if (!$ok) {
                $plan[] = ['message' => $message] + $entry;

                continue;
            }

            $current = $this->mappings->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));
            $entry['value'] = $accepted;
            $entry['revision'] = $current?->revision;
            $entry['status'] = match (true) {
                $current === null => self::CREATE,
                $current->managedBy !== 'local' => self::CONFLICT,
                $current->tombstone => self::CREATE,
                $current->value == $accepted => self::UNCHANGED,
                default => self::UPDATE,
            };
            $entry['message'] = $entry['status'] === self::CONFLICT ? Lang::get('console_mappings_managed', ['by' => $current->managedBy]) : '';
            $plan[] = $entry;
        }

        return $plan;
    }

    /**
     * Writes the plan's create and update rows; nothing at all when a row is invalid or one write fails.
     *
     * @param list<array<string, mixed>> $plan
     * @return int rows written
     * @throws \Elcreator\aFina\Mappings\MappingException when a mapping changed since plan(); nothing is written
     */
    public function apply(Connection $connection, array $plan, string $actorId): int
    {
        if (array_filter($plan, static fn (array $row) => $row['status'] === self::INVALID) !== []) {
            return 0;
        }

        return DB::connection()->transaction(function () use ($connection, $plan, $actorId) {
            $written = 0;

            foreach ($plan as $row) {
                if (!in_array($row['status'], [self::CREATE, self::UPDATE], true)) {
                    continue;
                }

                $this->mappings->put(new MappingChange($row['domain'], $row['key'], $row['value'], $connection->id(), $connection->environment(), $row['source'], $row['revision'],
                    metadata: ['saved_by' => $actorId, 'reason' => 'fakturoid:mappings:import']));
                $written++;
            }

            return $written;
        });
    }

    /** @return list<array{domain: string, key: string, source: string, status: string, message: string}> every stored mapping with its verdict */
    public function check(Connection $connection, ?AccountLookups $remote): array
    {
        $rows = [];

        foreach ($this->stored($connection, null) as $mapping) {
            [$ok, , $message] = $this->validate($connection, $mapping->domain, $mapping->sourceKey, $mapping->value, $remote);
            $rows[] = ['domain' => $mapping->domain, 'key' => $mapping->sourceKey, 'source' => $mapping->source, 'status' => $ok ? self::VALID : self::INVALID, 'message' => $message];
        }

        return $rows;
    }

    /** @return array{0: bool, 1: mixed, 2: string} valid, the value to store, the message */
    private function validate(Connection $connection, string $domain, string $key, mixed $value, ?AccountLookups $remote): array
    {
        try {
            $check = $this->validator->check($connection, $domain, $key, $value, $remote);
        } catch (MappingCheckFailed $e) {
            return [false, $value, Lang::get('console_mappings_unchecked', ['reason' => $e->reason])];
        }

        return [$check->ok, MappingDomains::accepted($check, $value), $check->message];
    }

    /**
     * @param list<string>|null $domains
     * @return \Generator<int, MappingValue>
     */
    private function stored(Connection $connection, ?array $domains): \Generator
    {
        $cursor = null;

        do {
            $page = $this->mappings->page($connection->id(), $connection->environment(), $this->pageSize, $domains ?? MappingDomains::ALL, $cursor);

            yield from $page->items;

            $cursor = $page->nextCursor;
        } while ($cursor !== null);
    }
}
