<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The hourly pass over advances (spec §11.5): deadline alerts of tax documents, tax documents and held captures
 * tried again (AdvanceDeadlines).
 */
class AdvancesCommand extends Command
{
    protected $signature = 'fakturoid:advances';

    protected $description = 'Check the tax document deadlines of Fakturoid proforma payments and retry what waits.';

    public function handle(AdvanceDeadlines $deadlines): int
    {
        $this->line(Lang::get('console_advances_done', $deadlines->run()));

        return self::SUCCESS;
    }
}
