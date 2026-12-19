<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Issuers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Routing\Router;

/**
 * Asks aFina whether Fakturoid issues the documents of an order (one invoicing service per order). A claim fixes the
 * service for good, so it is made when a trigger has fired, right before the first write for a new document (the
 * buyer's contact included) and before every later attempt; work on documents Fakturoid has already needs none.
 *
 * On an aFina without document issuers every order is Fakturoid's, as before.
 */
final class OrderClaims
{
    /** @param (\Closure(): ?DocumentIssuers)|null $issuers null: an aFina without document issuers */
    public function __construct(private readonly ?\Closure $issuers = null)
    {
    }

    /**
     * @param Connection|null $connection the connection that will issue; null while routing names none
     * @param string|null $actor who issues by hand
     * @throws NotOurOrder the order is another service's, or undecided
     */
    public function claim(OrderSnapshot $order, ?Connection $connection, ?string $actor = null): void
    {
        if (($refusal = $this->refusal($order, $connection, $actor)) !== null) {
            throw $refusal;
        }
    }

    /** claim() as an answer: null when the order is Fakturoid's. */
    public function refusal(OrderSnapshot $order, ?Connection $connection, ?string $actor = null): ?NotOurOrder
    {
        return self::refused($this->issuers()?->claim($order, Router::PROVIDER, $connection?->id() ?? '', (string) $actor));
    }

    /**
     * Ends the work on an order that is already another service's, before Fakturoid's trigger has fired: an undecided
     * order stays undecided. The claim then changes nothing; it lets aFina run the delivery again after a reassignment.
     *
     * @throws NotOurOrder
     */
    public function refuseForeign(OrderSnapshot $order): void
    {
        $stored = $this->issuers()?->assignment(OrderIdentity::of($order));

        if ($stored !== null && $stored->isAssigned() && $stored->provider !== Router::PROVIDER) {
            $this->claim($order, null);
        }
    }

    /** What a claim would answer now, without making one: for a message or the choice of a wait, never to end a delivery. */
    public function expected(OrderSnapshot $order): ?NotOurOrder
    {
        return self::refused($this->issuers()?->preview($order, Router::PROVIDER));
    }

    /**
     * The subject that wakes a delivery when the service of the order is decided.
     *
     * @return list<array{source: string, entity_type: string, entity_id: string}>
     */
    public function wakeOn(OrderSnapshot $order): array
    {
        return $this->issuers() === null ? [] : [OrderIdentity::of($order)->issuerSubject()->toArray()];
    }

    /** An order the shop no longer gives: aFina needs only its identity once a document or a decision exists. */
    public static function standIn(Connection $connection, string $source, string $localId, string $currency): OrderSnapshot
    {
        return new OrderSnapshot($source, $localId, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '', $currency, new Money(0, $currency), [], true);
    }

    private static function refused(?IssuerDecision $decision): ?NotOurOrder
    {
        return $decision === null || $decision->isMine() ? null : new NotOurOrder($decision);
    }

    private function issuers(): ?DocumentIssuers
    {
        return $this->issuers === null ? null : ($this->issuers)();
    }
}
