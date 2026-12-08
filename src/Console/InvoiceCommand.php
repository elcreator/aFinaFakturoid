<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

/**
 * The `manual` trigger (spec §10.1): issues the invoice of one order in its routed connection, records it in K44 and
 * stores its PDF. Safe to run again: an issued invoice is found by its reference or adopted by custom_id.
 */
class InvoiceCommand extends Command
{
    protected $signature = 'fakturoid:invoice {order : Local id of the order} {--reason= : Why the invoice is issued by hand (logged)}';

    protected $description = 'Issue the Fakturoid invoice of an order now (the manual trigger).';

    public function handle(OrderReader $orders, Router $router, ConnectionRepository $connections, FakturoidClients $clients, InvoiceExporter $exporter, ReviewQueue $reviews, Clock $clock): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error(Lang::get('console_invoice_reason'));

            return self::FAILURE;
        }

        $localId = (string) $this->argument('order');
        $connection = null;

        try {
            $route = $router->route($orders->snapshot($localId));
            $connection = $connections->get($route->connectionId);
            $order = $orders->read($connection, $localId);
            $this->log($localId, $connection->id(), $reason);
            $receipt = $exporter->export($connection, $order, $clients->forConnection($connection), InvoiceExporter::MANUAL, null, $clock->now());
        } catch (ReviewRequired $e) {
            $connection !== null && $reviews->settle($e, $connection);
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

    private function log(string $order, string $connectionId, string $reason): void
    {
        $app = Container::getInstance();

        if ($app->bound('log')) {
            $app->make('log')->info('aFinaFakturoid: invoice issued by hand', ['order' => $order, 'connection' => $connectionId, 'reason' => $reason]);
        }
    }
}
