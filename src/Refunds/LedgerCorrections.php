<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * What a Fakturoid correction changes, told to aFina's correction ledger (ACC-12): reserved before it is issued,
 * recorded with its credit note after, blocked when the API cannot issue it, abandoned when Fakturoid refuses it, and
 * settled by the refund that paid it back. The only place that names the kernel's `Documents\Corrections` classes, so
 * an aFina without them never loads it (make() answers null).
 *
 * A correction is keyed by its operation key. A key once abandoned cannot be used again, so a correction asked for
 * again after that takes the next free key (`…/2`, `…/3`, …).
 */
final class LedgerCorrections
{
    public const SOURCE = 'fakturoid';
    public const ACTOR = 'afinafakturoid';
    public const SECOND_UNSUPPORTED = 'second_correction_unsupported';
    public const TYPE_UNSUPPORTED = 'correction_type_unsupported';
    public const ISSUER_REFUSED = 'issuer_refused';
    public const TOTAL_DIFFERS = 'issued_total_differs';
    /** The next key a credit note would be reissued under holds another correction: the reservation stays. */
    public const TARGET_TAKEN = 'reissue_target_exists';
    private const MAX_KEYS = 20;
    private bool $installed = false;
    private readonly bool $applies;
    private readonly bool $reissues;

    /**
     * @param bool|null $applies whether the ledger takes a credit applied to the original itself (aFina's ACC-12s); null: asked
     * @param bool|null $reissues whether the ledger has reissue() (aFina 0.1.85); null: asked
     */
    public function __construct(private readonly CorrectionLedger $ledger, private readonly CorrectionQueries $queries, ?bool $applies = null, ?bool $reissues = null)
    {
        $this->applies = $applies ?? defined(Settlement::class . '::APPLIED');
        $this->reissues = $reissues ?? method_exists(CorrectionLedger::class, 'reissue');
    }

    /** The ledger of this aFina, or null when it has none (before 0.1.81). */
    public static function make(): ?self
    {
        return class_exists(CorrectionLedger::class) ? new self(new CorrectionLedger(), new CorrectionQueries()) : null;
    }

    /** Whether the ledger takes a credit applied to the original itself (`Settlement::APPLIED`, aFina 0.1.84). */
    public function applies(): bool
    {
        return $this->applies;
    }

    /**
     * Whether aFina's migrations made the ledger's tables, asked until they are there. The kernel's own installed()
     * (0.1.85) answers false also when the database cannot be asked, so only its yes is final: a no, like an aFina
     * without it, is settled by reading the ledger, which tells a missing table from a failure.
     */
    public function installed(): bool
    {
        if (!$this->installed && method_exists($this->queries, 'installed')) {
            $this->installed = $this->queries->installed();
        }

        if (!$this->installed) {
            try {
                $this->queries->find('00000000-0000-0000-0000-000000000000');
                $this->installed = true;
            } catch (QueryException $e) {
                if (!self::missingTable($e)) {
                    throw $e;
                }

                return false;
            }
        }

        return true;
    }

