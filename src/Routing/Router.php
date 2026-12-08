<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Routing;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Quota\ConnectionGuard;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Routes an order to at most one Fakturoid connection of its environment (spec §6). Every connection's consumer asks
 * the same question and gets the same answer; only the chosen connection's consumer handles the order.
 *
 * - The connections considered are the order's environment's, except disabled ones. A connection that is merely
 *   unusable for now (pending, needs a new connect, paused, failed) still counts, so its orders wait for it instead
 *   of going to another account.
 * - `routing.rules`, first match wins: `['match' => ['currency' => 'EUR', 'country' => ['SK']], 'connection' =>
 *   'sk-shop']` on `currency`, `lang`, `domain` and `country` (the billing country), case-insensitive. `connection`
 *   is a connection id, account slug or config key. A matching rule whose connection cannot take the order now parks
 *   it: falling through to the next rule would invoice it from another legal entity.
 * - Without a matching rule, the connections no rule targets are the candidates: one takes it, none parks it
 *   (ROUTING_NO_CONNECTION), several are ROUTING_AMBIGUOUS.
 * - pin() stores the decision once a document is issued; from then on route() answers it whatever the rules say.
 *
 * route() reads only: no Fakturoid request, no write.
 */
final class Router
{
    public const PROVIDER = 'fakturoid';
    public const ENTITY = 'order_route';

    public const MATCH_FIELDS = ['currency', 'lang', 'domain', 'country'];

    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
    ) {
    }

    /**
     * @throws WaitingFor ROUTING_NO_CONNECTION: no connection can take the order now
     * @throws OrderRefused ROUTING_AMBIGUOUS: several connections fit and no rule picks one
     */
    public function route(OrderSnapshot $order): RouteDecision
    {
        $pinned = $this->references->find($this->pinQuery($order));

        if ($pinned !== null) {
            return new RouteDecision($pinned->externalId, (string) ($pinned->metadata['rule'] ?? 'pinned'), true);
        }

        $universe = array_values(array_filter(
            $this->connections->all(),
            static fn (Connection $c) => $c->environment() === $order->environment && $c->status() !== 'disabled',
        ));
        $rules = $this->rules();
        $targeted = [];

        foreach ($rules as $index => $rule) {
            $target = self::target($universe, $rule['connection']);

            if ($target !== null) {
                $targeted[$target->id()] = true;
            }

            if (!self::matches($rule['match'], $order)) {
                continue;
            }

            if ($target === null) {
                throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "Routing rule {$index} names the connection {$rule['connection']}, which is no Fakturoid connection of the environment {$order->environment}; the order waits.");
            }

            return self::usable($target, "rule:{$index}", "Routing rule {$index} sends the order to the Fakturoid connection {$target->accountKey()}");
        }

        $candidates = array_values(array_filter($universe, static fn (Connection $c) => !isset($targeted[$c->id()])));

        return match (count($candidates)) {
            0 => throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "No Fakturoid connection of the environment {$order->environment} can take the order"
                . ($rules === [] ? '' : ' (no routing rule matches it)') . '; it waits for a connection or a rule.'),
            1 => self::usable($candidates[0], $rules === [] ? 'single' : 'fallback', "The only Fakturoid connection for the order, {$candidates[0]->accountKey()},"),
            default => throw new OrderRefused(OrderRefused::ROUTING_AMBIGUOUS, count($candidates) . " Fakturoid connections of the environment {$order->environment} can take the order ("
                . implode(', ', array_map(static fn (Connection $c) => $c->accountKey(), $candidates)) . ') and no routing rule picks one.'),
        };
    }

    /**
     * Fixes the decision for the order, once its first document is issued (spec §6: it never changes for documents
     * already issued). Pinning again answers the stored decision; the kernel never replaces it.
     */
    public function pin(OrderSnapshot $order, RouteDecision $decision): RouteDecision
    {
        $stored = $this->references->attach(new ReferenceBinding($this->pinQuery($order), $decision->connectionId, ['connection_id' => $decision->connectionId, 'rule' => $decision->rule]));

        return new RouteDecision($stored->externalId, (string) ($stored->metadata['rule'] ?? $decision->rule), true);
    }

    /** @return list<array{match: array<string, list<string>>, connection: string}> well-formed rules only */
    private function rules(): array
    {
        $rules = [];

        foreach ((array) $this->settings->get(null, 'routing.rules', []) as $rule) {
            $connection = is_array($rule) ? ($rule['connection'] ?? null) : null;
            $match = is_array($rule) ? ($rule['match'] ?? []) : null;

            if (!is_string($connection) || $connection === '' || !is_array($match)) {
                continue;
            }

            $normalized = [];

            foreach (self::MATCH_FIELDS as $field) {
                if (array_key_exists($field, $match)) {
                    $normalized[$field] = array_map(static fn ($v) => strtolower(trim((string) $v)), (array) $match[$field]);
                }
            }

            $rules[] = ['match' => $normalized, 'connection' => $connection];
        }

        return $rules;
    }

    /** @param array<string, list<string>> $match */
    private static function matches(array $match, OrderSnapshot $order): bool
    {
        $values = [
            'currency' => $order->currency,
            'lang' => $order->lang,
            'domain' => $order->domain,
            'country' => $order->billingAddress?->country,
        ];

        foreach ($match as $field => $allowed) {
            $value = $values[$field] === null ? null : strtolower(trim($values[$field]));

            if ($value === null || $value === '' || !in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<Connection> $universe */
    private static function target(array $universe, string $name): ?Connection
    {
        foreach ($universe as $connection) {
            if ($connection->id() === $name || $connection->accountKey() === $name || ($connection->configKey() !== null && $connection->configKey() === $name)) {
                return $connection;
            }
        }

        return null;
    }

    private static function usable(Connection $connection, string $rule, string $why): RouteDecision
    {
        if (!in_array($connection->status(), ConnectionGuard::USABLE, true)) {
            throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "{$why} is {$connection->status()}; the order waits until it is fixed.");
        }

        return new RouteDecision($connection->id(), $rule);
    }

    private function pinQuery(OrderSnapshot $order): ReferenceQuery
    {
        return new ReferenceQuery(self::PROVIDER, self::ENTITY, 'order', $order->localId, '', $order->environment, $order->source);
    }
}
