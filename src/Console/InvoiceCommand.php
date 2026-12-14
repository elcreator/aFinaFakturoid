<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Invoice\InvoiceActions;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The `manual` trigger (spec §10.1): issues the invoice of one order in its routed connection, records it in K44 and
 * stores its PDF. Safe to run again: an issued invoice is found by its reference or adopted by custom_id.
 */
class InvoiceCommand extends Command
{
    protected $signature = 'fakturoid:invoice {order : Local id of the order} {--reason= : Why the invoice is issued by hand (logged)}';

    protected $description = 'Issue the Fakturoid invoice of an order now (the manual trigger).';

    public function handle(InvoiceActions $actions): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error(Lang::get('console_invoice_reason'));

            return self::FAILURE;
        }

        try {
            $receipt = $actions->issue((string) $this->argument('order'), $reason, 'console');
        } catch (ReviewRequired $e) {
            $this->error(Lang::get('console_invoice_review', ['code' => $e->errorCode, 'message' => $e->getMessage()]));

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        $this->info(Lang::get('console_invoice_issued', ['number' => $receipt['number'], 'id' => $receipt['invoice_id'], 'document' => $receipt['document_id']]));

        return self::SUCCESS;
    }
}
