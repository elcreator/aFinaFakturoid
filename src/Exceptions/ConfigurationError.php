<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** The client cannot be configured (no contact email, refused base URL, bad slug, no API client): nothing was sent. */
final class ConfigurationError extends FakturoidException
{
    public const CONTACT_EMAIL = 'CONFIG_CONTACT_EMAIL';
    public const APP_NAME = 'CONFIG_APP_NAME';
    public const BASE_URL = 'CONFIG_BASE_URL';
    public const ACCOUNT_SLUG = 'CONFIG_ACCOUNT_SLUG';
    public const CREDENTIALS = 'CONFIG_CREDENTIALS';

    public function retryable(): bool
    {
        return false;
    }
}
