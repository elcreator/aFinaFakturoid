<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;

/** `afinafakturoid/<connection>/orders.v1`: order changes of one connection under `on_status` (InvoiceDelivery::order). */
final class OrdersSubscriber implements EventSubscriberInterface
{
    public const TYPES = ['OrderCreated', 'OrderUpdated'];

    /** @param \Closure(): InvoiceDelivery $delivery built on first use, not at registration */
    public function __construct(private readonly string $connectionId, private readonly \Closure $delivery)
    {
    }

    public static function consumerId(string $connectionId): string
    {
        return 'afinafakturoid/' . $connectionId . '/orders.v1';
    }

    public function id(): string
    {
        return self::consumerId($this->connectionId);
    }

    public function eventTypes(): array
    {
        return self::TYPES;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return ($this->delivery)()->order($this->connectionId, $event);
    }
}
