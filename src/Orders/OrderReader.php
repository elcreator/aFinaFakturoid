<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Orders;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Reads the order of a delivery through the kernel's order port, never from the event (spec §10.3 step 1, §26.2),
 * and refuses what must not be invoiced: a deleted or cancelled order (`orders.cancelled_statuses`, the shop's own
 * codes) or one of another environment than the connection.
 */
final class OrderReader
{
    /** @param \Closure(): ?OrderProviderInterface $port the bound order port, null without an order source */
    public function __construct(private readonly \Closure $port, private readonly Settings $settings)
    {
    }

    /**
     * The order as the port gives it, unchecked (for routing before the connection is known).
     *
     * @throws OrderRefused ORDER_SOURCE_MISSING, ORDER_NOT_FOUND
     */
    public function snapshot(string $localId): OrderSnapshot
    {
        $port = ($this->port)() ?? throw new OrderRefused(OrderRefused::ORDER_SOURCE_MISSING, 'No order source is bound to the aFina order port; the order cannot be read.');

        try {
            return $port->get($localId);
        } catch (NotFoundException) {
            throw new OrderRefused(OrderRefused::ORDER_NOT_FOUND, "The order source does not know order {$localId}.");
        }
    }

    /** @throws OrderRefused */
    public function read(Connection $connection, string $localId): OrderSnapshot
    {
        $order = $this->snapshot($localId);

        if ($order->deleted) {
            throw new OrderRefused(OrderRefused::ORDER_DELETED, "Order {$localId} is deleted in the shop; no invoice is issued.");
        }

        if ($this->cancelled($connection, $order)) {
            throw new OrderRefused(OrderRefused::ORDER_CANCELLED, "Order {$localId} has a cancelled status ({$order->status}); no invoice is issued.");
        }

        if ($order->environment !== $connection->environment()) {
            throw new OrderRefused(OrderRefused::ORDER_ENVIRONMENT_MISMATCH, "Order {$localId} is a {$order->environment} order and the Fakturoid connection is {$connection->environment()}.");
        }

        return $order;
    }

    /**
     * Whether the order, read afresh, is still the cancelled order the delivery was about: of the event's source, ours
     * (ours()), cancelled and not deleted. Asked right before a cancellation writes.
     */
    public function stillCancelled(Connection $connection, string $localId, string $source): bool
    {
        try {
            $order = $this->snapshot($localId);
        } catch (OrderRefused) {
            return false;
        }

        return $order->source === $source && $this->ours($connection, $order) && !$order->deleted && $this->cancelled($connection, $order);
    }

    /** Whether the connection may act on the order: of its environment and of the shop `orders.commerce_source` names. */
    public function ours(Connection $connection, OrderSnapshot $order): bool
    {
        return $order->environment === $connection->environment() && $this->ourSource($connection, $order->source);
    }

    /** Whether `orders.commerce_source` allows the order source; unset allows every one. */
    public function ourSource(Connection $connection, string $source): bool
    {
        $configured = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        return $configured === '' || $configured === $source;
    }

    /** Whether the order's status is one of the connection's `invoice.supply_statuses`, compared as text. */
    public function supplied(Connection $connection, OrderSnapshot $order): bool
    {
        return self::listed((array) $this->settings->get($connection, 'invoice.supply_statuses', []), $order->status);
    }

    /** @return list<int> `orders.cancelled_statuses` as the order's own status codes; what cannot be one is left out */
    public function cancelledStatuses(Connection $connection): array
    {
        $codes = array_map(static fn ($c) => is_scalar($c) ? trim((string) $c) : '', (array) $this->settings->get($connection, 'orders.cancelled_statuses', []));

        return array_values(array_unique(array_map('intval', array_filter($codes, static fn (string $c) => (string) (int) $c === $c))));
    }

    private function cancelled(Connection $connection, OrderSnapshot $order): bool
    {
        return in_array($order->status, $this->cancelledStatuses($connection), true);
    }

    /** @param array<array-key, mixed> $codes */
    private static function listed(array $codes, int $status): bool
    {
        return in_array((string) $status, array_map(static fn ($c) => is_scalar($c) ? trim((string) $c) : '', $codes), true);
    }
}
