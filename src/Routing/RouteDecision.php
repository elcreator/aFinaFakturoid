<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Routing;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * Which Fakturoid connection takes an order. `rule` says why: `rule:<n>` (the n-th routing rule, from 0), `single`
 * (the only connection, no rules), `fallback` (the only connection no rule targets) or whatever was pinned.
 */
final readonly class RouteDecision
{
    public function __construct(public string $connectionId, public string $rule, public bool $pinned = false)
    {
    }

    /** Whether the consumer of this connection handles the order; any other consumer acknowledges it untouched. */
    public function isFor(ConnectionInterface $connection): bool
    {
        return $connection->id() === $this->connectionId;
    }
}
