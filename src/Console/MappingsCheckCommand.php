<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappingValidator;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Checks every `fakturoid.*` mapping of a connection, locally and (unless --no-remote) against the Fakturoid account.
 * The kernel stores mapping values of a package connection unchecked (KR-5), so this is where broken ones show up.
 */
class MappingsCheckCommand extends Command
{
    protected $signature = 'fakturoid:mappings:check {connection : Connection id or account slug} {--no-remote : Skip the checks against the Fakturoid account}';

    protected $description = 'Check the Fakturoid mappings of a connection; exits with 1 when one is not valid.';

    public function handle(FakturoidConnections $connections, MappingTransfer $transfer, FakturoidMappingValidator $validator): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        $rows = $transfer->check($connection, $this->option('no-remote') ? null : $validator->lookups($connection));
        $invalid = array_values(array_filter($rows, static fn (array $row) => $row['status'] === MappingTransfer::INVALID));

        if ($invalid === []) {
            $this->info(Lang::get('console_mappings_valid', ['count' => count($rows)]));

            return self::SUCCESS;
        }

        $this->table(['Domain', 'Key', 'Problem'], array_map(static fn (array $row) => [$row['domain'], $row['key'], $row['message']], $invalid));
        $this->error(Lang::get('console_mappings_invalid', ['count' => count($invalid)]));

        return self::FAILURE;
    }
}
