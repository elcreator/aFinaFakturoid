<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;

/** `afinafakturoid/<connection>/refunds.v1`: the refunds of one connection (InvoiceDelivery::refund, spec §13.1). */
final class RefundsSubscriber implements EventSubscriberInterface
{
    public const TYPES = ['PaymentRefunded'];

    /** @param \Closure(): InvoiceDelivery $delivery built on first use, not at registration */
    public function __construct(private readonly string $connectionId, private readonly \Closure $delivery)
    {
    }

    public static function consumerId(string $connectionId): string
    {
        return 'afinafakturoid/' . $connectionId . '/refunds.v1';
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
        return ($this->delivery)()->refund($this->connectionId, $event);
    }
}
