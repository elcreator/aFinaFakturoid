<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

/** The current UTC time, replaceable in tests (for example with the fake's clock). */
final class Clock
{
    /** @var \Closure(): \DateTimeInterface */
    private \Closure $now;

    /** @param (callable(): \DateTimeInterface)|null $now */
    public function __construct(?callable $now = null)
    {
        $this->now = $now !== null ? \Closure::fromCallable($now) : static fn () => new \DateTimeImmutable('now');
    }

    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface(($this->now)())->setTimezone(new \DateTimeZone('UTC'));
    }
}
