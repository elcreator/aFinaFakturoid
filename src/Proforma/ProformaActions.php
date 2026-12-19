<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Psr\Log\LoggerInterface;

/**
 * Issuing a proforma by hand (spec §11.2 `manual`, §23: `afina_manage`), free of eMCP and the manager, so the console
 * command, the MCP tool `fakturoid.proforma.issue` and the manager button (FK11) share it. The caller checks the
 * permission and decides whether a reason is required; a missing one is logged as null. The actor (`console`,
 * `manager:<id>`, `mcp:<id>`) is recorded in the log and on the intent. The order goes to its routed connection, or to the connection whose proforma of it may already
 * exist: that one is looked up first, even for an order the shop no longer offers or knows. A review is raised before it is
 * thrown.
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
        private readonly IssueIntents $intents,
        private readonly ?LoggerInterface $logger = null,
        private readonly OrderClaims $claims = new OrderClaims(),
    ) {
    }

    /**
     * @return array<string, mixed> the receipt of ProformaExporter::issue() and the connection id
     * @throws \InvalidArgumentException without an actor
     * @throws FakturoidException a refusal with its code and remedy (NotOurOrder: another service's order); a ReviewRequired is recorded first
     */
    public function issue(string $orderLocalId, ?string $reason, string $actor): array
    {
        $reason = trim((string) $reason) ?: null;
        $actor = trim($actor);

        if ($actor === '' || strlen($actor) > 64) {
            throw new \InvalidArgumentException('Issuing a proforma by hand needs an actor id of 1 to 64 bytes.');
        }

        $connection = null;

        try {
            try {
                $snapshot = $this->orders->snapshot($orderLocalId);
            } catch (OrderRefused $e) {
                return $this->gone($orderLocalId, $e, $actor, $reason, $connection);
            }

            $pending = $this->exporter->findRecoverable($snapshot->localId, $snapshot->source);
            // A proforma that may exist decides the connection; routing, which reads the order now, does not.
            try {
                $connection = $this->connections->get($pending?->connectionId ?? $this->router->route($snapshot)->connectionId);
            } catch (WaitingFor|OrderRefused $e) {
                throw $this->claims->expected($snapshot) ?? $e;
            }

            $client = $this->clients->forConnection($connection);
            $this->logger?->info('aFinaFakturoid: proforma issued by hand', ['order' => $orderLocalId, 'connection' => $connection->id(), 'actor' => $actor, 'reason' => $reason]);

            // Started under the source the order moved from: looked up and held, never issued again.
            if ($pending !== null && $pending->orderSource !== $snapshot->source
                && ($receipt = $this->exporter->recoverGone($connection, $pending->orderSource, $orderLocalId, $client, ProformaExporter::SOURCE_CHANGED)) !== null) {
                return $receipt + ['connection_id' => $connection->id()];
            }

            try {
                $order = $this->orders->read($connection, $orderLocalId);
            } catch (OrderRefused $e) {
                $receipt = $pending === null ? null : $this->exporter->recoverPending($connection, $snapshot, $client, $e->errorCode);

                if ($receipt === null) {
                    throw $e;
                }

                return $receipt + ['connection_id' => $connection->id()];
            }

            return $this->exporter->issue($connection, $order, $client, ProformaExporter::MANUAL, $actor) + ['connection_id' => $connection->id()];
        } catch (ReviewRequired $e) {
            if ($connection instanceof Connection) {
                $e->reviewId = $this->reviews->raiseFor($e, $connection)->id;
            }

            throw $e;
        }
    }

    /**
     * An order the shop no longer knows: only a proforma of it that may exist is looked up, from its intent. With none
     * the refusal stands; intents of several shops' orders of that id are PROFORMA_AMBIGUOUS.
     *
     * @return array<string, mixed>
     */
    private function gone(string $orderLocalId, OrderRefused $refusal, string $actor, ?string $reason, ?Connection &$connection): array
    {
        $intent = $this->exporter->findRecoverable($orderLocalId) ?? throw $refusal;
        $connection = $this->connections->get($intent->connectionId);
        $this->logger?->info('aFinaFakturoid: proforma issued by hand', ['order' => $orderLocalId, 'connection' => $connection->id(), 'actor' => $actor, 'reason' => $reason]);

        return ($this->exporter->recoverGone($connection, $intent->orderSource, $orderLocalId, $this->clients->forConnection($connection), $refusal->errorCode)
            ?? throw $refusal) + ['connection_id' => $connection->id()];
    }
}
