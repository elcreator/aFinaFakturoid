<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/** A successful JSON answer: an object, a list (index endpoints) or empty (204). */
final class FakturoidResponse
{
    /** @param array<array-key, mixed> $data */
    public function __construct(
        public readonly int $status,
        public readonly array $data,
        public readonly RateLimitHeaders $rateLimit,
        public readonly int $durationMs = 0,
    ) {
    }
}
