<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappingValidator;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Imports a `fakturoid:mappings:export` file into a connection. Every row is checked first (and against the
 * Fakturoid account unless --no-remote); one invalid row and nothing is written. Rows managed by config or hosting
 * are left as they are and reported.
 */
class MappingsImportCommand extends Command
{
    protected $signature = 'fakturoid:mappings:import {connection : Connection id or account slug} {file : An export file} {--dry-run : Check and report, write nothing} {--no-remote : Skip the checks against the Fakturoid account}';

    protected $description = 'Import Fakturoid mappings into a connection from an export file.';

    public function handle(FakturoidConnections $connections, MappingTransfer $transfer, FakturoidMappingValidator $validator): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        $file = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        try {
            $plan = $transfer->plan($connection, is_array($file) ? $file : [], $this->option('no-remote') ? null : $validator->lookups($connection));
        } catch (\InvalidArgumentException) {
            $this->error(Lang::get('console_mappings_file'));

            return self::FAILURE;
        }

        $this->table(['Domain', 'Key', 'Status', 'Message'], array_map(static fn (array $row) => [$row['domain'], $row['key'], $row['status'], $row['message']], $plan));
        $invalid = count(array_filter($plan, static fn (array $row) => $row['status'] === MappingTransfer::INVALID));
        $conflicts = count(array_filter($plan, static fn (array $row) => $row['status'] === MappingTransfer::CONFLICT));

        if ($invalid > 0) {
            $this->error(Lang::get('console_mappings_invalid', ['count' => $invalid]) . ' ' . Lang::get('console_mappings_import_refused'));

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info(Lang::get('console_mappings_dry_run'));

            return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
        }

        try {
            $written = $transfer->apply($connection, $plan, 'console');
        } catch (MappingException $e) {
            $this->error(Lang::get('console_mappings_changed', ['reason' => $e->getMessage()]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_mappings_written', ['count' => $written]));

        return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
    }
}
