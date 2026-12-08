<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Events\Money;

/**
 * A built, unsent invoice: the body of `POST invoices.json` and what the delivery records next to it.
 */
final readonly class InvoiceDraft
{
    /**
     * @param array<string, mixed> $payload the request body
     * @param Money $total the total Fakturoid should compute, equal to the order total
     * @param int $roundingMinor the amount of the rounding line, 0 without one
     * @param array{rate: string, source: string, date: ?string}|null $exchangeRate for the K44 document metadata
     */
    public function __construct(
        public array $payload,
        public Money $total,
        public int $roundingMinor = 0,
        public ?array $exchangeRate = null,
    ) {
    }
}
