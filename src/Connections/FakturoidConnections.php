<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * Fakturoid connections in the kernel. The binding is (`fakturoid`, account key, environment), and the account key
 * is the Fakturoid account slug (the `account_slug` setting holds the same value; `check()` refuses a mismatch), so
 * one Fakturoid account has at most one connection per environment.
 */
final class FakturoidConnections
{
    public const PROVIDER = 'fakturoid';
    public const TYPE = 'invoicing';
    public const ENVIRONMENTS = ['live', 'test'];

    /** A Fakturoid account slug: lower-case letters, digits and dashes. */
    public const SLUG = '~^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$~';

    public function __construct(private readonly ConnectionRepository $connections)
    {
    }

    /** The connection of one account and environment (KR-8, `ConnectionRepository::find`). */
    public function find(string $accountSlug, string $environment = 'live'): ?Connection
    {
        return $this->connections->find(self::PROVIDER, $accountSlug, $environment);
    }

    /** A Fakturoid connection by id, or null (also for a connection of another provider). */
    public function get(string $id): ?Connection
    {
        try {
            $connection = $this->connections->get($id);
        } catch (ConnectionException) {
            return null;
        }

        return $connection->provider() === self::PROVIDER ? $connection : null;
    }

    public function repository(): ConnectionRepository
    {
        return $this->connections;
    }

    /** @return list<Connection> sorted by account slug, then environment */
    public function all(): array
    {
        $all = $this->connections->list(self::PROVIDER);
        usort($all, static fn (Connection $a, Connection $b) => [$a->accountKey(), $a->environment()] <=> [$b->accountKey(), $b->environment()]);

        return $all;
    }

    /**
     * A connection named on the console: its id, or an account slug that only one connection has.
     *
     * @return Connection|string the connection, or why none fits
     */
    public function resolve(string $idOrSlug): Connection|string
    {
        if (($connection = $this->get($idOrSlug)) !== null) {
            return $connection;
        }

        $matches = array_values(array_filter($this->all(), static fn (Connection $c) => $c->accountKey() === $idOrSlug));

        return match (count($matches)) {
            1 => $matches[0],
            0 => 'No Fakturoid connection has this id or account slug.',
            default => 'Several Fakturoid connections have this account slug; name one by its id.',
        };
    }
}
