<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Routing;

use Elcreator\aFina\Connections\Connection;

/** The connections the routing rules leave for an order, whatever state they are in (Router::fit()). */
final readonly class RouteFit
{
    /**
     * @param list<Connection> $connections empty: none
     * @param bool $unclear no connection, but only because a rule, a connection or the order has to be completed
     * @param string $reason why there is none; no customer data
     */
    public function __construct(public array $connections, public bool $unclear = false, public string $reason = '')
    {
    }
}
