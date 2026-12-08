<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/** Prints the `fakturoid.*` mappings of a connection as JSON, for `fakturoid:mappings:import` elsewhere. No secrets. */
class MappingsExportCommand extends Command
{
    protected $signature = 'fakturoid:mappings:export {connection : Connection id or account slug} {--domain=* : Only these domains, e.g. fakturoid.vat_rate}';

    protected $description = 'Export the Fakturoid mappings of a connection as JSON.';

    public function handle(FakturoidConnections $connections, MappingTransfer $transfer): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        $domains = array_values(array_filter((array) $this->option('domain'), 'is_string'));
        $unknown = array_values(array_filter($domains, static fn (string $d) => !MappingDomains::known($d)));

        if ($unknown !== []) {
            $this->error(Lang::get('console_mappings_domain_unknown', ['domains' => implode(', ', $unknown), 'known' => implode(', ', MappingDomains::ALL)]));

            return self::FAILURE;
        }

        $this->line((string) json_encode($transfer->export($connection, $domains === [] ? null : $domains), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
