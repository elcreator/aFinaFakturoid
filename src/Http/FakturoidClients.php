<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Auth\KernelTokens;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Quota\ConnectionGuard;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Support\Sleeper;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * Builds the client of a connection: its settings (with the connection's `overrides`), the access token of its OAuth
 * grant from the aFina kernel, and the guard with its throttle, quota and status.
 */
final class FakturoidClients
{
    /** Credential keys whose values are kept out of every message. */
    private const SECRET_KEYS = ['client_id', 'client_secret', 'refresh_token', 'access_token', 'webhook_token', 'webhook_token_next'];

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

    /**
     * The connection's access token from the kernel's OAuth grant. Its client is built first, so a setting the
     * User-Agent or the base URL cannot be made from fails here, before anything is sent.
     *
     * @param bool $anyStatus true only for the connection check: it may refresh the grant in any status but paused or disabled
     * @throws ConfigurationError
     */
    public function tokens(Connection $connection, bool $anyStatus = false): KernelTokens
    {
        $this->config($connection, false);

        return new KernelTokens($anyStatus ? OAuthTokens::forCheck($connection) : OAuthTokens::for($connection), $this->connections, $connection->id());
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
