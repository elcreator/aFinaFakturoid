<?php

// SPDX-License-Identifier: GPL-3.0-or-later

// A stub of a second invoicing package, for the tests of one shop with two of them.

/** A stub of another invoicing package, with answers a test can change; `issued` are the orders it invoiced. */
final class FakturoidOtherIssuer implements \Elcreator\aFina\Documents\Issuers\DocumentIssuer
{
    public ?\Elcreator\aFina\Documents\Issuers\IssuerAnswer $answer = null;
    /** @var array<string, \Elcreator\aFina\Documents\Issuers\IssuerHolding> by order id */
    public array $holdings = [];
    /** @var list<string> */
    public array $issued = [];

    public function provider(): string
    {
        return 'zoho';
    }

    public function label(): string
    {
        return 'Zoho Books';
    }

    public function issuesIn(string $environment): bool
    {
        return true;
    }

    public function accepts(\Elcreator\aFina\Commerce\OrderSnapshot $order): \Elcreator\aFina\Documents\Issuers\IssuerAnswer
    {
        return $this->answer ?? \Elcreator\aFina\Documents\Issuers\IssuerAnswer::yes();
    }

    public function holds(\Elcreator\aFina\Documents\Issuers\OrderIdentity $order): ?\Elcreator\aFina\Documents\Issuers\IssuerHolding
    {
        return $this->holdings[$order->localId] ?? null;
    }
}

/** The payments consumer of that package: it invoices each paid order aFina gives it. */
final class FakturoidOtherSubscriber implements \Elcreator\aFina\Delivery\EventSubscriberInterface
{
    /** @param array<string, mixed> $s fakturoidExport() */
    public function __construct(private array $s, private FakturoidOtherIssuer $issuer)
    {
    }

    public function id(): string
    {
        return 'zoho/payments.v1';
    }

    public function eventTypes(): array
    {
        return ['PaymentCaptured'];
    }

    public function handle(\Elcreator\aFina\Events\IntegrationEvent $event): \Elcreator\aFina\Delivery\DeliveryOutcome
    {
        $id = (string) $event->payload['allocations'][0]['order_local_id'];
        $decision = $this->s['issuers']->claim($this->s['orders']->get($id), 'zoho', 'z-1');

        if (($outcome = $decision->outcome()) !== null) {
            return $outcome;
        }

        $this->issuer->issued[] = $id;
        $this->issuer->holdings[$id] = \Elcreator\aFina\Documents\Issuers\IssuerHolding::document('z-1');

        return \Elcreator\aFina\Delivery\DeliveryOutcome::succeeded(['invoiced' => $id]);
    }
}

/** @param array<string, mixed> $s fakturoidExport() */
function fakturoidSecondIssuer(array $s): FakturoidOtherIssuer
{
    $s['issuerRegistry']->register($issuer = new FakturoidOtherIssuer());

    return $issuer;
}
