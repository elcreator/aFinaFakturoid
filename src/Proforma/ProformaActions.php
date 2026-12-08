<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Psr\Log\LoggerInterface;

/**
 * Issuing a proforma by hand (spec §11.2 `manual`, §23: `afina_manage`), free of eMCP and the manager, so the console
 * command, the MCP tool `fakturoid.proforma.issue` and the manager button (FK11) share it. The caller checks the
 * permission; this requires a reason and records the actor (`console`, `manager:<id>`, `mcp:<id>`) with it in the log
 * and on the intent. The order goes to its routed connection; a review is raised before it is thrown.
 */
final class ProformaActions
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly Router $router,
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly ProformaExporter $exporter,
        private readonly ReviewQueue $reviews,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array<string, mixed> the receipt of ProformaExporter::issue() and the connection id
     * @throws \InvalidArgumentException without a reason or an actor
     * @throws FakturoidException a refusal with its code and remedy; a ReviewRequired is recorded first
     */
    public function issue(string $orderLocalId, string $reason, string $actor): array
    {
        $reason = trim($reason);
        $actor = trim($actor);

        if ($reason === '' || $actor === '' || strlen($actor) > 64) {
            throw new \InvalidArgumentException('Issuing a proforma by hand needs a reason and an actor id of 1 to 64 bytes.');
        }

        $connection = null;

        try {
            $route = $this->router->route($this->orders->snapshot($orderLocalId));
            $connection = $this->connections->get($route->connectionId);
            $order = $this->orders->read($connection, $orderLocalId);
            $this->logger?->info('aFinaFakturoid: proforma issued by hand', ['order' => $orderLocalId, 'connection' => $connection->id(), 'actor' => $actor, 'reason' => $reason]);

            return $this->exporter->issue($connection, $order, $this->clients->forConnection($connection), ProformaExporter::MANUAL, $actor) + ['connection_id' => $connection->id()];
        } catch (ReviewRequired $e) {
            if ($connection instanceof Connection) {
                $this->reviews->settle($e, $connection);
            }

            throw $e;
        }
    }
}
