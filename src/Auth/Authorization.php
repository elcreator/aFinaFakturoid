<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Manager\ManagerUrls;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Connecting a Fakturoid account with the OAuth2 authorization code flow (spec §5.3).
 *
 * - `start()`: the authorize URL of the connection's OAuth app, with a one-time state bound to the connection, the
 *   manager and the redirect URI.
 * - `callback()`: consumes the state, requires the manager of the session to be the one who started, exchanges the
 *   code (with the app stored now) and stores the refresh grant, the app it belongs to and the first access grant
 *   in the connection's credentials under its row lock. Then the connection is checked through the kernel, which
 *   moves it out of `pending_auth` or `needs_reauth`.
 *
 * Outcomes are codes, never Fakturoid's text: nothing from the callback's query is echoed or logged.
 */
final class Authorization
{
    public const CONNECTED = 'connected';
    public const USER_MISMATCH = 'user_mismatch';
    public const ACCESS_DENIED = 'access_denied';
    public const NOT_FOUND = 'not_found';
    public const DISABLED = 'disabled';
    public const MISSING_CLIENT = 'missing_client';
    public const CODE_REFUSED = 'code_refused';
    public const UNREACHABLE = 'unreachable';
    public const FAILED = 'failed';
    public const NO_SITE_URL = 'no_site_url';
    public const CONFIGURATION = 'configuration';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly FakturoidClients $clients,
        private readonly OAuthStates $states,
        private readonly ConnectionManager $manager,
        private readonly ManagerUrls $urls = new ManagerUrls(),
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** @return array{url: ?string, error: ?string} the authorize URL, or NOT_FOUND, DISABLED, MISSING_CLIENT, NO_SITE_URL or CONFIGURATION */
    public function start(string $connectionId, int $userId): array
    {
        $connection = $this->connection($connectionId);

        if ($connection === null) {
            return ['url' => null, 'error' => self::NOT_FOUND];
        }

        if ($connection->status() === 'disabled') {
            return ['url' => null, 'error' => self::DISABLED];
        }

        [$clientId, $secret] = $this->app($connection);

        if ($clientId === '' || $secret === '') {
            return ['url' => null, 'error' => self::MISSING_CLIENT];
        }

        $redirectUri = $this->urls->callback();

        if (preg_match('~^https?://[^/]+/~i', $redirectUri) !== 1) {
            return ['url' => null, 'error' => self::NO_SITE_URL];
        }

        try {
            $endpoint = $this->clients->endpoint($connection);
        } catch (FakturoidException) {
            // The connection's client cannot be built (contact email, base URL): the check names the setting.
            return ['url' => null, 'error' => self::CONFIGURATION];
        }

        return ['url' => $endpoint->authorizeUrl($clientId, $redirectUri, $this->states->create($connection->id(), $userId, $redirectUri)), 'error' => null];
    }

    /**
     * Never throws: every outcome becomes a code for the redirect back to the module page.
     *
     * @param array<string, mixed> $query the callback's query parameters
     * @param int $sessionUser the signed-in manager of the browser session
     * @return array{connection_id: ?string, outcome: string, status: ?string}
     */
    public function callback(array $query, int $sessionUser): array
    {
        try {
            $result = $this->handle($query, $sessionUser);
        } catch (\Throwable $e) {
            $result = ['connection_id' => null, 'outcome' => self::FAILED, 'status' => null, 'exception' => $e::class];
        }

        $this->logger->log($result['outcome'] === self::CONNECTED ? 'info' : 'warning', 'afinafakturoid.oauth', $result);

        return ['connection_id' => $result['connection_id'], 'outcome' => $result['outcome'], 'status' => $result['status']];
    }

    /** @return array{connection_id: ?string, outcome: string, status: ?string} */
    private function handle(array $query, int $sessionUser): array
    {
        $bound = $this->states->consume(self::param($query, 'state'));

        if (is_string($bound)) {
            return ['connection_id' => null, 'outcome' => $bound, 'status' => null];
        }

        $id = $bound['connection_id'];
        $fail = static fn (string $outcome) => ['connection_id' => $id, 'outcome' => $outcome, 'status' => null];

        if ($sessionUser <= 0 || $sessionUser !== $bound['user_id']) {
            return $fail(self::USER_MISMATCH);
        }

        if (self::param($query, 'error') !== '') {
            return $fail(self::ACCESS_DENIED);
        }

        $code = self::param($query, 'code');
        $connection = $this->connection($id);

        if ($connection === null) {
            return $fail(self::NOT_FOUND);
        }

        if ($code === '') {
            return $fail(self::CODE_REFUSED);
        }

        [$clientId, $secret] = $this->app($connection);

        if ($clientId === '' || $secret === '') {
            return $fail(self::MISSING_CLIENT);
        }

        try {
            $grant = $this->clients->endpoint($connection)->exchangeCode($clientId, $secret, $code, $bound['redirect_uri']);
        } catch (AuthFailed|ClientError) {
            return $fail(self::CODE_REFUSED);
        } catch (FakturoidException) {
            return $fail(self::UNREACHABLE);
        }

        $repository = $this->clients->connections();
        $expiresAt = $this->clients->quota()->clock()->now()->getTimestamp() + $grant->expiresIn;
        $repository->withLock($id, static fn (Connection $c) => $repository->replaceCredentials($c->id(), $c->credentialsRevision(), [
            'refresh_token' => $grant->refreshToken,
            'grant_client' => AuthorizationCodeTokens::appKey($clientId),
            'access_token' => $grant->accessToken,
            'expires_at' => (string) $expiresAt,
        ]));

        $tested = $this->manager->test($id, 'manager:' . $sessionUser);

        return ['connection_id' => $id, 'outcome' => self::CONNECTED, 'status' => $tested->connection->status()];
    }

    private function connection(string $id): ?Connection
    {
        try {
            $connection = $this->clients->connections()->get($id);
        } catch (ConnectionException) {
            return null;
        }

        return $connection->provider() === FakturoidConnections::PROVIDER ? $connection : null;
    }

    /** @return array{0: string, 1: string} the stored OAuth app's client id and secret */
    private function app(Connection $connection): array
    {
        $credentials = $connection->hasCredentials() ? $this->clients->connections()->credentials($connection->id()) : [];

        return [trim((string) ($credentials['client_id'] ?? '')), (string) ($credentials['client_secret'] ?? '')];
    }

    private static function param(array $query, string $key): string
    {
        return is_string($query[$key] ?? null) ? trim($query[$key]) : '';
    }
}
