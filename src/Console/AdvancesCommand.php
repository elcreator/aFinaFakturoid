<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Refunds\RefundDeadlines;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The hourly pass over advances (spec §11.5): deadline alerts of tax documents, tax documents and held captures
 * tried again (AdvanceDeadlines). With `--issue-late`, the operator's action on one overdue tax document instead: it
 * is issued once although its deadline has passed (LB-CZ-VAT-28-8, LB-SK-VAT-73-1B). The same pass alerts on refunds
 * whose correction is due (RefundDeadlines).
 */
class AdvancesCommand extends Command
{
    protected $signature = 'fakturoid:advances'
        . ' {--issue-late= : Fakturoid payment id whose overdue tax document is issued now, once}'
        . ' {--connection= : Connection id, when the payment id is known in several}'
        . ' {--reason= : Why it is issued late (closes the overdue review)}';

    protected $description = 'Check the tax document deadlines of Fakturoid proforma payments and retry what waits.';

    public function handle(AdvanceDeadlines $deadlines, ?RefundDeadlines $refunds = null): int
    {
        $payment = trim((string) $this->option('issue-late'));

        if ($payment === '') {
            $this->line(Lang::get('console_advances_done', $deadlines->run()));

            if ($refunds !== null) {
                $this->line(Lang::get('console_refunds_done', $refunds->run()));
            }

            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));

        if (preg_match('~^[1-9]\d*$~', $payment) !== 1 || $reason === '') {
            $this->error(Lang::get('console_advances_late_options'));

            return self::FAILURE;
        }

        $connection = trim((string) $this->option('connection'));
        $result = $deadlines->issueLate((int) $payment, $connection === '' ? null : $connection, 'console', $reason);

        if (isset($result['error'])) {
            $this->error(Lang::get('console_advances_late_refused', ['reason' => $result['error']]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_advances_late_queued', ['payment' => $payment]));

        return self::SUCCESS;
    }
}
