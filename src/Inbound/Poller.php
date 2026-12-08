<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Decimal;

/**
 * Polls one connection (spec §16.2), on every plan: webhooks may be missing, unapproved or lost.
 *
 * 0. Once per connection, the seed: the index of unsettled documents (`status` of SEED_STATUSES) finds what the
 *    package issued before polling began, so the daily reconcile reads those too. The kernel has no listing of a
 *    connection's references (KR-41); the index stands in for it, the whole index in one pass when Fakturoid
 *    refuses or ignores the filter. Resumable, PAGES_PER_RUN pages a run.
 * 1. `events/paid.json?since=` (2 minutes of overlap): invoices the events name and the package issued get the job
 *    `fakturoid.inbound`. `since` holds still while the pages of one pass are read, over several runs if need be,
 *    and moves to the latest event only after the last page.
 * 2. The invoice index `invoices.json?updated_since=` only when it can find something the events did not: events
 *    without the invoice they are about, open proformas of the package, a scan left unfinished, or the daily
 *    reconcile. Documents of the package are synced from the index rows (DocumentSync); rows without `payments`
 *    get the job instead. At most PAGES_PER_RUN pages a run; the next tick goes on from the page it stopped at.
 *    The daily reconcile also queues the job for open documents of the package (RECONCILE_BATCH), and for a few
 *    settled ones (SETTLED_BATCH), whose deletion the index cannot show. A complete scan moves `updated_since` to
 *    the time the scan began, so a row updated meanwhile onto a page already read is found by the next one.
 *
 * The cursor (`afinafakturoid/<connection>/poll`, `invoices`) holds Fakturoid's own times, but for the start of a
 * scan, and moves only after the jobs and syncs it stands for are committed; a run that finds the revision moved meanwhile
 * leaves it alone. No database lock is held across a request. `next_at` sets the pace: the quota's interval while
 * the package has open proformas and no webhook, else once a day; FAILURE_MINUTES after a failed run; a minute
 * while pages wait. openDocumentCreated() pulls it forward when a document to watch is issued.
 */
final class Poller
{
    public const CURSOR = 'invoices';

    public const PAGES_PER_RUN = 5;

    public const PAGE_SIZE = 40;

    public const OVERLAP_SECONDS = 120;

    public const DAY_MINUTES = 1440;

    /** The wait after a failed run. */
    public const FAILURE_MINUTES = 15;

    /** Open documents read again by the daily reconcile, the longest unsynced first. */
    public const RECONCILE_BATCH = 20;

    /** Settled documents read again by the daily reconcile, to find one deleted in Fakturoid; the longest unchecked first. */
    public const SETTLED_BATCH = 5;

    /** Statuses of the documents the seed looks for: those still waiting for a payment. */
    public const SEED_STATUSES = ['open', 'sent', 'overdue'];

    public function __construct(
        private readonly FakturoidClients $clients,
        private readonly CheckpointRepository $checkpoints,
        private readonly InboundTargets $targets,
        private readonly InboundQueue $queue,
        private readonly DocumentSync $sync,
        private readonly DocumentStates $states,
        private readonly Clock $clock,
        private readonly ?Advances $advances = null,
    ) {
    }

