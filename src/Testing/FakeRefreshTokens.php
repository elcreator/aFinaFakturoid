<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

use Elcreator\aFinaFakturoid\Http\TokenProvider;
use Illuminate\Http\Client\Factory;

/**
 * A TokenProvider that refreshes access tokens at the fake's `oauth/token` with the seeded refresh grant, kept in
 * memory. Tests and the fake demo only; connections use KernelTokens.
 */
final class FakeRefreshTokens implements TokenProvider
{
    private ?string $token = null;

    public int $fetched = 0;

    public function __construct(
        private readonly Factory $http,
        /** The client's User-Agent, e.g. ClientConfig::$userAgent; the fake refuses requests without one. */
        private readonly string $userAgent,
        private readonly string $baseUrl = 'https://' . FakeFakturoid::HOST . FakeFakturoid::API_PREFIX,
        private readonly string $clientId = FakeFakturoid::CLIENT_ID,
        private readonly string $clientSecret = FakeFakturoid::CLIENT_SECRET,
        private readonly string $refreshToken = FakeFakturoid::REFRESH_TOKEN,
    ) {
    }

    public function token(): string
    {
        if ($this->token === null) {
            $this->fetched++;
            $this->token = (string) $this->http
                ->withBasicAuth($this->clientId, $this->clientSecret)
                ->withHeaders(['User-Agent' => $this->userAgent, 'Accept' => 'application/json'])
                ->post(rtrim($this->baseUrl, '/') . '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken])
                ->throw()
                ->json('access_token');
        }

        return $this->token;
    }

    public function invalidate(): void
    {
        $this->token = null;
    }

    public function refused(string $token): void
    {
        $this->token = null;
    }
}
