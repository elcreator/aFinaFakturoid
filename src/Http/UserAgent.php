<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;

/**
 * The User-Agent Fakturoid requires on every request (A.2): `AppName (contact@email)`. The email is the merchant's
 * technical contact from the connection, never a customer address and never a built-in default.
 */
final class UserAgent
{
    /** @throws ConfigurationError when the app name or the email is missing or malformed */
    public static function build(mixed $appName, mixed $contactEmail): string
    {
        $appName = is_string($appName) ? trim($appName) : '';
        $contactEmail = is_string($contactEmail) ? trim($contactEmail) : '';

        if ($appName === '' || strlen($appName) > 64 || preg_match('~[()\x00-\x1F\x7F]~', $appName) === 1) {
            throw new ConfigurationError(ConfigurationError::APP_NAME, 'The User-Agent application name (http.app_name) is empty or invalid.');
        }

        if ($contactEmail === '' || filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new ConfigurationError(ConfigurationError::CONTACT_EMAIL, 'The connection has no valid technical contact email for the User-Agent.');
        }

        return "{$appName} ({$contactEmail})";
    }
}
