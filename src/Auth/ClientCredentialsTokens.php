<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\ErrorMap;
use Elcreator\aFinaFakturoid\Http\RateLimitHeaders;
use Elcreator\aFinaFakturoid\Http\TokenProvider;
use Elcreator\aFinaFakturoid\Support\Clock;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OAuth2 client credentials for one connection (spec §5.3, A.4): `POST /oauth/token` with HTTP Basic, an access
 * grant valid 7200 s and no refresh grant.
 *
 * - One cached grant per connection, shared by every process: the undeclared credential keys `access_token`,
 *   `expires_at` and `token_for` (a hash of the client id and secret it was issued for, so a new secret is never
 *   answered with the old grant). Whether a new grant revokes the previous one is not documented, so no process
 *   ever keeps a grant of its own.
 * - Renewed 5 minutes before expiry, single-flight: under the connection's row lock the stored credentials are read
 *   again and a grant another process stored meanwhile is taken instead of requesting one.
 * - `invalidate()` clears the stored grant only if it is still the one this instance handed out.
 * - `invalid_client` (or 401) moves an active or degraded connection to `needs_reauth`. A connection in any other
 *   status is left as it is, and only the connection check (`$anyStatus`) asks for a grant for it.
 *
 * This is the single-tenant flow for a shop's own account. A hosted multi-customer relay would need the
 * authorization code flow (spec Q2): another TokenProvider, with the client and the rest of the package unchanged.
 */
final class ClientCredentialsTokens implements TokenProvider
{
    /** Renew this many seconds before the grant expires. */
    public const RENEW_BEFORE = 300;

    public const DEFAULT_TTL = 7200;

    public const STATUS_REASON = 'invalid_client';

    private const USABLE = ['active', 'degraded'];

    private readonly Clock $clock;

    private readonly LoggerInterface $logger;

    private ?string $token = null;

    private int $expiresAt = 0;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly string $connectionId,
        private readonly Factory $http,
        private readonly string $baseUrl,
        private readonly string $userAgent,
        ?Clock $clock = null,
        ?LoggerInterface $logger = null,
        private readonly bool $anyStatus = false,
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 10,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->logger = $logger ?? new NullLogger();
    }

    public function token(): string
    {
        if ($this->token !== null && $this->fresh($this->expiresAt)) {
            return $this->token;
        }

        return $this->obtain(false);
    }

    /** A grant requested from Fakturoid now, whatever is cached: proof that the stored client works. */
    public function renew(): string
    {
        return $this->obtain(true);
    }

    public function invalidate(): void
    {
        $held = $this->token;
        $this->token = null;
        $this->expiresAt = 0;

        if ($held === null) {
            return;
        }

        $this->connections->withLock($this->connectionId, function (Connection $connection) use ($held): void {
            $stored = $this->credentials($connection)['access_token'] ?? '';

            if ($stored !== '' && hash_equals($stored, $held)) {
                $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['access_token' => null, 'expires_at' => null, 'token_for' => null]);
            }
        });
    }

    private function obtain(bool $force): string
    {
        // Thrown only after the lock is released: an exception inside it would roll back what it wrote.
        $result = $this->connections->withLock($this->connectionId, function (Connection $connection) use ($force): array {
            $credentials = $this->credentials($connection);
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $secret = (string) ($credentials['client_secret'] ?? '');

            if ($clientId === '' || $secret === '') {
                return [null, 0, new ConfigurationError(ConfigurationError::CREDENTIALS, 'The connection has no API client id and secret.'), false];
            }

            $for = self::fingerprint($clientId, $secret);
            $stored = (string) ($credentials['access_token'] ?? '');
            $expiresAt = (int) ($credentials['expires_at'] ?? 0);

            if (!$force && $stored !== '' && hash_equals((string) ($credentials['token_for'] ?? ''), $for) && $this->fresh($expiresAt)) {
                return [$stored, $expiresAt, null, false];
            }

            if (!$this->anyStatus && !in_array($connection->status(), self::USABLE, true)) {
                return [null, 0, new ConnectionInactive($connection->status()), false];
            }

            try {
                [$token, $ttl] = $this->request($clientId, $secret);
            } catch (FakturoidException $e) {
                return [null, 0, $e, $e instanceof AuthFailed];
            }

            $expiresAt = $this->clock->now()->getTimestamp() + $ttl;
            $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), [
                'access_token' => $token,
                'expires_at' => (string) $expiresAt,
                'token_for' => $for,
            ]);

            return [$token, $expiresAt, null, false];
        });

        [$token, $expiresAt, $error, $refused] = $result;

        if ($error !== null) {
            if ($refused) {
                $this->refused();
            }

            throw $error;
        }

        $this->token = $token;
        $this->expiresAt = $expiresAt;

        return $token;
    }

    /** @return array{0: string, 1: int} the grant and its lifetime in seconds */
    private function request(string $clientId, string $secret): array
    {
        $secrets = [$secret, $clientId . ':' . $secret];
        $started = hrtime(true);

        try {
            $response = $this->http
                ->withBasicAuth($clientId, $secret)
                ->withHeaders(['User-Agent' => $this->userAgent, 'Accept' => 'application/json'])
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->withoutRedirecting()
                ->post($this->baseUrl . '/oauth/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException|TransferException) {
            $this->log(null, $started);

            throw new Transient(Transient::NETWORK, 'Fakturoid could not be reached for an access grant.', null, false);
        }

        $status = $response->status();
        $this->log($status, $started);
        $data = json_decode($response->body(), true);

        if ($status >= 200 && $status < 300) {
            $token = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';

            if ($token === '') {
                throw new Transient(Transient::INVALID_RESPONSE, 'Fakturoid answered the access grant request without a grant.', $status);
            }

            $ttl = is_numeric($data['expires_in'] ?? null) && (int) $data['expires_in'] > 0 ? (int) $data['expires_in'] : self::DEFAULT_TTL;

            return [$token, $ttl];
        }

        $error = ErrorMap::parse($response->body())['error'];

        if ($status === 401 || $error === 'invalid_client') {
            throw new AuthFailed('Fakturoid refused the API client credentials (invalid_client).', $status, $secrets);
        }

        if ($status === 400) {
            throw new ClientError(400, 'Fakturoid refused the access grant request (HTTP 400' . ($error !== null ? ", {$error}" : '') . ').', $secrets);
        }

        $rate = RateLimitHeaders::parse($response->header('X-RateLimit-Policy') ?: null, $response->header('X-RateLimit') ?: null);

        throw (new ErrorMap())->failure($status, $response->body(), $rate, $secrets);
    }

    /** Fakturoid refused the client: an active or degraded connection needs new credentials. */
    private function refused(): void
    {
        try {
            $this->connections->transitionStatus($this->connectionId, 'needs_reauth', self::STATUS_REASON, self::USABLE);
        } catch (StatusTransitionException) {
            // Pending, failed, paused or disabled: that status stands; the check reports needs_reauth itself.
        }
    }

    /** @return array<string, string> */
    private function credentials(Connection $connection): array
    {
        return $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];
    }

    private function fresh(int $expiresAt): bool
    {
        return $expiresAt - self::RENEW_BEFORE > $this->clock->now()->getTimestamp();
    }

    private static function fingerprint(string $clientId, string $secret): string
    {
        return substr(hash('sha256', $clientId . "\0" . $secret), 0, 16);
    }

    private function log(?int $status, int $started): void
    {
        $this->logger->log($status !== null && $status >= 200 && $status < 300 ? 'info' : 'warning', 'afinafakturoid.http', [
            'method' => 'POST',
            'path' => '/oauth/token',
            'status' => $status,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);
    }
}
