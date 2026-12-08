<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Issues the final invoice of one order by hand (spec §11.4, `advance.final_trigger = manual`, or any time): the
 * order's tax-document proforma settled by its tax documents, on the connection of the proforma. The date of taxable
 * supply is required; it is never taken from today (LB-CZ-VAT-DUZP). Safe to run again: an issued final invoice is found by its
 * reference, its custom_id or the tax documents it settles.
 */
class FinalInvoiceCommand extends Command
{
    protected $signature = 'fakturoid:final-invoice {order : Local id of the order} {--reason= : Why it is issued by hand (logged)}'
        . ' {--supplied-on= : The date of taxable supply, YYYY-MM-DD}';

    protected $description = 'Issue the Fakturoid final invoice that settles the tax documents of an order\'s proforma.';

    public function handle(OrderReader $orders, ProformaExporter $proformas, ConnectionRepository $connections, FakturoidClients $clients, FinalInvoices $finals,
        ReviewQueue $reviews): int
    {
        $reason = trim((string) $this->option('reason'));
        $supplied = trim((string) $this->option('supplied-on'));

        if ($reason === '' || $supplied === '') {
            $this->error(Lang::get('console_final_options'));

            return self::FAILURE;
        }

        $connection = null;

        try {
            $id = (string) $this->argument('order');
            $snapshot = $orders->snapshot($id);
            $intent = $proformas->findRecoverable($id, $snapshot->source);

            if ($intent === null) {
                $this->error(Lang::get('console_final_skipped', ['reason' => 'no_proforma']));

                return self::FAILURE;
            }

            $connection = $connections->get($intent->connectionId);
            $receipt = $finals->settle($connection, $orders->read($connection, $id), $clients->forConnection($connection), FinalInvoices::MANUAL, $supplied, 'console');
        } catch (ReviewRequired $e) {
            if ($connection !== null) {
                $reviews->raise($connection->id(), $connection->environment(), $e->errorCode, $e->subjectKey, $e->details);
            }

            $this->error(Lang::get('console_proforma_review', ['code' => $e->errorCode, 'message' => $e->getMessage()]));

            return self::FAILURE;
        } catch (WaitingFor $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        if (isset($receipt['skipped']) && !isset($receipt['invoice_id'])) {
            $this->error(Lang::get('console_final_skipped', ['reason' => $receipt['skipped']]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_final_issued', ['number' => $receipt['number'] ?? '-', 'id' => $receipt['final_invoice_id'] ?? $receipt['invoice_id'],
            'documents' => implode(', ', (array) ($receipt['tax_document_ids'] ?? []))]));

        if (isset($receipt['review'])) {
            $this->warn(Lang::get('console_proforma_review_raised', ['code' => $receipt['review']]));
        }

        return self::SUCCESS;
    }
}
