<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;

/**
 * The package settings (`cms.settings.aFinaFakturoid`) and their per-connection form: the connection's undeclared
 * setting `overrides` wins key by key, as site settings win over the defaults (spec §21).
 */
final class Settings
{
    /** @var \Closure(): array<string, mixed> */
    private \Closure $package;

    /** @param array<string, mixed>|(callable(): array<string, mixed>) $package */
    public function __construct(array|callable $package)
    {
        $this->package = is_array($package) ? static fn () => $package : \Closure::fromCallable($package);
    }

    /** Reads the merged settings from the container's config each time (a site may change them at runtime). */
    public static function fromConfig(\Illuminate\Contracts\Container\Container $app): self
    {
        return new self(static fn () => (array) $app['config']->get('cms.settings.' . aFinaFakturoidServiceProvider::NAME, []));
    }

    /** @return array<string, mixed> */
    public function package(): array
    {
        return ($this->package)();
    }

    /** @return array<string, mixed> */
    public function forConnection(?Connection $connection): array
    {
        $package = $this->package();
        $overrides = $connection?->config()['overrides'] ?? null;

        return is_array($overrides) && $overrides !== [] ? aFinaFakturoidServiceProvider::mergeConfig($package, $overrides) : $package;
    }

    /** A dotted key of the connection's settings, e.g. `quota.on_exhausted`. */
    public function get(?Connection $connection, string $key, mixed $default = null): mixed
    {
        $value = $this->forConnection($connection);

        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }

            $value = $value[$part];
        }

        return $value;
    }

    /** The time zone Fakturoid's calendar (months, dates) runs in. */
    public function timeZone(?Connection $connection): \DateTimeZone
    {
        try {
            return new \DateTimeZone((string) $this->get($connection, 'fakturoid.timezone', 'Europe/Prague'));
        } catch (\Exception) {
            return new \DateTimeZone('Europe/Prague');
        }
    }
}
