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
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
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
 *   review wakes only parked deliveries. A decision in aFina's ledger gets that read at once (MoneyDecisions); this
 *   pass covers a decision whose event was lost.
 * - **Parked final invoices.** A `fakturoid.final` job waiting on reviews is queued again once all are closed.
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
        private readonly IssueIntents $intents = new IssueIntents(),
    ) {
    }

    /** The connection when its documents can be read now; null when it is gone or not connected. */
    public static function usable(ConnectionRepository $connections, string $id): ?Connection
    {
        try {
            $connection = $connections->get($id);
        } catch (ConnectionException) {
            return null;
        }

        return in_array($connection->status(), ['active', 'degraded'], true) ? $connection : null;
    }

    /** @return array{due: int, overdue: int, taxdocs: int, reread: int, finals: int} */
    public function run(): array
    {
        $out = ['due' => 0, 'overdue' => 0, 'taxdocs' => 0, 'reread' => 0, 'finals' => 0];
        $connections = [];
        $connection = function (string $id) use (&$connections): ?Connection {
            if (!array_key_exists($id, $connections)) {
                $connections[$id] = self::usable($this->connections, $id);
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

                // Never after the deadline unless a person allowed it (LB-CZ-VAT-28-8, LB-SK-VAT-73-1B): the job checks it again.
                if ($row->scenario === AdvanceScenario::TAX_DOCUMENT && $row->tax_document_id === null && $row->capture_status === Advances::CAPTURED
                    && !Advances::late($c, $this->settings, $this->clock->now(), $row)) {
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

        // Final invoices parked on reviews (FinalInvoices::park(), KR-47): queued again once every review is closed.
        for ($after = 0; ($intents = $this->intents->withTerm(InvoiceIssuer::FINAL, 'waiting_reviews', $after, self::BATCH)) !== []; $after = end($intents)->id) {
            foreach ($intents as $intent) {
                $c = $connection($intent->connectionId);
                $open = array_filter((array) $intent->terms['waiting_reviews'], fn ($id) => $this->reviews->find((int) $id)?->isOpen() === true);

                if ($c === null || $open !== []) {
                    continue;
                }

                $suppliedOn = $intent->terms['waiting_supplied_on'] ?? null;
                $queue = $intent->status !== IssueIntents::ISSUED && is_string($suppliedOn);

                // Enqueue before clearing, in one transaction: a failed insert keeps the intent waiting for the next pass.
                DB::connection()->transaction(function () use ($c, $intent, $suppliedOn, $queue): void {
                    if ($queue) {
                        $this->jobs->enqueue(FinalInvoiceJob::request($c, $intent->orderSource, $intent->orderLocalId, $suppliedOn));
                    }

                    $this->intents->mergeTerms($intent, ['waiting_reviews' => null, 'waiting_supplied_on' => null]);
                });

                if ($queue) {
                    $out['finals']++;
                }
            }
        }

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

            self::alert($db, $this->advances, $this->reviews, $connection, $current, $alert);

            return $alert;
        });
    }

    /**
     * Raises the row's DUE or OVERDUE review and records it, inside the caller's transaction under the proforma's lock.
     * OVERDUE names the operator's action that issues the tax document late, once.
     */
    public static function alert(ConnectionInterface $db, Advances $advances, ReviewQueue $reviews, Connection $connection, object $row, string $alert): void
    {
        $reviews->raise($connection->id(), $connection->environment(), $alert === 'overdue' ? self::OVERDUE : self::DUE, 'fakturoid_payment:' . $row->payment_id, [
            'order_local_id' => (string) $row->order_local_id, 'proforma_id' => (int) $row->proforma_id, 'payment_id' => (int) $row->payment_id,
            'amount_minor' => (int) $row->amount_minor, 'received_on' => substr((string) $row->received_on, 0, 10), 'due_on' => substr((string) $row->due_on, 0, 10),
        ] + ($alert === 'overdue' ? ['action' => 'fakturoid:advances --issue-late=' . $row->payment_id . ' --reason=...'] : []));
        $advances->update($db, (int) $row->id, ['alerted' => $alert] + ($alert === 'overdue' ? ['status' => Advances::OVERDUE] : []));
    }

    /**
     * The operator's action on an overdue tax document: allows its late issue once, closes the OVERDUE review with
     * the reason and queues the job. Answers the row's payment, or why nothing was done.
     *
     * @return array{payment_id?: int, connection_id?: string, error?: string}
     */
    public function issueLate(int $paymentId, ?string $connectionId, string $actor, string $reason): array
    {
        $rows = $this->advances->byPayment($paymentId, $connectionId);

        if (count($rows) !== 1) {
            return ['error' => $rows === [] ? 'unknown_payment' : 'several_connections'];
        }

        $row = $rows[0];

        try {
            $connection = $this->connections->get((string) $row->connection_id);
        } catch (ConnectionException) {
            return ['error' => 'connection_gone'];
        }

        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $row, $paymentId, $actor, $reason): array {
            Locks::hold($db, DocumentSync::LOCK . $row->connection_id . ':' . $row->proforma_id);
            $current = $this->advances->find($connection->id(), $paymentId, $db);

            if ($current === null || $current->scenario !== AdvanceScenario::TAX_DOCUMENT || $current->tax_document_id !== null
                || !in_array($current->status, [Advances::AWAITING, Advances::OVERDUE], true)) {
                return ['error' => 'not_awaiting'];
            }

            if ($current->capture_status !== Advances::CAPTURED) {
                return ['error' => 'money_not_in_shop'];
            }

            if ($current->late_issue_at !== null) {
                return ['error' => 'already_allowed'];
            }

            $this->advances->update($db, (int) $current->id, ['late_issue_at' => Carbon::instance(\DateTime::createFromInterface($this->clock->now()))->format('Y-m-d H:i:s')]);
            $open = $this->reviews->findOpen($connection->id(), self::OVERDUE, 'fakturoid_payment:' . $paymentId);

            if ($open !== null) {
                $this->reviews->resolve($open->id, $actor, $reason);
            }

            $this->jobs->enqueue(TaxDocumentJob::request($connection, (int) $current->proforma_id, $paymentId));

            return ['payment_id' => $paymentId, 'connection_id' => $connection->id()];
        });
    }
}
