<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;

/**
 * Everything the client needs for one connection, validated before any request: base URL, User-Agent, account
 * slug, timeouts, the rate-limit reserve and the credential values to keep out of messages.
 */
final class ClientConfig
{
    public const DEFAULT_BASE_URL = 'https://app.fakturoid.cz/api/v3';

    /** The longest the client sleeps for a window reset before it defers instead (spec §19.1). */
    public const MAX_WAIT_SECONDS = 10;

    public const DEFAULT_MAX_PAGES = 250;

    /** @param list<string> $secrets */
    public function __construct(
        public readonly string $baseUrl,
        public readonly string $userAgent,
        public readonly ?string $accountSlug,
        public readonly string $environment = 'live',
        public readonly int $timeout = 30,
        public readonly int $connectTimeout = 10,
        public readonly int $reserve = 5,
        public readonly int $maxPages = self::DEFAULT_MAX_PAGES,
        public readonly array $secrets = [],
    ) {
    }

    /**
     * @param array<string, mixed> $package `cms.settings.aFinaFakturoid`
     * @param array<string, mixed> $connection connection settings: `account_slug`, `contact_email`
     * @param list<string> $secrets credential values of the connection (client id, secret, tokens)
     * @throws ConfigurationError
     */
    public static function fromArray(array $package, array $connection, string $environment = 'live', array $secrets = []): self
    {
        $http = is_array($package['http'] ?? null) ? $package['http'] : [];

        return new self(
            self::baseUrl($http, $environment),
            UserAgent::build($http['app_name'] ?? null, $connection['contact_email'] ?? null),
            self::slug($connection['account_slug'] ?? null),
            $environment,
            max(1, (int) ($http['timeout'] ?? 30)),
            max(1, (int) ($http['connect_timeout'] ?? 10)),
            max(0, (int) ($http['reserve'] ?? 5)),
            max(1, (int) ($http['max_pages'] ?? self::DEFAULT_MAX_PAGES)),
            array_values(array_filter($secrets, static fn ($s) => is_string($s) && $s !== '')),
        );
    }

    /** The only way off app.fakturoid.cz is the fake server; a live connection needs an explicit opt-in. */
    private static function baseUrl(array $http, string $environment): string
    {
        $url = is_string($http['base_url'] ?? null) && trim($http['base_url']) !== '' ? rtrim(trim($http['base_url']), '/') : self::DEFAULT_BASE_URL;

        if ($url === self::DEFAULT_BASE_URL) {
            return $url;
        }

        if (preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~i', $url) !== 1) {
            throw new ConfigurationError(ConfigurationError::BASE_URL, 'The configured Fakturoid base URL is not an http(s) URL.');
        }

        if ($environment === 'live' && ($http['allow_custom_base_url'] ?? false) !== true) {
            throw new ConfigurationError(ConfigurationError::BASE_URL, 'A custom Fakturoid base URL is refused on a live connection.');
        }

        return $url;
    }

    private static function slug(mixed $slug): ?string
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        if (!is_string($slug) || preg_match('~^[a-z0-9][a-z0-9_-]{0,63}$~i', $slug) !== 1) {
            throw new ConfigurationError(ConfigurationError::ACCOUNT_SLUG, 'The Fakturoid account slug is invalid.');
        }

        return $slug;
    }
}
