<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The deadline of a refund's correction and its alerts (owner default 2026-12-08, as for advances):
 *
 * - **dueOn()**: by the account's country, for a VAT payer only. CZ: 15 days from the day of the refund
 *   (LB-CZ-VAT-42); SK: 15 days from the end of the month of the refund (LB-SK-VAT-73-1E), the same in the e-invoicing
 *   regime from 2027-01-01 (LB-SK-VAT-85O-6C) and 10 days from 2030-07-01 (LB-SK-VAT-73-2030). Other countries have none.
 * - **run()** (hourly, with `fakturoid:advances`): a refund still to be corrected (parked, or under a review)
 *   raises REFUND_CORRECTION_DUE `advance.alert_days` before its deadline and REFUND_CORRECTION_OVERDUE after it, each
 *   once; by default only for a business buyer (`advance.deadline_alerts`). A row whose own review item (`review_id`)
 *   was closed by a person is `resolved`; the alerts of a corrected, cancelled or resolved refund close by themselves.
 */
final class RefundDeadlines
{
    public const DUE = 'REFUND_CORRECTION_DUE';
    public const OVERDUE = 'REFUND_CORRECTION_OVERDUE';

    public const BATCH = 200;

    /**
     * Country → regimes dated by the day of the refund (`from` inclusive, the latest begun applies): `days` after the
     * refund, or after the last day of its month with `from_month_end`.
     */
    public const DEADLINES = [
        'CZ' => [
            // LB-CZ-VAT-42 (§ 42 odst. 5)
            ['from' => null, 'days' => 15, 'from_month_end' => false],
        ],
        'SK' => [
            // LB-SK-VAT-73-1E (§ 73 ods. 1 písm. e)
            ['from' => null, 'days' => 15, 'from_month_end' => true],
            // LB-SK-VAT-85O-6C: the e-invoicing regime, to 2030-06-30 (exact text unverified).
            ['from' => '2027-01-01', 'days' => 15, 'from_month_end' => true],
            // LB-SK-VAT-73-2030: 385/2025 Z. z., čl. I body 36–40 (the starting point for corrections unverified).
            ['from' => '2030-07-01', 'days' => 10, 'from_month_end' => true],
        ],
    ];

    public function __construct(
        private readonly RefundLog $log,
        private readonly ConnectionRepository $connections,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** The last day for the correction of a refund made on `$refundedOn`; null for a non-VAT payer or without a rule. */
    public static function dueOn(Connection $connection, string $refundedOn): ?string
    {
        if (AccountSnapshots::vatPayer($connection) !== true || !Dates::valid($refundedOn)) {
            return null;
        }

        $rule = null;

        foreach (self::DEADLINES[strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''))] ?? [] as $regime) {
            if ($regime['from'] === null || $refundedOn >= $regime['from']) {
                $rule = $regime;
            }
        }

        if ($rule === null) {
            return null;
        }

        $start = new \DateTimeImmutable($refundedOn . ' 00:00:00', new \DateTimeZone('UTC'));