    public static function scope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope('afinafakturoid/' . $connection->id() . '/poll', self::CURSOR, $connection->id(), '', $connection->environment());
    }

    /** `enabled` of the package: a disabled package polls nothing and syncs nothing. */
    public function enabled(): bool
    {
        return (bool) $this->clients->settings()->get(null, 'enabled', true);
    }

    /** Whether the connection is due: polled by this instance, and its `next_at` has come. */
    public function due(Connection $connection): bool
    {
        if (!$this->enabled() || !$connection->pollsLocally()) {
            return false;
        }

        $next = self::time($this->checkpoints->get(self::scope($connection))?->cursor['next_at'] ?? null);

        return $next === null || $next <= $this->clock->now();
    }

    /** @return array<string, mixed> what the run did */
    public function run(Connection $connection): array
    {
        if (!$this->enabled()) {
            return ['skipped' => 'disabled'];
        }

        if (!$connection->pollsLocally()) {
            return ['skipped' => 'polled_elsewhere'];
        }

        $scope = self::scope($connection);
        $checkpoint = $this->checkpoints->get($scope);
        $revision = $checkpoint?->revision ?? 0;
        $now = $this->clock->now();
        $start = self::format($now->modify('-1 day'));
        $cursor = ($checkpoint?->cursor ?? []) + ['paid_since' => $start, 'paid_scan' => null, 'updated_since' => $start, 'scan' => null, 'reconciled_at' => null, 'seed' => ['status' => 0, 'page' => 1], 'seeded_at' => null];
        $receipt = ['events' => 0, 'queued' => [], 'synced' => [], 'pages' => 0, 'seeded' => []];

        try {
            $client = $this->clients->forConnection($connection);

            if ($cursor['seeded_at'] === null) {
                $cursor = $this->seed($connection, $client, $cursor, $receipt);
            }

            [$cursor, $unnamed] = $this->paidEvents($connection, $client, $cursor, $receipt);
            $reconcile = self::time($cursor['reconciled_at']) === null || self::time($cursor['reconciled_at']) <= $now->modify('-1 day');
            $scan = $cursor['scan'] !== null || $unnamed || $reconcile || $this->states->openCount($connection->id(), 'proforma') > 0;

            if ($scan) {
                $cursor = $this->scan($connection, $client, $cursor, $receipt);
            }
        } catch (RateLimited $e) {
            return $this->save($scope, $revision, fn (array $c) => ['next_at' => self::format($now->modify('+' . max(1, $e->retryAfterSeconds) . ' seconds'))] + $c, ['rate_limited' => $e->retryAfterSeconds] + $receipt);
        } catch (ConnectionInactive $e) {
            return ['skipped' => 'connection_' . $e->status] + $receipt;
        } catch (FakturoidException $e) {
            // Back off, so the minute tick does not spend the quota on a failing Fakturoid.
            $this->save($scope, $revision, fn (array $c) => ['next_at' => self::format($now->modify('+' . self::FAILURE_MINUTES . ' minutes'))] + $c, $receipt);

            throw $e;
        }

        // No lease API yet (KR-36): the owner is read again before the cursor moves.
        if (!$this->clients->connections()->get($connection->id())->pollsLocally()) {
            return ['skipped' => 'polled_elsewhere'] + $receipt;
        }

        $pending = $cursor['scan'] !== null || $cursor['paid_scan'] !== null || $cursor['seeded_at'] === null;
        $cursor['next_at'] = self::format($pending ? $now->modify('+1 minute') : $now->modify('+' . $this->interval($connection) . ' minutes'));

        return $this->save($scope, $revision, static fn () => $cursor, $receipt);
    }

    /**
     * A document the package must watch for a payment was issued (a proforma, FK07: call this once its reference
     * is attached): it is tracked at once, and a poll the quota's pace wants sooner than `next_at` is pulled forward.
     */
    public function openDocumentCreated(Connection $connection, int $invoiceId): void
    {
        $target = $this->targets->find($connection, $invoiceId);

        if ($target === null) {
            return;
        }

        $this->states->track($target);

        if (!$this->enabled() || !$connection->pollsLocally()) {
            return;
        }

        $interval = $this->interval($connection);
        $at = $this->clock->now()->modify('+' . $interval . ' minutes');
        $next = self::time($this->checkpoints->get(self::scope($connection))?->cursor['next_at'] ?? null);

        // Never polled, or due sooner anyway: nothing to pull.
        if ($interval >= self::DAY_MINUTES || $next === null || $next <= $at) {
            return;
        }

        $this->checkpoints->locked(self::scope($connection), static function (Checkpoint $c) use ($at): ?array {
            $next = self::time($c->cursor['next_at'] ?? null);

            return $next === null || $next <= $at ? null : ['next_at' => self::format($at)] + $c->cursor;
        });
    }

    /** Minutes to the next poll: the quota's pace while proformas wait and no webhook tells, else a day. */
    public function interval(Connection $connection): int
    {
        $hooked = is_array($connection->config()['webhook'] ?? null);

        return !$hooked && $this->states->openCount($connection->id(), 'proforma') > 0
            ? $this->clients->quota()->pollInterval($connection)
            : self::DAY_MINUTES;
    }

    /**
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $receipt
     * @return array{0: array<string, mixed>, 1: bool} the cursor, and whether some event did not name its invoice
     */
    private function paidEvents(Connection $connection, FakturoidClient $client, array $cursor, array &$receipt): array
    {
        $since = self::time($cursor['paid_since']) ?? $this->clock->now();
        // A pass left unfinished goes on from its page, with its `since`: pages of a fixed `since` do not shift.
        $pass = is_array($cursor['paid_scan']) ? $cursor['paid_scan']
            : ['since' => self::format($since->modify('-' . self::OVERLAP_SECONDS . ' seconds')), 'page' => 1, 'latest' => self::format($since)];
        $latest = self::time($pass['latest']) ?? $since;
        $ids = [];
        $unnamed = false;
        $done = false;

        for ($i = 0; $i < self::PAGES_PER_RUN; $i++) {
            $events = $client->get('events/paid.json', ['since' => $pass['since'], 'page' => (int) $pass['page']])->data;
            $events = is_array($events) ? array_values(array_filter($events, 'is_array')) : [];

            foreach ($events as $event) {
                $receipt['events']++;
                $named = false;

                foreach ((array) ($event['related_objects'] ?? []) as $related) {
                    if (is_array($related) && ($related['type'] ?? null) === 'Invoice' && (int) ($related['id'] ?? 0) > 0) {
                        $ids[] = (int) $related['id'];
                        $named = true;
                    }
                }

                $unnamed = $unnamed || !$named;
                $at = self::time($event['created_at'] ?? null);
                $latest = $at !== null && $at > $latest ? $at : $latest;
            }

            if (count($events) < self::PAGE_SIZE) {
                $done = true;

                break;
            }

            $pass['page'] = (int) $pass['page'] + 1;
        }

        foreach ($this->targets->many($connection, $ids) as $invoiceId => $target) {
            $this->queue->enqueue($connection, $invoiceId);
            $receipt['queued'][] = $invoiceId;
        }

        if ($done) {
            $cursor['paid_since'] = self::format($latest);
            $cursor['paid_scan'] = null;
        } else {
            $cursor['paid_scan'] = ['latest' => self::format($latest)] + $pass;
        }

        return [$cursor, $unnamed];
    }

    /**
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $receipt
     * @return array<string, mixed> the cursor
     */
    private function scan(Connection $connection, FakturoidClient $client, array $cursor, array &$receipt): array
    {
        $now = $this->clock->now();
        $scan = is_array($cursor['scan']) ? $cursor['scan']
            : ['since' => $cursor['updated_since'], 'page' => 1, 'started' => self::format($now), 'reconcile' => self::time($cursor['reconciled_at']) === null || self::time($cursor['reconciled_at']) <= $now->modify('-1 day')];
        $since = self::time($scan['since']) ?? $now;

        for ($i = 0; $i < self::PAGES_PER_RUN; $i++) {
            $rows = $client->get('invoices.json', ['updated_since' => self::format($since->modify('-' . self::OVERLAP_SECONDS . ' seconds')), 'page' => (int) $scan['page']])->data;
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
            $receipt['pages']++;
            $targets = $this->targets->many($connection, array_map(static fn (array $r) => (int) ($r['id'] ?? 0), $rows));

            foreach ($rows as $row) {
                $target = $targets[(int) ($row['id'] ?? 0)] ?? null;

                if ($target === null) {
                    continue;
                }

                // A proforma's payments that differ from its advances: only a fresh detail read records them (FK08), and
                // the index row is not applied, so the proforma is not marked synced before that read has run.
                if (is_array($row['payments'] ?? null) && $target->role === OrderReferences::ROLE_PROFORMA
                    && $this->advances?->needsSync($connection->id(), $target->invoiceId, self::listed($row['payments'], (string) ($row['currency'] ?? '')))) {
                    if (!in_array($target->invoiceId, $receipt['queued'], true)) {
                        $this->queue->enqueue($connection, $target->invoiceId);
                        $receipt['queued'][] = $target->invoiceId;
                    }
                // A row no newer than the state is skipped by apply(); it is not counted, so the reconcile still reads it.
                } elseif (is_array($row['payments'] ?? null) && !isset($this->sync->apply($connection, $target, $row)['skipped'])) {
                    $receipt['synced'][] = $target->invoiceId;
                } elseif (is_array($row['payments'] ?? null) || in_array($target->invoiceId, $receipt['queued'], true)) {
                    continue;
                } elseif (($this->states->find($connection->id(), $target->invoiceId)['remote_updated_at'] ?? null) !== ($row['updated_at'] ?? null)) {
                    $this->queue->enqueue($connection, $target->invoiceId);
                    $receipt['queued'][] = $target->invoiceId;
                }
            }

            if (count($rows) < self::PAGE_SIZE) {
                // Not the newest updated_at seen: pages shift while they are read. Requests take the overlap off.
                $cursor['updated_since'] = self::format(max($since, self::time($scan['started'] ?? null) ?? $since));
                $cursor['scan'] = null;

                if ($scan['reconcile']) {
                    // What the index cannot show (a payment that left updated_at alone) is read from each open document.
                    foreach ([...$this->states->open($connection->id(), self::RECONCILE_BATCH), ...$this->states->checkSettled($connection->id(), self::SETTLED_BATCH)] as $invoiceId) {
                        if (!in_array($invoiceId, $receipt['synced'], true) && !in_array($invoiceId, $receipt['queued'], true)) {
                            $this->queue->enqueue($connection, $invoiceId);
                            $receipt['queued'][] = $invoiceId;
                        }
                    }

                    $cursor['reconciled_at'] = self::format($now);
                }

                return $cursor;
            }

            $scan['page'] = (int) $scan['page'] + 1;
        }

        $cursor['scan'] = $scan;

        return $cursor;
    }

    /**
     * The seed pass: documents of the package still waiting for a payment that have no state yet get one, from the
     * row when it lists payments, else from the job. Each status in turn, PAGES_PER_RUN pages a run.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $receipt
     * @return array<string, mixed> the cursor
     */
    private function seed(Connection $connection, FakturoidClient $client, array $cursor, array &$receipt): array
    {
        $seed = is_array($cursor['seed']) ? $cursor['seed'] : ['status' => 0, 'page' => 1];

        for ($i = 0; $i < self::PAGES_PER_RUN && isset(self::SEED_STATUSES[(int) $seed['status']]); $i++) {
            $status = self::SEED_STATUSES[(int) $seed['status']];
            $unfiltered = (bool) ($seed['unfiltered'] ?? false);

            try {
                $rows = $client->get('invoices.json', ($unfiltered ? [] : ['status' => $status]) + ['page' => (int) $seed['page']])->data;
            } catch (ClientError|ValidationFailed $e) {
                if ($unfiltered) {
                    throw $e;
                }

                // `status` is not a documented filter (A.8): refused, one pass over the whole index takes its place.
                $receipt['seed_unfiltered'] = $e->errorCode;
                $seed = ['status' => 0, 'page' => 1, 'unfiltered' => true];

                continue;
            }

            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
            $targets = $this->targets->many($connection, array_map(static fn (array $r) => (int) ($r['id'] ?? 0), $rows));
            // Rows of another status: the filter was ignored, so this one pass lists every status.
            $unfiltered = $unfiltered || array_filter($rows, static fn (array $r) => is_string($r['status'] ?? null) && $r['status'] !== $status) !== [];

            foreach ($rows as $row) {
                $target = $targets[(int) ($row['id'] ?? 0)] ?? null;

                if ($target === null || (is_string($row['status'] ?? null) && !in_array($row['status'], self::SEED_STATUSES, true))
                    || $this->states->find($connection->id(), $target->invoiceId) !== null) {
                    continue;
                }

                if (is_array($row['payments'] ?? null)) {
                    $this->sync->apply($connection, $target, $row);
                    $receipt['synced'][] = $target->invoiceId;
                } else {
                    $this->states->track($target);
                    $this->queue->enqueue($connection, $target->invoiceId);
                    $receipt['queued'][] = $target->invoiceId;
                }

                $receipt['seeded'][] = $target->invoiceId;
            }

            $seed = count($rows) >= self::PAGE_SIZE ? ['page' => (int) $seed['page'] + 1, 'unfiltered' => $unfiltered] + $seed
                : ['status' => $unfiltered ? count(self::SEED_STATUSES) : (int) $seed['status'] + 1, 'page' => 1];
        }

        $cursor['seed'] = isset(self::SEED_STATUSES[(int) $seed['status']]) ? $seed : null;
        $cursor['seeded_at'] = $cursor['seed'] === null ? self::format($this->clock->now()) : null;

        return $cursor;
    }

    /**
     * Saves the cursor when no other run moved it since it was read.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     * @param array<string, mixed> $receipt
     * @return array<string, mixed>
     */
    private function save(CheckpointScope $scope, int $revision, \Closure $change, array $receipt): array
    {
        $saved = true;
        $this->checkpoints->locked($scope, function (Checkpoint $current) use ($revision, $change, &$saved): ?array {
            if ($current->revision !== $revision) {
                $saved = false;

                return null;
            }

            return $change($current->cursor);
        });

        return $receipt + ['cursor_saved' => $saved];
    }

    /** @return list<array{id: int, tax_document_id: ?int, amount_minor: ?int, paid_on: ?string}> */
    private static function listed(array $payments, string $currency): array
    {
        $out = [];

        foreach ($payments as $payment) {
            if (is_array($payment) && (int) ($payment['id'] ?? 0) > 0) {
                $out[] = ['id' => (int) $payment['id'], 'tax_document_id' => (int) ($payment['tax_document_id'] ?? 0) > 0 ? (int) $payment['tax_document_id'] : null,
                    'amount_minor' => $currency === '' ? null : Decimal::minor($payment['amount'] ?? null, strtoupper($currency)), 'paid_on' => Dates::orNull($payment['paid_on'] ?? null)];
            }
        }

        return $out;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '' || strtotime($value) === false) {
            return null;
        }

        return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    }
}
