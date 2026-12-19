<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Support\Clock;
use Psr\Log\LoggerInterface;

/**
 * Issuing an invoice by hand (the `manual` trigger, spec §10.1), free of the console and eMCP so `fakturoid:invoice`
 * and the MCP tool `fakturoid.invoice.issue` share it. The caller checks the permission and decides whether a reason
 * is required; a missing one is logged as null. The actor (`console`, `mcp:<id>`) is logged with it. Safe to repeat:
 * an issued invoice is found by its reference or adopted by custom_id.
 */
final class InvoiceActions
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly Router $router,
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly InvoiceExporter $exporter,
        private readonly ReviewQueue $reviews,
        private readonly Clock $clock,
        private readonly ?LoggerInterface $logger = null,
        private readonly OrderClaims $claims = new OrderClaims(),
    ) {
    }

    /**
     * @return array<string, mixed> the receipt of InvoiceExporter::export() and the connection id
     * @throws \InvalidArgumentException without an actor
     * @throws FakturoidException a refusal with its code and remedy (NotOurOrder: another service's order); a ReviewRequired is recorded first
     */
    public function issue(string $orderLocalId, ?string $reason, string $actor): array
    {
        $reason = trim((string) $reason);
        $actor = trim($actor);

        if ($actor === '' || strlen($actor) > 64) {
            throw new \InvalidArgumentException('Issuing an invoice by hand needs an actor id of 1 to 64 bytes.');
        }

        $connection = null;

        try {
            $snapshot = $this->orders->snapshot($orderLocalId);

            try {
                $route = $this->router->route($snapshot);
            } catch (WaitingFor|OrderRefused $e) {
                throw $this->claims->expected($snapshot) ?? $e;
            }

            $connection = $this->connections->get($route->connectionId);
            $order = $this->orders->read($connection, $orderLocalId);
            $this->logger?->info('aFinaFakturoid: invoice issued by hand', ['order' => $orderLocalId, 'connection' => $connection->id(), 'actor' => $actor, 'reason' => $reason === '' ? null : $reason]);

            return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::MANUAL, null, $this->clock->now(), $actor)
                + ['connection_id' => $connection->id()];
        } catch (ReviewRequired $e) {
            if ($connection instanceof Connection) {
                $e->reviewId = $this->reviews->raiseFor($e, $connection)->id;
            }

            throw $e;
        }
    }
}
