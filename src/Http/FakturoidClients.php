<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Auth\AuthorizationCodeTokens;
use Elcreator\aFinaFakturoid\Auth\OAuthEndpoint;
use Elcreator\aFinaFakturoid\Quota\ConnectionGuard;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Support\Sleeper;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * Builds the client of a connection: its settings (with the connection's `overrides`), the access grant refreshed
 * from its OAuth authorization and cached in its credentials, and the guard with its throttle, quota and status.
 */
final class FakturoidClients
{
    /** Credential keys whose values are kept out of every message. */
    private const SECRET_KEYS = ['client_id', 'client_secret', 'refresh_token', 'access_token', 'webhook_token'];

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly Factory $http,
        private readonly Settings $settings,
        private readonly QuotaBudget $quota,
        private readonly AccountSnapshots $snapshots,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Sleeper $sleeper = null,
    ) {
    }

    /** @param bool $withSlug false for account-independent reads (`/user.json`), where a wrong slug must not fail */
    public function config(Connection $connection, bool $withSlug = true): ClientConfig
    {
        $settings = $this->settings->forConnection($connection);
        $credentials = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];

        return ClientConfig::fromArray($settings, [
            'account_slug' => $withSlug ? ($connection->config()['account_slug'] ?? null) : null,
            'contact_email' => $connection->config()['contact_email'] ?? null,
        ], $connection->environment(), array_values(array_intersect_key($credentials, array_flip(self::SECRET_KEYS))));
    }

    /** Fakturoid's OAuth endpoints with the connection's User-Agent and timeouts. */
    public function endpoint(Connection $connection): OAuthEndpoint
    {
        $config = $this->config($connection, false);

        return new OAuthEndpoint($this->http, $config->baseUrl, $config->userAgent, $this->logger, $config->timeout, $config->connectTimeout);
    }

    /** @param bool $anyStatus true only for the connection check: it may refresh the grant in any status */
    public function tokens(Connection $connection, bool $anyStatus = false): AuthorizationCodeTokens
    {
        return new AuthorizationCodeTokens($this->connections, $connection->id(), $this->endpoint($connection), $this->quota->clock(), $anyStatus);
    }

    /** @param bool $checking only for the connection check and `fakturoid:accounts`: health reads in any status but paused or disabled */
    public function forConnection(Connection $connection, ?TokenProvider $tokens = null, bool $withSlug = true, bool $checking = false): FakturoidClient
    {
        $guard = new ConnectionGuard($this->connections, $this->quota, $connection, $this->logger, $checking);
        $client = new FakturoidClient(
            $this->config($connection, $withSlug),
            $tokens ?? $this->tokens($connection),
            $this->http,
            $this->logger,
            $this->quota->clock(),
            $this->sleeper,
            $guard,
        );

        $guard->onHourly(fn (Connection $current) => $this->snapshots->refreshAccount($current, $client));

        return $client;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function quota(): QuotaBudget
    {
        return $this->quota;
    }

    public function snapshots(): AccountSnapshots
    {
        return $this->snapshots;
    }

    public function connections(): ConnectionRepository
    {
        return $this->connections;
    }
}
