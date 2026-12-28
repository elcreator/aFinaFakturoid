<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Which documents Fakturoid emails to the buyer: `invoice.email` (final invoices too), `proforma.email` and
 * `refunds.email` (every correction, a cancelled order's too), all off by default. InvoiceIssuer asks right before it
 * creates a document, so one issued earlier is never emailed later. History is not emailed: a document issued while an
 * event marked `backfill`, or one that happened more than HISTORY_DAYS ago, is handled.
 */
final class EmailPolicy
{
    public const HISTORY_DAYS = 7;

    /** The setting of each document type; a tax document for a received payment has none. */
    public const SETTINGS = [
        InvoiceIssuer::INVOICE => 'invoice.email',
        InvoiceIssuer::FINAL => 'invoice.email',
        InvoiceIssuer::PROFORMA => 'proforma.email',
        InvoiceIssuer::CORRECTION => 'refunds.email',
    ];

    private bool $history = false;

    public function __construct(private readonly Settings $settings, private readonly Clock $clock)
    {
    }

    /** Whether the setting of the document type is on. */
    public function on(Connection $connection, string $type): bool
    {
        // "false" and "off" written as text stay off.
        return isset(self::SETTINGS[$type]) && filter_var($this->settings->get($connection, self::SETTINGS[$type], false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Whether any document of the connection is emailed. */
    public function any(Connection $connection): bool
    {
        return array_filter(array_keys(self::SETTINGS), fn (string $type) => $this->on($connection, $type)) !== [];
    }

    /** Whether what is handled now is history. */
    public function history(): bool
    {
        return $this->history;
    }

    /** Whether a document of the type created now is to be emailed. */
    public function due(Connection $connection, string $type): bool
    {
        return !$this->history && $this->on($connection, $type);
    }

    /**
     * Runs the handling of an event; nothing it issues is emailed when the event is history.
     *
     * @template T
     * @param \Closure(): T $handle
     * @return T
     */
    public function during(IntegrationEvent $event, \Closure $handle): mixed
    {
        $before = $this->history;
        $this->history = $before || $this->isHistory($event);

        try {
            return $handle();
        } finally {
            $this->history = $before;
        }
    }

    /**
     * The same for a document issued outside an event, by the day of what it is issued for (Y-m-d in Fakturoid's zone).
     *
     * @template T
     * @param \Closure(): T $handle
     * @return T
     */
    public function since(Connection $connection, string $day, \Closure $handle): mixed
    {
        $before = $this->history;
        $oldest = $this->clock->now()->setTimezone($this->settings->timeZone($connection))->modify('-' . self::HISTORY_DAYS . ' days')->format('Y-m-d');
        $this->history = $before || $day < $oldest;

        try {
            return $handle();
        } finally {
            $this->history = $before;
        }
    }

    private function isHistory(IntegrationEvent $event): bool
    {
        $at = Timestamp::parse($event->occurred_at);

        return ($event->payload['backfill'] ?? false) === true
            || ($at !== null && $this->clock->now()->getTimestamp() - $at->getTimestamp() > self::HISTORY_DAYS * 86400);
    }
}