    /**
     * Only a table that is not there means the migrations have not run: any other failure (connection, permission)
     * stops the correction rather than issuing it unreserved. SQLSTATE 42S02 (MySQL, MariaDB, SQL Server), 42P01
     * (PostgreSQL); SQLite tells it only in its message.
     */
    public static function missingTable(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['42S02', '42P01'], true) || str_contains($e->getMessage(), 'no such table');
    }

    /**
     * Holds the correction's amount before Fakturoid is asked. The same correction again returns its reservation.
     *
     * @param array<string, array{0: int, 1: int}> $rates signed tax base and VAT per VAT rate, in minor units
     * @param list<array{0: ?string, 1: string, 2: int, 3: int, 4: ?int, 5: ?int}>|null $lines per line of the invoice instead (RefundAllocation)
     * @return array{id: string, key: string}
     * @throws CorrectionException
     */
    public function reserve(string $originalId, string $key, string $currency, array $rates, string $reason, ?array $lines = null): array
    {
        $key = $this->liveKey($originalId, $key);
        $record = $this->ledger->reserve(new Correction($originalId, self::SOURCE, $key, $currency, $lines === null ? self::lines($rates) : self::keyed($lines), reasonCode: $reason));

        return ['id' => $record->id, 'key' => $key];
    }

    /**
     * Holds the rest of the original as a cancellation without lines: the ledger takes everything left. The same key
     * again returns its reservation.
     *
     * @return array{id: string, key: string}
     * @throws CorrectionException
     */
    public function reserveRest(string $originalId, string $key, string $currency, string $reason): array
    {
        $key = $this->liveKey($originalId, $key);
        $record = $this->ledger->reserve(new Correction($originalId, self::SOURCE, $key, $currency, [], Correction::CANCELS, reasonCode: $reason));

        return ['id' => $record->id, 'key' => $key];
    }

    /**
     * Records the issued correction with its credit note. A reservation whose amount the credit note does not match is
     * reissued: abandoned, with the credit note recorded under the next key with what it says.
     *
     * @param array<string, array{0: int, 1: int}> $rates the reserved amounts, used only when the credit note tells none
     * @param string|null $live keyNow() as the caller read it before its own checks; null: read here
     * @return array{id: string, status: string}
     * @throws CorrectionException
     */
    public function record(string $originalId, string $key, string $currency, array $rates, string $documentId, ?string $issuedOn, string $reason, ?array $lines = null, ?string $live = null): array
    {
        $live ??= $this->liveKey($originalId, $key);
        $record = static fn (string $key, array $lines) => new Correction($originalId, self::SOURCE, $key, $currency, $lines,
            documentId: $documentId, issuedOn: $issuedOn, reasonCode: $reason);

        try {
            // The next key counts from the operation's own, so a retry finds the credit note where it is recorded now.
            $stored = $this->issueReserved($originalId, $live, $key, static fn (string $key) => $record($key, []));
        } catch (CorrectionException $e) {
            if ($e->reason !== 'lines_required' || $this->find($originalId, $live) !== null) {
                throw $e;
            }

            $stored = $this->ledger->record($record($live, $lines === null ? self::lines($rates) : self::keyed($lines)));
        }

        return ['id' => $stored->id, 'status' => $stored->status];
    }

    /**
     * Issues the reserved correction under `$key` by the external route: a person issued it outside the API (in
     * Fakturoid's own screens), and `$evidence` names the document. `$relation` is the reservation's.
     * `$base` is the operation's own key when `$key` is one of its next keys.
     *
     * @return array{id: string, status: string}
     * @throws CorrectionException
     */
    public function adopt(string $originalId, string $key, string $currency, string $documentId, ?string $issuedOn, string $evidence, string $actor,
        string $relation = Correction::CORRECTS, string $reason = 'refund', ?string $base = null): array
    {
        $record = static fn (string $key) => new Correction($originalId, self::SOURCE, $key, $currency, [], $relation, documentId: $documentId, issuedOn: $issuedOn,
            route: Correction::EXTERNAL, evidence: $evidence, actor: $actor, reasonCode: $reason);

        // A document within the rounding tolerance of the reservation counts with what it says, as in record().
        $stored = $this->issueReserved($originalId, $key, $base ?? $key, $record);

        return ['id' => $stored->id, 'status' => $stored->status];
    }

    /** The correction still pending under `$key` or one of its next keys, if any. */
    public function pending(string $originalId, string $key): ?CorrectionRecord
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->status === CorrectionRecord::PENDING && self::under($r, $key)) {
                return $r;
            }
        }

        return null;
    }

    /** Every correction still pending under `$key` or one of its next keys, the one its credit note is recorded under first. @return list<CorrectionRecord> */
    public function reserved(string $originalId, string $key): array
    {
        $live = $this->liveKey($originalId, $key);
        $out = array_values(array_filter($this->queries->position($originalId)?->corrections ?? [],
            static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::PENDING && self::under($r, $key)));
        usort($out, static fn (CorrectionRecord $a, CorrectionRecord $b) => ($b->key === $live) <=> ($a->key === $live));

        return $out;
    }

    /**
     * The outcome a person already documented under `$key` or one of its next keys: the correction issued by the
     * external route (adopt()), or abandoned as not due (`$notDue`). Null when there is none.
     */
    public function documented(string $originalId, string $key, string $notDue): ?CorrectionRecord
    {
        $found = null;

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if (self::under($r, $key)
                && (($r->status === CorrectionRecord::ISSUED && $r->route === Correction::EXTERNAL) || ($r->status === CorrectionRecord::ABANDONED && $r->reasonCode === $notDue))) {
                $found = $r;
            }
        }

        return $found;
    }

    /** The API cannot issue the reserved correction: it stays due with `$code` until it is issued outside the API. */
    public function block(string $id, string $code): void
    {
        $this->quietly(fn () => $this->ledger->block($id, $code));
    }

    /** The key the operation's correction is recorded under now. @throws CorrectionException */
    public function keyNow(string $originalId, string $key): string
    {
        return $this->liveKey($originalId, $key);
    }

    /** A person's release: unlike abandon() it tells when the correction is no longer pending. @throws CorrectionException `not_pending` */
    public function release(string $id, string $code): void
    {
        $this->ledger->abandon($id, $code);
    }

    /** Fakturoid refused the reserved correction for sure: what it held is free again. */
    public function abandon(string $id, string $code): void
    {
        $this->quietly(fn () => $this->ledger->abandon($id, $code));
    }

    /**
     * Names the refund that paid the correction back: an aFina refund by its uuid (`external: false`), else money sent
     * back outside aFina that Fakturoid recorded, with `$evidence`. At most what is left to settle; the same ref again
     * returns its settlement. Null when nothing is left.
     *
     * @throws CorrectionException
     */
    public function settle(string $id, bool $external, string $ref, int $amountMinor, string $currency, string $day, ?string $evidence = null): ?string
    {
        $record = $this->queries->find($id) ?? throw new CorrectionException('correction_unknown', "No correction {$id}.");
        $kind = $external ? Settlement::EXTERNAL_REFUND : Settlement::REFUND;

        foreach ($record->settlements as $settlement) {
            // One correction pays back one refund: sent back by hand, it is settled at its adoption or by its payment, not by both.
            if ($settlement->kind === $kind && ($settlement->ref === $ref || ($external && str_starts_with($settlement->ref, 'fakturoid-')))) {
                return $settlement->id;
            }
        }

        $amount = min($amountMinor, abs($record->netMinor) - $record->settledMinor());

        if ($record->status !== CorrectionRecord::ISSUED || $amount <= 0) {
            return null;
        }

        return $this->ledger->settle($id, new Settlement($kind, $ref, $amount, $currency, $day, $evidence, self::ACTOR))->id;
    }

    /** What of the issued correction no settlement covers yet, in minor units, as the ledger holds it now. */
    public function due(string $id): int
    {
        $record = $this->queries->find($id) ?? throw new CorrectionException('correction_unknown', "No correction {$id}.");

        return self::dueOf($record);
    }

    public static function dueOf(CorrectionRecord $record): int
    {
        return $record->status === CorrectionRecord::ISSUED ? max(0, abs($record->netMinor) - $record->settledMinor()) : 0;
    }

    /**
     * Where a person settles the correction by hand: the row of the correction on aFina's Documents tab (aFina 0.1.86),
     * found by the number of the document it corrects. Null when this aFina has no such decision or the number is not known.
     */
    public static function settleLink(string $originalId, string $id): ?string
    {
        $number = class_exists(CorrectionDecisions::class) ? (new DocumentQueries())->find($originalId)?->number : null;

        return $number === null || $number === '' ? null : '?tab=documents&number=' . rawurlencode($number) . '#correction-' . $id;
    }

    /**
     * Applies what is left to settle of the issued credit to the original itself (`Settlement::APPLIED`, aFina's
     * ACC-12s): the credit lowers what the unpaid original still has open, and no money moves. The ledger refuses more
     * than the original has open (`exceeds_open`, `open_unknown`). The same again returns its settlement. Null when this
     * aFina has no such kind or nothing is left.
     *
     * @throws CorrectionException
     */
    public function apply(string $id, string $originalId, string $currency, ?string $day): ?string
    {
        if (!$this->applies) {
            return null;
        }

        $record = $this->queries->find($id) ?? throw new CorrectionException('correction_unknown', "No correction {$id}.");

        foreach ($record->settlements as $settlement) {
            if ($settlement->kind === Settlement::APPLIED && $settlement->ref === $originalId) {
                return $settlement->id;
            }
        }

        $amount = abs($record->netMinor) - $record->settledMinor();

        if ($record->status !== CorrectionRecord::ISSUED || $record->netMinor >= 0 || $amount <= 0) {
            return null;
        }

        return $this->ledger->settle($id, new Settlement(Settlement::APPLIED, $originalId, $amount, $currency, $day, null, self::ACTOR))->id;
    }

    /**
     * What the corrections of the original still counted took of each invoice line they name (RefundAllocation), base and
     * VAT signed as the line; `unknown` when one of them changed an amount without naming its lines. The corrections
     * under `$exceptKey` (and its next keys) are left out: they are the one being checked.
     *
     * @return array{taken: array<string, array{0: int, 1: int}>, unknown: bool}
     */
    public function taken(string $originalId, string $exceptKey): array
    {
        $taken = [];
        $unknown = false;

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->status === CorrectionRecord::ABANDONED || self::under($r, $exceptKey)) {
                continue;
            }

            if ($r->lines === [] && $r->netMinor !== 0) {
                $unknown = true;
            }

            foreach ($r->lines as $line) {
                if ($line->lineKey !== null && str_starts_with($line->lineKey, RefundAllocation::LINE_PREFIX)) {
                    $taken[$line->lineKey] = [($taken[$line->lineKey][0] ?? 0) - $line->baseDeltaMinor, ($taken[$line->lineKey][1] ?? 0) - $line->vatDeltaMinor];
                } elseif ($line->baseDeltaMinor !== 0 || $line->vatDeltaMinor !== 0) {
                    $unknown = true;
                }
            }
        }

        return ['taken' => $taken, 'unknown' => $unknown];
    }

    /**
     * The corrections of the original as aFina's ledger holds them, other than the one under `$exceptKey`.
     *
     * @return list<array{source: string, key: string, status: string, net_minor: int, blocked: ?string, route: string, issued_on: ?string}>
     */
    public function prior(string $originalId, string $exceptKey): array
    {
        $out = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if (!self::under($r, $exceptKey)) {
                $out[] = ['source' => $r->source, 'key' => $r->key, 'status' => $r->status, 'net_minor' => $r->netMinor, 'blocked' => $r->blockedCode,
                    'route' => $r->route, 'issued_on' => $r->issuedOn];
            }
        }

        return $out;
    }

    /** The `$n`th key of the operation `$key`: its own, then `/2`, `/3` and so on. */
    private static function nthKey(string $key, int $n): string
    {
        return $n === 1 ? $key : InvoiceIssuer::key($key . '/' . $n);
    }

    /**
     * Whether the correction is recorded under `$key` or one of its next keys. A next key past the length limit ends in
     * a hash instead of its number, so the prefix alone does not tell it.
     */
    private static function under(CorrectionRecord $r, string $key): bool
    {
        if ($r->source !== self::SOURCE) {
            return false;
        }

        if ($r->key === $key || str_starts_with($r->key, $key . '/')) {
            return true;
        }

        for ($n = 2; $n <= self::MAX_KEYS; $n++) {
            if ($r->key === self::nthKey($key, $n)) {
                return true;
            }
        }

        return false;
    }

    /** The first key of the correction that is free or not abandoned, `$except` left out. */
    private function liveKey(string $originalId, string $key, ?string $except = null): string
    {
        $ours = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE) {
                $ours[$r->key] = $r->status;
            }
        }

        for ($n = 1; $n <= self::MAX_KEYS; $n++) {
            $candidate = self::nthKey($key, $n);

            if ($candidate !== $except && ($ours[$candidate] ?? null) !== CorrectionRecord::ABANDONED) {
                return $candidate;
            }
        }

        throw new CorrectionException('conflict', "Correction {$key} was abandoned " . self::MAX_KEYS . ' times.');
    }

    /**
     * Records the issued correction under `$live`. When its document says another amount than is reserved there, the
     * reservation is reissued under the next key of `$base`, both in one transaction, so the amount is never free in
     * between and a refusal leaves the reservation as it was. A document recorded under one of those keys already (a
     * repeat, or another worker's) is that correction.
     *
     * @param \Closure(string): Correction $correction the correction under a key
     * @throws CorrectionException TARGET_TAKEN when the next key holds another correction, and what the ledger refuses
     */
    private function issueReserved(string $originalId, string $live, string $base, \Closure $correction): CorrectionRecord
    {
        try {
            return $this->ledger->record($correction($live));
        } catch (CorrectionException $e) {
            if (($done = $this->recorded($originalId, $base, $correction($live))) !== null) {
                return $done;
            }

            $pending = $this->find($originalId, $live);

            if ($e->reason !== 'document_mismatch' || $pending?->status !== CorrectionRecord::PENDING) {
                throw $e;
            }
        }

        $next = $this->liveKey($originalId, $base, $live);

        try {
            return $this->reissues ? $this->ledger->reissue($pending->id, self::TOTAL_DIFFERS, $correction($next))[1]
                : $this->swap($originalId, $pending->id, $correction($live), $correction($next));
        } catch (CorrectionException $e) {
            // Another worker may have reissued it meanwhile.
            if (($done = $this->recorded($originalId, $base, $correction($next))) !== null) {
                return $done;
            }

            throw $e->reason === 'conflict' && $this->find($originalId, $next) !== null
                ? new CorrectionException(self::TARGET_TAKEN, "Correction {$next} is recorded already; the reservation {$live} is kept.") : $e;
        }
    }

    /**
     * reissue() for an aFina without it (before 0.1.85). The first statement of the transaction is the ledger's lock of
     * the original (record() takes it before it reads), so what the steps after read is what other workers committed.
     */
    private function swap(string $originalId, string $pendingId, Correction $reserved, Correction $next): CorrectionRecord
    {
        return DB::connection()->transaction(function () use ($originalId, $pendingId, $reserved, $next): CorrectionRecord {
            try {
                return $this->ledger->record($reserved);
            } catch (CorrectionException $e) {
                if ($e->reason !== 'document_mismatch') {
                    throw $e;
                }
            }

            if ($this->find($originalId, $next->key) !== null) {
                throw new CorrectionException('conflict', "Correction {$next->key} is recorded already.");
            }

            $this->ledger->abandon($pendingId, self::TOTAL_DIFFERS);

            return $this->ledger->record($next);
        });
    }

    /** The issued correction the document of `$c` stands for under `$base` or one of its next keys, if any. */
    private function recorded(string $originalId, string $base, Correction $c): ?CorrectionRecord
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->status === CorrectionRecord::ISSUED && $r->documentId === $c->documentId && $r->relation === $c->relation
                && $r->currency === $c->currency && self::under($r, $base)) {
                return $r;
            }
        }

        return null;
    }

    private function find(string $originalId, string $key): ?CorrectionRecord
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE && $r->key === $key) {
                return $r;
            }
        }

        return null;
    }

    /** A correction no longer pending (issued meanwhile, or by the outside route) keeps its state. */
    private function quietly(\Closure $move): void
    {
        try {
            $move();
        } catch (CorrectionException $e) {
            if ($e->reason !== 'not_pending') {
                throw $e;
            }
        }
    }

    /**
     * @param list<array{0: ?string, 1: string, 2: int, 3: int, 4: ?int, 5: ?int}> $lines
     * @return list<CorrectionLine>
     */
    private static function keyed(array $lines): array
    {
        return array_map(static fn (array $l) => new CorrectionLine($l[1], $l[2], $l[3], lineKey: $l[0], originalBaseMinor: $l[4], originalVatMinor: $l[5]), $lines);
    }

    /**
     * @param array<string, array{0: int, 1: int}> $rates
     * @return list<CorrectionLine>
     */
    private static function lines(array $rates): array
    {
        $lines = [];

        foreach ($rates as $rate => [$base, $vat]) {
            if ($base !== 0 || $vat !== 0) {
                $lines[] = new CorrectionLine((string) $rate, $base, $vat);
            }
        }

        return $lines;
    }
}
