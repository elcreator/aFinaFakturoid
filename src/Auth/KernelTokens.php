<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\ErrorMap;
use Elcreator\aFinaFakturoid\Http\TokenProvider;
use Elcreator\aFinaFakturoid\Quota\ConnectionGuard;

/**
 * The access token of one connection from the aFina kernel's OAuth connect ({@see OAuthTokens}): the kernel keeps
 * the grant, refreshes it once for every process under the connection's row lock and moves a connection whose grant
 * Fakturoid refused to `needs_reauth`. This adapter only turns the kernel's {@see OAuthException} into the package's
 * exceptions, so the client, the check and the delivery outcomes stay as they are.
 *
 * - `token()`: `accessToken()`; `invalidate()`: the kernel's, which drops the stored token only while it is still the
 *   one handed out, so after a 401 the workers of a connection share one refresh.
 * - `renew()`: a refresh at Fakturoid now, for the check of a connection outside active and degraded.
 * - `refused()`: a 401 that a fresh token did not fix; the kernel moves the connection to `needs_reauth`.
 */
final class KernelTokens implements TokenProvider
{
    public function __construct(
        private readonly OAuthTokens $tokens,
        private readonly ConnectionRepository $connections,
        private readonly string $connectionId,
    ) {
    }

    public function token(): string
    {
        return $this->guard(fn () => $this->tokens->accessToken());
    }

    public function invalidate(): void
    {
        $this->guard(fn () => $this->tokens->invalidate());
    }

    /** An access token refreshed at Fakturoid now, whatever is stored: proof that the authorization works. */
    public function renew(): string
    {
        return $this->guard(fn () => $this->tokens->renew());
    }

    public function refused(string $token): void
    {
        $this->guard(fn () => $this->tokens->reportRevoked(ConnectionGuard::REASON_ACCESS_REFUSED, $token));
    }

    /**
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    private function guard(\Closure $step): mixed
    {
        try {
            return $step();
        } catch (OAuthException $e) {
            throw $this->translate($e);
        }
    }

    private function translate(OAuthException $e): FakturoidException
    {
        $error = $e->oauthError ?? ($e->httpStatus === null ? null : 'HTTP ' . $e->httpStatus);

        return match ($e->reason) {
            // The kernel asks for the status first: a connection never connected is pending, not inactive.
            OAuthException::INACTIVE => $this->tokens->connected() ? new ConnectionInactive($this->status()) : new NotConnected(),
            OAuthException::NOT_CONNECTED => new NotConnected(),
            OAuthException::REFUSED => new AuthFailed('Fakturoid refused the authorization' . ($error === null ? '' : " ({$error})") . '.', $e->httpStatus),
            // The kernel reports a 429 as unreachable and drops Retry-After: a rate limit with the package's default wait.
            OAuthException::UNREACHABLE => $e->httpStatus === 429
                ? new RateLimited(ErrorMap::DEFAULT_RETRY_SECONDS, "Fakturoid's request limit is reached at the token endpoint (HTTP 429).")
                : new Transient($e->httpStatus === null ? Transient::NETWORK : Transient::SERVER, 'Fakturoid could not be reached for an access grant.', $e->httpStatus),
            OAuthException::INVALID_RESPONSE => new Transient(Transient::INVALID_RESPONSE, 'Fakturoid answered the grant request without an access grant.', $e->httpStatus),
            OAuthException::REJECTED => new ClientError($e->httpStatus ?? 400, 'Fakturoid refused the grant request' . ($error === null ? '' : " ({$error})") . '.'),
            OAuthException::CONFIGURATION => new ConfigurationError(ConfigurationError::CREDENTIALS, 'The connection has no OAuth app client id and secret.'),
            default => new ConfigurationError(ConfigurationError::CREDENTIALS, $e->getMessage()),
        };
    }

    private function status(): string
    {
        return $this->connections->get($this->connectionId)->status();
    }
}
