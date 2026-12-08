<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/**
 * The bearer token of one connection. The client asks for it before every request and, on a 401, calls
 * invalidate() once and asks again; a 401 for that token too is reported with refused(). Connections use
 * KernelTokens (the aFina kernel's OAuth grant); another grant source, such as a hosted relay, plugs in here.
 */
interface TokenProvider
{
    /** A valid access token; may fetch or renew one. */
    public function token(): string;

    /** Forget the current token: the next token() call gets a new one. */
    public function invalidate(): void;

    /** Fakturoid refused $token, handed out after invalidate(), too: the authorization no longer works. */
    public function refused(string $token): void;
}
