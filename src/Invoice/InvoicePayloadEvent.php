<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;

/**
 * The hook `aFinaFakturoid.InvoicePayload` (spec §10.2): a listener may add fields to `$payload`. The builder checks
 * the result again: `custom_id`, `subject_id`, `currency`, `document_type` and `round_total` unchanged, no `number` or
 * `variable_symbol`, the tax treatment unchanged (price mode, OSS, reverse charge, supply code, each line's rate; an
 * added line only at a rate the invoice has, or 0 under reverse charge), and lines that still add up to the order total.
 *
 *     $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
 *         $event->payload['footer_note'] = 'Thank you.';
 *     });
 */
final class InvoicePayloadEvent
{
    public const NAME = 'aFinaFakturoid.InvoicePayload';

    /** @param array<string, mixed> $payload */
    public function __construct(public array $payload, public readonly OrderSnapshot $order, public readonly Connection $connection)
    {
    }
}
