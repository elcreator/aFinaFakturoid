<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Advances\RemovedImports;
use Elcreator\aFinaFakturoid\Refunds\RefundDeadlines;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Times;
use Illuminate\Console\Command;

/**
 * The hourly pass over advances (spec §11.5): deadline alerts of tax documents, tax documents and held captures
 * tried again (AdvanceDeadlines). With `--issue-late`, the operator's action on one overdue tax document instead: it
 * is issued once although its deadline has passed (LB-CZ-VAT-28-8, LB-SK-VAT-73-1B). The same pass alerts on refunds
 * whose correction is due (RefundDeadlines), then hands payments removed before aFina's ledger could import them to it
 * (RemovedImports).
 */
class AdvancesCommand extends Command
{
    protected $signature = 'fakturoid:advances'
        . ' {--issue-late= : Fakturoid payment id whose overdue tax document is issued now, once}'
        . ' {--connection= : Connection id, when the payment id is known in several}'
        . ' {--reason= : Why it is issued late (closes the overdue review), or why the refund is resolved}'
        . ' {--unlinked-refunds : List refunds under review linked to no review item (from before their link)}'
        . ' {--resolve-refund= : Refund row id (subject fakturoid_refund:<id>) under review without an item, resolved by hand}';

    /** Refused imports named per run; the rest is counted. */
    public const REFUSED_SHOWN = 20;

    protected $description = 'Check the tax document deadlines of Fakturoid proforma payments and retry what waits.';

    public function handle(AdvanceDeadlines $deadlines, RefundDeadlines $refunds, ?RemovedImports $removed = null): int
    {
        if ($this->option('unlinked-refunds')) {
            foreach ($refunds->unlinked() as $row) {
                $this->line(Lang::get('console_refund_unlinked', ['id' => $row->id, 'order' => $row->order_local_id, 'code' => $row->review_code ?? '-',
                    'amount' => $row->amount_minor, 'currency' => $row->currency, 'day' => substr((string) $row->refunded_on, 0, 10),
                    'items' => implode(', ', $refunds->candidates($row)) ?: '-']));
            }

            return self::SUCCESS;
        }

        $resolve = trim((string) $this->option('resolve-refund'));

        if ($resolve !== '') {
            $reason = trim((string) $this->option('reason'));

            if (preg_match('~^[1-9]\d*$~', $resolve) !== 1 || $reason === '') {
                $this->error(Lang::get('console_refund_resolve_options'));

                return self::FAILURE;
            }

            $error = $refunds->resolveUnlinked((int) $resolve, mb_substr($reason, 0, 191), 'console');

            if ($error === 'already_resolved') {
                $row = $refunds->row((int) $resolve);
                $this->error(Lang::get('console_refund_resolve_taken', ['id' => $resolve, 'by' => $row?->resolved_by ?? '-', 'at' => $row === null ? '-' : Times::text(RefundLog::resolvedAt($row), $row->resolved_zone ?? null),
                    'reason' => $row?->resolution_reason ?? '-']));

                return self::FAILURE;
            }

            if ($error !== null) {
                $this->error(Lang::get('console_refund_resolve_refused', ['reason' => $error]));

                return self::FAILURE;
            }

            $this->info(Lang::get('console_refund_resolved', ['id' => $resolve]));

            return self::SUCCESS;
        }

        $payment = trim((string) $this->option('issue-late'));

        if ($payment === '') {
            $this->line(Lang::get('console_advances_done', $deadlines->run()));
            $this->line(Lang::get('console_refunds_done', $refunds->run()));
            // Last: a failure of it must not keep the alerts above from running.
            $refused = 0;
            $imported = [];

            try {
                $imported = $removed?->run(refused: function (string $connection, int $payment, string $code) use (&$refused): void {
                    if (++$refused <= self::REFUSED_SHOWN) {
                        $this->line(Lang::get('console_advances_removed_refused', ['connection' => $connection, 'payment' => $payment, 'code' => $code]));
                    }
                }) ?? [];
            } finally {
                // Also when the run failed on another row.
                if ($refused > self::REFUSED_SHOWN) {
                    $this->line(Lang::get('console_advances_removed_more', ['shown' => self::REFUSED_SHOWN, 'more' => $refused - self::REFUSED_SHOWN]));
                }
            }

            if (array_filter($imported) !== []) {
                $this->line(Lang::get('console_advances_removed', $imported));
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
