<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Proforma\ProformaActions;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Issues the proforma of one order by hand (spec §11.2 `manual`) in its routed connection, records it in K44 with its
 * PDF and starts watching it for a payment. Safe to run again: an issued proforma is found by its reference or
 * adopted by custom_id.
 */
class ProformaCommand extends Command
{
    protected $signature = 'fakturoid:proforma {order : Local id of the order} {--reason= : Why the proforma is issued by hand (logged)}';

    protected $description = 'Issue the Fakturoid proforma (payment request) of an order now.';

    public function handle(ProformaActions $actions): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error(Lang::get('console_proforma_reason'));

            return self::FAILURE;
        }

        try {
            $receipt = $actions->issue((string) $this->argument('order'), $reason, 'console');
        } catch (ReviewRequired $e) {
            $this->error(Lang::get('console_proforma_review', ['code' => $e->errorCode, 'message' => $e->getMessage()]));

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        if (isset($receipt['skipped'])) {
            $this->error(Lang::get('console_proforma_skipped', ['reason' => $receipt['skipped']]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_proforma_issued', ['number' => $receipt['number'], 'id' => $receipt['proforma_id'],
            'symbol' => $receipt['variable_symbol'] ?? '-', 'scenario' => $receipt['scenario'] ?? '-', 'document' => $receipt['document_id']]));

        foreach ((array) ($receipt['reviews'] ?? []) as $code) {
            $this->warn(Lang::get('console_proforma_review_raised', ['code' => $code]));
        }

        return self::SUCCESS;
    }
}