        return ($rule['from_month_end'] ? $start->modify('last day of this month') : $start)->modify('+' . $rule['days'] . ' days')->format('Y-m-d');
    }

    /** @return array{due: int, overdue: int, closed: int} */
    public function run(): array
    {
        $out = ['due' => 0, 'overdue' => 0, 'closed' => 0];
        $cache = [];

        for ($after = 0; ($rows = $this->log->open($after, self::BATCH)) !== []; $after = (int) end($rows)->id) {
            foreach ($rows as $row) {
                $connection = $this->connection((string) $row->connection_id, $cache);

                if ($connection === null) {
                    continue;
                }

                // A review a person closed: the refund is theirs now, with their name, time and reason, and its alerts go with it.
                $item = $row->status === RefundLog::REVIEW ? $this->closedItem($row) : null;

                if ($item !== null) {
                    if ($this->log->resolve((int) $row->id, $item->id, $item->reason, $item->resolvedBy, self::utc($item->updatedAt))) {
                        $out['closed'] += $this->close($connection, $row, 'The refund\'s review was closed.');
                    }

                    continue;
                }

                $alert = $this->alert($connection, $row);

                if ($alert !== null) {
                    $out[$alert]++;
                }
            }
        }

        for ($after = 0; ($rows = $this->log->closedWithAlert($after, self::BATCH)) !== []; $after = (int) end($rows)->id) {
            foreach ($rows as $row) {
                $connection = $this->connection((string) $row->connection_id, $cache);

                if ($connection !== null) {
                    $out['closed'] += $this->close($connection, $row, 'The refund is corrected.');
                }
            }
        }

        return $out;
    }

    /**
     * A person resolves a refund under review linked to no item (fakturoid:advances --resolve-refund): it leaves the
     * deadline watch, the row keeps who, when and why, and its alerts close with the reason. Answers an error code, or
     * null when done; `already_resolved` when another person resolved it in the meantime (their reason stays).
     */
    public function resolveUnlinked(int $rowId, string $reason, string $by = 'console'): ?string
    {
        $row = $this->log->byId($rowId);

        if ($row !== null && $row->status === RefundLog::RESOLVED) {
            return 'already_resolved';
        }

        if ($row === null || $row->status !== RefundLog::REVIEW || $row->review_id !== null) {
            return 'not_unlinked';
        }

        try {
            $connection = $this->connections->get((string) $row->connection_id);
        } catch (ConnectionException) {
            return 'connection_unknown';
        }

        if (!$this->log->resolve($rowId, null, $reason, $by, self::utc($this->clock->now()))) {
            return 'already_resolved';
        }

        $this->close($connection, $row, $reason);

        return null;
    }

    /** The refund's row, as kept (who resolved it, when and why). */
    public function row(int $rowId): ?object
    {
        return $this->log->byId($rowId);
    }

    /**
     * The order's review items an unlinked refund under review may belong to, for the person who resolves it: those of
     * its code raised since the row's second. Not linked by itself, as one may be another refund's.
     *
     * @return list<int>
     */
    public function candidates(object $row): array
    {
        if ($row->review_code === null) {
            return [];
        }

        return $this->reviews->idsSince((string) $row->connection_id, (string) $row->review_code,
            substr("order:{$row->order_source}:{$row->order_local_id}", 0, 128), (string) $row->created_at);
    }

    /** @return list<object> */
    public function unlinked(): array
    {
        return $this->log->unlinked();
    }

    /** Closes the refund's open deadline alerts; answers how many. */
    public function close(Connection $connection, object $row, string $reason): int
    {
        $closed = 0;

        foreach ([self::DUE, self::OVERDUE] as $code) {
            $open = $this->reviews->findOpen($connection->id(), $code, RefundLog::subjectKey($row));

            if ($open !== null) {
                $this->reviews->resolve($open->id, 'afinafakturoid', $reason);
                $closed++;
            }
        }

        if ($row->alerted !== null) {
            $this->log->update((int) $row->id, ['alerted' => null]);
        }

        return $closed;
    }

    private function alert(Connection $connection, object $row): ?string
    {
        if ($this->settings->get($connection, 'advance.deadline_alerts', 'business') !== 'all' && $row->business_buyer !== null && !(bool) $row->business_buyer) {
            return null;
        }

        $today = $this->clock->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
        $due = substr((string) $row->due_on, 0, 10);
        $days = max(0, (int) $this->settings->get($connection, 'advance.alert_days', 3));
        $warnFrom = (new \DateTimeImmutable($due . ' 00:00:00', new \DateTimeZone('UTC')))->modify("-{$days} days")->format('Y-m-d');
        $alert = $today > $due ? 'overdue' : ($today >= $warnFrom ? 'due' : null);

        if ($alert === null || $row->alerted === $alert || ($alert === 'due' && $row->alerted === 'overdue')) {
            return null;
        }

        $this->reviews->raise($connection->id(), $connection->environment(), $alert === 'overdue' ? self::OVERDUE : self::DUE, RefundLog::subjectKey($row), [
            'order_local_id' => (string) $row->order_local_id, 'amount_minor' => (int) $row->amount_minor, 'currency' => (string) $row->currency,
            'refunded_on' => substr((string) $row->refunded_on, 0, 10), 'due_on' => $due,
        ] + array_filter(['review' => $row->review_code,
            'action' => $row->status === RefundLog::REVIEW && $row->review_id === null ? "fakturoid:advances --resolve-refund={$row->id} --reason=..." : null]));
        $this->log->update((int) $row->id, ['alerted' => $alert]);

        return $alert;
    }

    /** @param array<string, ?Connection> $cache */
    private function connection(string $id, array &$cache): ?Connection
    {
        if (!array_key_exists($id, $cache)) {
            try {
                $found = $this->connections->get($id);
                $cache[$id] = in_array($found->status(), ['active', 'degraded'], true) ? $found : null;
            } catch (ConnectionException) {
                $cache[$id] = null;
            }
        }

        return $cache[$id];
    }

    /**
     * The refund's own review item (linked on the row when raised) once a person closed it. A row without one
     * (a row from before the link that migration 100013 could not link unambiguously) leaves the deadline watched until
     * a person resolves it (resolveUnlinked).
     */
    private function closedItem(object $row): ?ReviewItem
    {
        $item = $row->review_id !== null ? $this->reviews->find((int) $row->review_id) : null;

        return $item !== null && !$item->isOpen() ? $item : null;
    }

    private static function utc(\DateTimeInterface|string $at): string
    {
        // A stored time without a zone was written by Carbon::now() in the default (app) zone.
        $time = is_string($at) ? new \DateTimeImmutable($at) : \DateTimeImmutable::createFromInterface($at);

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
