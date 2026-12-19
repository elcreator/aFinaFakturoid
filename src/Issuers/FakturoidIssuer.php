<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Issuers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
use Elcreator\aFinaFakturoid\Advances\TaxDocumentJob;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Inbound\DocumentStates;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Routing\RouteFit;
use Elcreator\aFinaFakturoid\Routing\Router;

/**
 * Fakturoid among the shop's invoicing services. Local data only: aFina asks it inside other packages' claims too.
 *
 * - accepts(): `no` when the package's own settings keep such an order out of every connection (`routing.rules`,
 *   `orders.commerce_source`); `unclear` when a setting, a missing connection or a gap in the order leaves that open
 *   (a rule the order may match counts only when it would change the answer);
 *   else `yes`, also for an order whose connection is not usable now or that fits several (its delivery says so).
 *   Fakturoid has no legal duty to issue, so it never answers `required` or `mayBeRequired`.
 * - holds(): an invoice, proforma or tax document of the order that is not cancelled or deleted, or a creation that
 *   may have reached Fakturoid, in any connection of the environment, a disabled one included.
 */
final class FakturoidIssuer implements DocumentIssuer
{
    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly Router $router,
        private readonly OrderReader $orders,
        private readonly OrderReferences $references,
        private readonly IssueIntents $intents,
        private readonly Advances $advances,
        private readonly DocumentStates $states,
        private readonly DocumentQueries $documents,
        private readonly OperationQueries $operations,
    ) {
    }

    public function provider(): string
    {
        return Router::PROVIDER;
    }

    public function label(): string
    {
        return 'Fakturoid';
    }

    public function issuesIn(string $environment): bool
    {
        return array_filter($this->in($environment), static fn (Connection $c) => $c->status() !== 'disabled') !== [];
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        $fit = $this->router->fit($order);
        $answer = $this->answer($fit, $order);

        foreach ($fit->open as $open) {
            if ($this->answer($open, $order)->answer !== $answer->answer) {
                return IssuerAnswer::unclear($open->reason);
            }
        }

        return $answer;
    }

    private function answer(RouteFit $fit, OrderSnapshot $order): IssuerAnswer
    {
        return match (true) {
            $fit->unclear => IssuerAnswer::unclear($fit->reason),
            $fit->connections === [] => IssuerAnswer::no($fit->reason),
            // The consumers of these connections leave the order alone.
            array_filter($fit->connections, fn (Connection $c) => $this->orders->ourSource($c, $order->source)) === [] =>
                IssuerAnswer::no('orders.commerce_source names another shop'),
            default => IssuerAnswer::yes(),
        };
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        if ($order->localType !== 'order') {
            return null;
        }

        /** @var array<string, array<int, true>> $documents Fakturoid ids by connection */
        $documents = [];
        /** @var array<string, array{0: string, 1: bool}> $creations connection and whether the document is known, by operation key */
        $creations = [];
        /** @var array<string, true> $sent the operation keys an intent was sent under */
        $sent = [];

        foreach ($this->in($order->environment) as $connection) {
            $id = $connection->id();
            $invoice = $this->references->externalId($connection, $order->source, $order->localId, OrderReferences::ROLE_INVOICE);
            $proforma = $this->references->externalId($connection, $order->source, $order->localId, OrderReferences::ROLE_PROFORMA);

            foreach (array_filter([$invoice, $proforma]) as $document) {
                $documents[$id][$document] = true;
            }

            // Creates from before the package kept intents are known by their operation only.
            $creations[InvoiceIssuer::invoiceKeyOf($id, $order->source, $order->localId)] = [$id, $invoice !== null];
            $creations[FinalInvoices::operationKeyOf($id, $order->source, $order->localId)] = [$id, $invoice !== null];
            $creations[ProformaExporter::operationKeyOf($id, $order->source, $order->localId)] = [$id, $proforma !== null];
        }

        // Before the package's migrations have run there is nothing of its own to read, and an error would hold back
        // the orders of every other service.
        if ($this->intents->installed()) {
            foreach ($this->intents->createdFor($order->environment, $order->source, $order->localId) as $intent) {
                if ($intent->documentId !== null) {
                    $documents[$intent->connectionId][$intent->documentId] = true;
                }

                if ($intent->mayExist()) {
                    $sent[$intent->operationKey] = true;
                }

                $creations[$intent->operationKey] = [$intent->connectionId, $intent->documentId !== null || ($creations[$intent->operationKey][1] ?? false)];
            }

            foreach ($this->advances->forOrder($order->environment, $order->source, $order->localId) as $row) {
                $id = (string) $row->connection_id;

                if ($row->tax_document_id !== null) {
                    $documents[$id][(int) $row->tax_document_id] = true;
                }

                $creations[TaxDocumentJob::operationKeyOf($id, (int) $row->proforma_id, (int) $row->payment_id)] = [$id, $row->tax_document_id !== null];
            }
        }

        foreach ($documents as $connectionId => $ids) {
            foreach (array_keys($ids) as $id) {
                if ($this->live((string) $connectionId, $order->environment, $id)) {
                    return IssuerHolding::document((string) $connectionId);
                }
            }
        }

        // A creation whose document is known ended with it, and that one is cancelled or deleted.
        $creations = array_filter($creations, static fn (array $c) => !$c[1]);
        $states = $this->operations->states(array_map('strval', array_keys($creations)));

        foreach ($creations as $key => [$connectionId]) {
            $state = $states[$key] ?? null;

            if ($state === OperationState::SUCCEEDED) {
                return IssuerHolding::document($connectionId);
            }

            if (in_array($state, [OperationState::RUNNING, OperationState::UNKNOWN], true) || ($state === null && isset($sent[$key]))) {
                return IssuerHolding::unfinished($connectionId);
            }
        }

        return null;
    }

    private function live(string $connectionId, string $environment, int $documentId): bool
    {
        if (in_array($this->states->find($connectionId, $documentId)['status'] ?? null, ['cancelled', 'removed'], true)) {
            return false;
        }

        return $this->documents->findByExternal(Router::PROVIDER, $connectionId, $environment, (string) $documentId)?->status(DocumentStatus::LIFECYCLE) !== DocumentStatus::CANCELLED;
    }

    /** @return list<Connection> every connection of the environment, a disabled one included */
    private function in(string $environment): array
    {
        return array_values(array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $environment));
    }
}
