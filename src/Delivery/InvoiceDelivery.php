<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * What the two consumers of a connection do with an event (spec §4.1, §4.2, §10.3):
 *
 * - rule 1: an event the package published itself is acknowledged and nothing else;
 * - rule 2: a capture Fakturoid is the provider of (an internal capture of a Fakturoid payment, FK08) issues nothing
 *   and posts nothing back;
 * - the order is read through the order port, never from the event, and only an order of the configured
 *   `orders.commerce_source` (when set) is handled;
 * - a review is raised and the delivery acknowledged; every other error goes through OutcomeMapper.
 */
final class InvoiceDelivery
{
    public const SOURCE = 'afinafakturoid';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly OrderReader $orders,
        private readonly InvoiceExporter $exporter,
        private readonly OutcomeMapper $mapper,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
    ) {
    }

    /** `payments.v1`: a capture issues the invoice (`on_payment`) and is posted as a payment on it. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        try {
            $captures = Capture::fromEvent($event);

            if (($captures[0] ?? null)?->provider === 'fakturoid') {
                return DeliveryOutcome::succeeded(['skipped' => 'fakturoid_capture']);
            }

            if ($captures === []) {
                return DeliveryOutcome::succeeded(['skipped' => 'no_order']);
            }

            $receipts = [];

            foreach ($captures as $capture) {
                $receipts[] = $this->capture($connection, $capture);
            }

            return DeliveryOutcome::succeeded(count($receipts) === 1 ? $receipts[0] : ['orders' => $receipts]);
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /** `orders.v1` (only under `on_status`): an order reaching one of `invoice.supply_statuses` issues its invoice. */
    public function order(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        if ((string) $this->settings->get($connection, 'invoice.trigger', InvoiceExporter::ON_PAYMENT) !== InvoiceExporter::ON_STATUS) {
            return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
        }

        if ($event->source_entity_type !== 'order' || !$this->ourSource($connection, $event->source)) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        try {
            try {
                $order = $this->orders->read($connection, $event->source_entity_id);
            } catch (OrderRefused $e) {
                // Most updates of a cancelled, deleted or unknown order are no invoice trigger at all.
                if (in_array($e->errorCode, [OrderRefused::ORDER_CANCELLED, OrderRefused::ORDER_DELETED, OrderRefused::ORDER_NOT_FOUND], true)) {
                    return DeliveryOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
                }

                throw $e;
            }

            if ($order->source !== $event->source) {
                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            if (!$this->orders->supplied($connection, $order)) {
                return DeliveryOutcome::succeeded(['skipped' => 'status']);
            }

            $triggerAt = Timestamp::parse($event->occurred_at);

            return DeliveryOutcome::succeeded($this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_STATUS, null,
                $triggerAt === null ? null : \DateTimeImmutable::createFromInterface($triggerAt)));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /** @return array<string, mixed> */
    private function capture(Connection $connection, Capture $capture): array
    {
        if (!$this->ourSource($connection, $capture->commerceSource)) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        $order = $this->orders->read($connection, $capture->orderLocalId);

        // The order port takes no source: an order of another shop with the same id is not this order.
        if ($order->source !== $capture->commerceSource) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_PAYMENT, $capture);
    }

    private function ourSource(Connection $connection, string $source): bool
    {
        $configured = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        return $configured === '' || $configured === $source;
    }

    private function fail(Connection $connection, \Throwable $e): DeliveryOutcome
    {
        if ($e instanceof ReviewRequired) {
            return $this->reviews->settle($e, $connection);
        }

        return $this->mapper->map($e, fn (): bool => $this->clients->forConnection($connection)->ping());
    }
}
