<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/** A rendered document PDF, as Fakturoid served it. */
final class Pdf
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $contentType = 'application/pdf',
    ) {
    }

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }
}
