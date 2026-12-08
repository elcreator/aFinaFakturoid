<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

/** What Fakturoid's token endpoint answered: an access grant, its lifetime and, when issued, a refresh token. */
final readonly class OAuthGrant
{
    public function __construct(public string $accessToken, public int $expiresIn, public ?string $refreshToken = null)
    {
    }
}
