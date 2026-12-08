<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Http\TokenProvider;
use Elcreator\aFinaFakturoid\Support\Clock;

/**
 * Access grants of one connection from its OAuth2 refresh token (authorization code flow, spec §5.3, A.4).
 *
 * - The connection's credentials hold the shop's OAuth app (`client_id`, `client_secret`, declared), and what the
 *   callback stored (undeclared): `refresh_token`, `grant_client` (a hash of the app it was issued to), and the
 *   cached `access_token` with `expires_at`. One cached grant per connection, shared by every process.
 * - Renewed 5 minutes before expiry, single-flight: under the connection's row lock the credentials are read again
 *   and a grant another process stored meanwhile is taken instead of refreshing. A rotated refresh token is stored.
 * - `invalidate()` clears the stored grant only if it is still the one this instance handed out.
 * - A refused refresh token (`invalid_grant`, a revoked authorization) or app moves an active or degraded
 *   connection to `needs_reauth`. Grants (cached or new) are handed out for active and degraded connections only;
 *   the connection check (`$anyStatus`) also gets them for pending, failed and needs_reauth, never for paused or
 *   disabled.
 */
final class AuthorizationCodeTokens implements TokenProvider
{
    /** Renew this many seconds before the grant expires. */
    public const RENEW_BEFORE = 300;

    public const STATUS_REASON = 'invalid_grant';

    /** Credential keys the authorization fills in; a reconnect replaces them, a disconnect clears them. */
    public const GRANT_KEYS = ['refresh_token', 'grant_client', 'access_token', 'expires_at'];

    private const USABLE = ['active', 'degraded'];

    /** Nothing is refreshed or handed out for these, not even for the check. */
    private const SILENT = ['paused', 'disabled'];

    private readonly Clock $clock;

    private ?string $token = null;

    private int $expiresAt = 0;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly string $connectionId,
        private readonly OAuthEndpoint $endpoint,
        ?Clock $clock = null,
        private readonly bool $anyStatus = false,
    ) {
        $this->clock = $clock ?? new Clock();
    }

    /** The `grant_client` value of an app: which app a refresh token belongs to, without storing the id twice. */
    public static function appKey(string $clientId): string
    {
        return substr(hash('sha256', 'fakturoid-app:' . trim($clientId)), 0, 16);
    }

    public function token(): string
    {
        if ($this->token !== null && $this->fresh($this->expiresAt)) {
            return $this->token;
        }

        return $this->obtain(false);
    }

    /** A grant refreshed at Fakturoid now, whatever is cached: proof that the stored authorization works. */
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
                $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['access_token' => null, 'expires_at' => null]);
            }
        });
    }

    private function obtain(bool $force): string
    {
        // Thrown only after the lock is released: an exception inside it would roll back what it wrote.
        [$token, $expiresAt, $error] = $this->connections->withLock($this->connectionId, function (Connection $connection) use ($force): array {
            $credentials = $this->credentials($connection);
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $secret = (string) ($credentials['client_secret'] ?? '');
            $refresh = (string) ($credentials['refresh_token'] ?? '');

            if ($clientId === '' || $secret === '') {
                return [null, 0, new ConfigurationError(ConfigurationError::CREDENTIALS, 'The connection has no OAuth app client id and secret.')];
            }

            if ($refresh === '' || !hash_equals((string) ($credentials['grant_client'] ?? ''), self::appKey($clientId))) {
                return [null, 0, new NotConnected()];
            }

            if (in_array($connection->status(), self::SILENT, true) || (!$this->anyStatus && !in_array($connection->status(), self::USABLE, true))) {
                return [null, 0, new ConnectionInactive($connection->status())];
            }

            $stored = (string) ($credentials['access_token'] ?? '');
            $expiresAt = (int) ($credentials['expires_at'] ?? 0);

            if (!$force && $stored !== '' && $this->fresh($expiresAt)) {
                return [$stored, $expiresAt, null];
            }

            try {
                $grant = $this->endpoint->refresh($clientId, $secret, $refresh);
            } catch (AuthFailed $e) {
                $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['access_token' => null, 'expires_at' => null]);

                return [null, 0, $e];
            } catch (FakturoidException $e) {
                return [null, 0, $e];
            }

            $expiresAt = $this->clock->now()->getTimestamp() + $grant->expiresIn;
            $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), [
                'access_token' => $grant->accessToken,
                'expires_at' => (string) $expiresAt,
                'refresh_token' => $grant->refreshToken ?? $refresh,
            ]);

            return [$grant->accessToken, $expiresAt, null];
        });

        if ($error !== null) {
            if ($error instanceof AuthFailed) {
                $this->refused();
            }

            throw $error;
        }

        $this->token = $token;
        $this->expiresAt = $expiresAt;

        return $token;
    }

    /** Fakturoid refused the authorization: an active or degraded connection needs to be connected again. */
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
}
