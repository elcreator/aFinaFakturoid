<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Illuminate\Database\QueryException;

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
    private const MAX_KEYS = 20;
    private bool $installed = false;

    public function __construct(private readonly CorrectionLedger $ledger, private readonly CorrectionQueries $queries)
    {
    }

    /** The ledger of this aFina, or null when it has none (before 0.1.81). */
    public static function make(): ?self
    {
        return class_exists(CorrectionLedger::class) ? new self(new CorrectionLedger(), new CorrectionQueries()) : null;
    }

    /** Whether aFina's migrations made the ledger's tables: asked through the ledger, until they are there. */
    public function installed(): bool
    {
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
    private static function missingTable(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['42S02', '42P01'], true) || str_contains($e->getMessage(), 'no such table');
    }

    /**
     * Holds the correction's amount before Fakturoid is asked. The same correction again returns its reservation.
     *
     * @param array<string, array{0: int, 1: int}> $rates signed tax base and VAT per VAT rate, in minor units
     * @return array{id: string, key: string}
     * @throws CorrectionException
     */
    public function reserve(string $originalId, string $key, string $currency, array $rates, string $reason): array
    {
        $key = $this->liveKey($originalId, $key);
        $record = $this->ledger->reserve(new Correction($originalId, self::SOURCE, $key, $currency, self::lines($rates), reasonCode: $reason));

        return ['id' => $record->id, 'key' => $key];
    }

    /**
     * Records the issued correction with its credit note. A reservation whose amount the credit note does not match is
     * abandoned, and the credit note is recorded under the next key with what it says.
     *
     * @param array<string, array{0: int, 1: int}> $rates the reserved amounts, used only when the credit note tells none
     * @return array{id: string, status: string}
     * @throws CorrectionException
     */
    public function record(string $originalId, string $key, string $currency, array $rates, string $documentId, ?string $issuedOn, string $reason): array
    {
        $live = $this->liveKey($originalId, $key);
        $record = static fn (string $key, array $lines) => new Correction($originalId, self::SOURCE, $key, $currency, $lines,
            documentId: $documentId, issuedOn: $issuedOn, reasonCode: $reason);

        try {
            $stored = $this->ledger->record($record($live, []));
        } catch (CorrectionException $e) {
            $pending = $this->find($originalId, $live);

            if ($e->reason === 'lines_required' && $pending === null) {
                $stored = $this->ledger->record($record($live, self::lines($rates)));
            } elseif ($e->reason === 'document_mismatch' && $pending?->status === CorrectionRecord::PENDING) {
                $this->ledger->abandon($pending->id, self::TOTAL_DIFFERS);
                // From the operation's own key, so a retry finds the credit note where it is recorded now.
                $stored = $this->ledger->record($record($this->liveKey($originalId, $key), []));
            } else {
                throw $e;
            }
        }

        return ['id' => $stored->id, 'status' => $stored->status];
    }

    /** The API cannot issue the reserved correction: it stays due with `$code` until it is issued outside the API. */
    public function block(string $id, string $code): void
    {
        $this->quietly(fn () => $this->ledger->block($id, $code));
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
            if ($settlement->kind === $kind && $settlement->ref === $ref) {
                return $settlement->id;
            }
        }

        $amount = min($amountMinor, abs($record->netMinor) - $record->settledMinor());

        if ($record->status !== CorrectionRecord::ISSUED || $amount <= 0) {
            return null;
        }

        return $this->ledger->settle($id, new Settlement($kind, $ref, $amount, $currency, $day, $evidence, self::ACTOR))->id;
    }

    /** The first key of the correction that is free or not abandoned. */
    private function liveKey(string $originalId, string $key): string
    {
        $ours = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE) {
                $ours[$r->key] = $r->status;
            }
        }

        for ($n = 1; $n <= self::MAX_KEYS; $n++) {
            $candidate = $n === 1 ? $key : InvoiceIssuer::key($key . '/' . $n);

            if (($ours[$candidate] ?? null) !== CorrectionRecord::ABANDONED) {
                return $candidate;
            }
        }

        throw new CorrectionException('conflict', "Correction {$key} was abandoned " . self::MAX_KEYS . ' times.');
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
