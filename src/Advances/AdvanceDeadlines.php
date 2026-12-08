<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Inbound\DocumentSync;
use Elcreator\aFinaFakturoid\Inbound\InboundQueue;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The hourly pass over advances (`fakturoid:advances`, spec §11.5):
 *
 * - **Deadlines.** A row awaiting its tax document raises ADVANCE_DOCUMENT_DUE once `advance.alert_days` before its
 *   `due_on` (Advances::dueOn(): LB-CZ-VAT-28-8, LB-SK-VAT-73-1B; dates in `fakturoid.timezone`), and is `overdue` with ADVANCE_DOCUMENT_OVERDUE once the day has passed;
 *   each once. Nothing is issued or back-dated for a passed deadline: a person decides. A row whose deadline is
 *   unknown (no rule for the account's country) raises nothing, nor by default one of a consumer buyer
 *   (`advance.deadline_alerts`, Advances::alerts()); its tax document is still issued.
 * - **Retries.** A tax document still to issue (scenario `tax_document`, money in the shop) is queued again, and a
 *   held capture gets a fresh read of its proforma: a paid proforma has left the poller's open set, and closing a
 *   review wakes only parked deliveries.
 */
final class AdvanceDeadlines
{
    public const DUE = 'ADVANCE_DOCUMENT_DUE';
    public const OVERDUE = 'ADVANCE_DOCUMENT_OVERDUE';

    public const BATCH = 200;

    public function __construct(
        private readonly Advances $advances,
        private readonly ConnectionRepository $connections,
        private readonly ReviewQueue $reviews,
        private readonly InboundQueue $inbound,
        private readonly TaskQueue $jobs,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{due: int, overdue: int, taxdocs: int, reread: int} */
    public function run(): array
    {
        $out = ['due' => 0, 'overdue' => 0, 'taxdocs' => 0, 'reread' => 0];
        $connections = [];
        $connection = function (string $id) use (&$connections): ?Connection {
            if (!array_key_exists($id, $connections)) {
                try {
                    $found = $this->connections->get($id);
                    $connections[$id] = in_array($found->status(), ['active', 'degraded'], true) ? $found : null;
                } catch (ConnectionException) {
                    $connections[$id] = null;
                }
            }

            return $connections[$id];
        };

        for ($after = 0; ($rows = $this->advances->awaiting($after, self::BATCH)) !== []; $after = (int) end($rows)->id) {
            foreach ($rows as $row) {
                $c = $connection((string) $row->connection_id);

                if ($c === null) {
                    continue;
                }

                $alert = $this->deadline($c, $row);

                if ($alert !== null) {
                    $out[$alert]++;
                }

                if ($row->scenario === AdvanceScenario::TAX_DOCUMENT && $row->tax_document_id === null && $row->capture_status === Advances::CAPTURED) {
                    $this->jobs->enqueue(TaxDocumentJob::request($c, (int) $row->proforma_id, (int) $row->payment_id));
                    $out['taxdocs']++;
                }
            }
        }

        $reread = [];

        for ($after = 0; ($rows = $this->advances->held($after, self::BATCH)) !== []; $after = (int) end($rows)->id) {
            foreach ($rows as $row) {
                $c = $connection((string) $row->connection_id);
                $key = $row->connection_id . ':' . $row->proforma_id;

                if ($c !== null && !isset($reread[$key])) {
                    $this->inbound->enqueue($c, (int) $row->proforma_id);
                    $reread[$key] = true;
                }
            }
        }

        $out['reread'] = count($reread);

        return $out;
    }

    /** The alert the row is due for now, raised once and recorded under the proforma's lock; null when none. */
    private function deadline(Connection $connection, object $row): ?string
    {
        if ($row->due_on === null || !Advances::alerts($connection, $this->settings, $row)) {
            return null;
        }

        $today = $this->clock->now()->setTimezone(new \DateTimeZone((string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague')))->format('Y-m-d');
        $due = substr((string) $row->due_on, 0, 10);
        $days = max(0, (int) $this->settings->get($connection, 'advance.alert_days', 3));
        $warnFrom = (new \DateTimeImmutable($due . ' 00:00:00', new \DateTimeZone('UTC')))->modify("-{$days} days")->format('Y-m-d');
        $alert = $today > $due ? 'overdue' : ($today >= $warnFrom ? 'due' : null);

        if ($alert === null) {
            return null;
        }

        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $row, $alert, $due): ?string {
            Locks::hold($db, DocumentSync::LOCK . $row->connection_id . ':' . $row->proforma_id);
            $current = $this->advances->find((string) $row->connection_id, (int) $row->payment_id, $db);

            // Documented meanwhile, or this alert raised already.
            if ($current === null || !in_array($current->status, [Advances::AWAITING, Advances::OVERDUE], true) || $current->alerted === $alert
                || ($alert === 'due' && $current->alerted === 'overdue')) {
                return null;
            }

            $this->reviews->raise($connection->id(), $connection->environment(), $alert === 'overdue' ? self::OVERDUE : self::DUE, 'fakturoid_payment:' . $row->payment_id, [
                'order_local_id' => (string) $row->order_local_id, 'proforma_id' => (int) $row->proforma_id, 'payment_id' => (int) $row->payment_id,
                'amount_minor' => (int) $row->amount_minor, 'received_on' => substr((string) $row->received_on, 0, 10), 'due_on' => $due,
            ]);
            $this->advances->update($db, (int) $current->id, ['alerted' => $alert] + ($alert === 'overdue' ? ['status' => Advances::OVERDUE] : []));

            return $alert;
        });
    }
}
