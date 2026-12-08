<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/** Fakturoid still answered 204 (rendering) after the client's own retries; the caller schedules a later try. */
final class PdfNotReady
{
    public function __construct(public readonly int $attempts)
    {
    }
}
