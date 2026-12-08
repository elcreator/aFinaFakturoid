<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;

/**
 * Turns a verified Fakturoid webhook `{webhook_id, event_name, created_at, body}` into the job `fakturoid.inbound`
 * for the document it names, when the document is the package's (spec §16.1). Nothing else is written: the job reads
 * the document again and decides from that, so a repeat, a late or a reordered delivery is harmless. Other events
 * and unknown documents are acknowledged and ignored; a body that is not such an envelope is quarantined.
 */
final class WebhookProcessor implements ConnectorWebhookProcessorInterface
{
    public function __construct(private readonly InboundTargets $targets, private readonly InboundQueue $queue)
    {
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $envelope = json_decode($rawBody, true);

        if (!is_array($envelope) || !is_string($envelope['event_name'] ?? null) || $envelope['event_name'] === '') {
            throw new UnprocessableWebhookException('The webhook is not a Fakturoid event.');
        }

        $invoiceId = self::invoiceId($envelope);

        if ($invoiceId !== null && $this->targets->find($connection, $invoiceId) !== null) {
            $this->queue->enqueue($connection, $invoiceId);
        }
    }

    /** The invoice an `invoice_*` event is about: its body is the invoice (payment events: assumed the same). */
    public static function invoiceId(array $envelope): ?int
    {
        $body = $envelope['body'] ?? null;

        if (!str_starts_with((string) $envelope['event_name'], 'invoice_') || !is_array($body)) {
            return null;
        }

        $id = (int) ($body['invoice_id'] ?? $body['id'] ?? 0);

        return $id > 0 ? $id : null;
    }
}
