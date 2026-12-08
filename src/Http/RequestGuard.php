<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;

/**
 * What a connection adds around each request of its client: the throttle and the monthly quota before it, the
 * request count after each answer, and the connection's status after an answer that concerns it. Paths are below
 * the base URL (`/accounts/{slug}/account.json`, `/user.json`).
 */
interface RequestGuard
{
    /** @throws FakturoidException RateLimited or ConnectionInactive when the request must not be sent now */
    public function before(string $method, string $path): void;

    /** Fakturoid answered (any status). */
    public function answered(string $path, int $status): void;

    /** Fakturoid answered with this error (after the client's own 401 renewal). */
    public function failed(string $path, FakturoidException $error): void;
}
