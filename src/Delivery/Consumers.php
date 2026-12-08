<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Contracts\Config\Repository;

/**
 * Registers the consumers of every Fakturoid connection that is not disabled, in every process, with the
 * connection's environment (aFina delivers a test event to test consumers only):
 *
 * - `payments.v1` always;
 * - `orders.v1` only where `invoice.trigger` is `on_status` or proformas are issued `on_order` (with K45).
 *
 * A connection that is not usable yet keeps its events: the delivery waits (inactive) until it is fixed. Each
 * consumer gets the allowlist of spec §26.2 unless the site configured a policy for its id.
 */
final class Consumers
{
    public const PAYMENTS_ALLOW = [
        // Whole, so an empty list (a payment of no order) stays in the view; its members name no person.
        '/allocations', '/amount_minor', '/currency',
        '/ledger_kind', '/method_code', '/provider', '/provider_ref', '/fact_id', '/captured_at', '/payment_id', '/environment',
    ];
    public const ORDERS_ALLOW = ['/status', '/payment_status', '/environment', '/deleted'];

    /** @param \Closure(): InvoiceDelivery $delivery */
    public function __construct(private readonly Settings $settings, private readonly \Closure $delivery)
    {
    }

    /**
     * @param list<Connection> $connections the package's connections
     * @return list<string> the consumer ids registered
     */
    public function register(SubscriptionRegistry $registry, Repository $config, array $connections): array
    {
        $ids = [];

        foreach ($connections as $connection) {
            if ($connection->status() === 'disabled') {
                continue;
            }

            $payments = new PaymentsSubscriber($connection->id(), $this->delivery);
            self::allow($config, $payments->id(), self::PAYMENTS_ALLOW);
            $registry->register($payments, $connection->id(), $connection->environment());
            $ids[] = $payments->id();

            if ((string) $this->settings->get($connection, 'invoice.trigger', InvoiceExporter::ON_PAYMENT) === InvoiceExporter::ON_STATUS
                || ProformaTrigger::automatic($connection, $this->settings)) {
                $orders = new OrdersSubscriber($connection->id(), $this->delivery);
                self::allow($config, $orders->id(), self::ORDERS_ALLOW);
                $registry->register($orders, $connection->id(), $connection->environment());
                $ids[] = $orders->id();
            }
        }

        return $ids;
    }

    /**
     * Installs the allowlist for the consumer unless the site has one. The whole map is written: consumer ids hold
     * slashes and dots, which config keys would split.
     *
     * @param list<string> $allow
     */
    private static function allow(Repository $config, string $consumerId, array $allow): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$consumerId])) {
            $recipients[$consumerId] = ['mode' => Minimiser::ALLOWLIST, 'allow' => $allow, 'mask' => []];
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }
    }
}
