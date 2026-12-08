<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\ErrorMap;
use Elcreator\aFinaFakturoid\Http\RateLimitHeaders;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Fakturoid's OAuth2 endpoints for the authorization code flow (A.4): the authorize page `/oauth`, the grant
 * exchange `POST /oauth/token` with HTTP Basic (the shop's OAuth app), for an authorization code or a refresh token.
 *
 * A refused app (`invalid_client`) or a refused code or refresh token (`invalid_grant`, 401) is AuthFailed: the
 * connection needs to be connected again. Messages never carry a code, a grant or the app's secret.
 */
final class OAuthEndpoint
{
    public const DEFAULT_TTL = 7200;

    /** OAuth `error` values that mean "connect again". */
    public const REFUSED = ['invalid_client', 'invalid_grant', 'unauthorized_client'];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Factory $http,
        private readonly string $baseUrl,
        private readonly string $userAgent,
        ?LoggerInterface $logger = null,
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 10,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** The authorize page the manager's browser is sent to. */
    public function authorizeUrl(string $clientId, string $redirectUri, string $state): string
    {
        return $this->baseUrl . '/oauth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return OAuthGrant from an authorization code; it carries the refresh token */
    public function exchangeCode(string $clientId, string $secret, string $code, string $redirectUri): OAuthGrant
    {
        $grant = $this->token($clientId, $secret, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri], [$code]);

        if ($grant->refreshToken === null) {
            throw new Transient(Transient::INVALID_RESPONSE, 'Fakturoid answered the authorization without a refresh grant.', 200);
        }

        return $grant;
    }

    /** A new access grant from the refresh token; a rotated refresh token comes back in the grant. */
    public function refresh(string $clientId, string $secret, string $refreshToken): OAuthGrant
    {
        return $this->token($clientId, $secret, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken], [$refreshToken]);
    }

    /**
     * @param array<string, string> $body
     * @param list<string> $secrets values of the body to keep out of messages
     */
    private function token(string $clientId, string $secret, array $body, array $secrets): OAuthGrant
    {
        $secrets = [...$secrets, $secret, $clientId . ':' . $secret];

        try {
            $response = $this->request($clientId, $secret)->post($this->baseUrl . '/oauth/token', $body);
        } catch (ConnectionException|TransferException) {
            $this->log('/oauth/token', null);

            throw new Transient(Transient::NETWORK, 'Fakturoid could not be reached for an access grant.', null, false);
        }

        $status = $response->status();
        $this->log('/oauth/token', $status);
        $data = json_decode($response->body(), true);

        if ($status >= 200 && $status < 300) {
            $access = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';

            if ($access === '') {
                throw new Transient(Transient::INVALID_RESPONSE, 'Fakturoid answered the grant request without an access grant.', $status);
            }

            $ttl = is_numeric($data['expires_in'] ?? null) && (int) $data['expires_in'] > 0 ? (int) $data['expires_in'] : self::DEFAULT_TTL;
            $refresh = is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '' ? $data['refresh_token'] : null;

            return new OAuthGrant($access, $ttl, $refresh);
        }

        $error = ErrorMap::parse($response->body())['error'];

        if ($status === 401 || in_array($error, self::REFUSED, true)) {
            throw new AuthFailed('Fakturoid refused the authorization (' . ($error ?? 'HTTP ' . $status) . ').', $status, $secrets);
        }

        if ($status === 400) {
            throw new ClientError(400, 'Fakturoid refused the grant request (HTTP 400' . ($error !== null ? ", {$error}" : '') . ').', $secrets);
        }

        $rate = RateLimitHeaders::parse($response->header('X-RateLimit-Policy') ?: null, $response->header('X-RateLimit') ?: null);

        throw (new ErrorMap())->failure($status, $response->body(), $rate, $secrets);
    }

    private function request(string $clientId, string $secret): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http
            ->withBasicAuth($clientId, $secret)
            ->withHeaders(['User-Agent' => $this->userAgent, 'Accept' => 'application/json'])
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withoutRedirecting();
    }

    private function log(string $path, ?int $status): void
    {
        $this->logger->log($status !== null && $status >= 200 && $status < 300 ? 'info' : 'warning', 'afinafakturoid.http', [
            'method' => 'POST',
            'path' => $path,
            'status' => $status,
        ]);
    }
}
