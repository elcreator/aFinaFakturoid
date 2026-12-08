<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Manager;

use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;

/**
 * URLs of the package's manager module, as `registerRoutingModule()` mounts it (`modules/{md5 of the name}`): the
 * module page and the OAuth redirect URI the shop registers in its Fakturoid OAuth app. Both come from the site's
 * constants or config, never from request input, so the callback cannot become an open redirect.
 */
final class ManagerUrls
{
    public const CALLBACK_PATH = 'oauth/callback';

    public function __construct(private readonly ?string $managerUrl = null)
    {
    }

    public function module(): string
    {
        return rtrim($this->managerUrl ?? self::constant(['EVO_MANAGER_URL', 'MODX_MANAGER_URL'], '/manager/'), '/')
            . '/modules/' . md5(aFinaFakturoidServiceProvider::NAME);
    }

    /** The redirect URI of the OAuth app: absolute only when the site's manager URL is. */
    public function callback(): string
    {
        return $this->module() . '/' . self::CALLBACK_PATH;
    }

    /** Where the callback sends the browser: the module page with the outcome code. */
    public function afterCallback(?string $connectionId, string $outcome): string
    {
        $query = ['oauth' => $outcome] + ($connectionId !== null && preg_match('~^[0-9a-f-]{36}$~', $connectionId) === 1 ? ['connection' => $connectionId] : []);

        return $this->module() . '?' . http_build_query($query);
    }

    /** @param list<string> $names */
    private static function constant(array $names, string $default): string
    {
        foreach ($names as $name) {
            if (defined($name) && is_string(constant($name)) && constant($name) !== '') {
                return constant($name);
            }
        }

        return $default;
    }
}
