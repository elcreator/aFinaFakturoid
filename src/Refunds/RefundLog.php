<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Support\Times;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Table `fakturoid_refunds`: each refunded order the package handles, keyed by connection and refund fact, with its
 * correction deadline (RefundDeadlines), where it stands and the operator's reason for one recorded by hand. A row is
 * written before Fakturoid is called and moves on with each outcome; a parked or retried refund stays `pending`.
 */
final class RefundLog
{
    public const TABLE = 'fakturoid_refunds';

    public const PENDING = 'pending';
    public const CORRECTED = 'corrected';
    public const CANCELLED = 'cancelled';
    public const REVIEW = 'review';
    public const RESOLVED = 'resolved';
    public const SKIPPED = 'skipped';

    /** Statuses whose correction may still be due. */
    public const OPEN = [self::PENDING, self::REVIEW];

    /** `decision`: a person resolved the refund's duplicate review as "both refunds are real" (ReviewActions). */
    public const BOTH_REAL = 'both_real';
    /**
     * Before ACC-12fk-b, a person's split of the refund (RefundAllocations). A split is now the `allocation` column alone,
     * kept apart from `both_real`; the migration moved the rows written before.
     */
    public const ALLOCATED = 'allocated';
    /** A person recorded the refund's correction issued by hand (CorrectionAdoptions). */
    public const ADOPTED = 'adopted';
    /** A person documented that no correction is due for the refund (CorrectionAdoptions). */
    public const NOT_DUE = 'not_due';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /** The refund's row, made on first sight; a later sight keeps its day, deadline and reason. */
    public function track(Connection $connection, Refund $refund, string $refundedOn, ?string $dueOn, ?bool $business): object
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'order_source' => substr($refund->commerceSource, 0, 64),
            'order_local_id' => substr($refund->orderLocalId, 0, 191),
            'fact_ref' => substr($refund->factRef, 0, 191),
            'split' => $refund->split,
            'refund_id' => self::refundId($refund->refundId),
            'amount_minor' => $refund->money->amount_minor,
            'currency' => $refund->money->currency,
            'refunded_on' => $refundedOn,
            'due_on' => $dueOn,
            'business_buyer' => $business,
            'status' => self::PENDING,
            'manual' => $refund->manual,
            'reason' => $refund->reason === null ? null : mb_substr($refund->reason, 0, 191),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($connection->id(), $refund->factRef, split: $refund->split);
    }

    /** `$split`: the ref of one order of a refund of several, kept apart from a single-order ref spelled the same. */
    public function find(string $connectionId, string $factRef, ?ConnectionInterface $db = null, bool $split = false): ?object
    {
        return ($db ?? $this->db())->table(self::TABLE)->where('connection_id', $connectionId)->where('fact_ref', substr($factRef, 0, 191))
            ->where('split', $split)->first();
    }

    /** Whether a row was written for this refund: the same order, refund id, amount and currency. */
    public static function holds(object $row, Refund $refund): bool
    {
        return (string) $row->order_source === substr($refund->commerceSource, 0, 64) && (string) $row->order_local_id === substr($refund->orderLocalId, 0, 191)
            && (string) $row->refund_id === self::refundId($refund->refundId) && (int) $row->amount_minor === $refund->money->amount_minor
            && (string) $row->currency === $refund->money->currency;
    }

    /**
     * The refund id as kept in its 64-character column: a longer one as its SHA-256, so two ids sharing their first 64
     * characters never pass for one refund. A row of 0.1.13 or older kept a long id cut short; it no longer matches,
     * so such a refund goes to review instead of being taken for another.
     */
    public static function refundId(string $id): string
    {
        return strlen($id) <= 64 ? $id : hash('sha256', $id);
    }

    public function byId(int $id): ?object
    {
        return $this->db()->table(self::TABLE)->where('id', $id)->first();
    }

    /** The refund of an order corrected by this Fakturoid correction. */
    public function ofCorrection(string $connectionId, string $source, string $localId, int $correctionId): ?object
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('order_source', substr($source, 0, 64))
            ->where('order_local_id', substr($localId, 0, 191))->where('correction_id', $correctionId)->where('status', self::CORRECTED)->first();
    }

    /** What the refunds by hand of an order add up to in a currency, the skipped ones and the fact `$exceptFact` left out. */
    public function manualSum(string $connectionId, string $source, string $localId, string $currency, string $exceptFact): int
    {
        return (int) $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('order_source', substr($source, 0, 64))
            ->where('order_local_id', substr($localId, 0, 191))->where('currency', $currency)->where('manual', true)
            ->where('status', '!=', self::SKIPPED)->where('fact_ref', '!=', substr($exceptFact, 0, 191))->sum('amount_minor');
    }

    /** How many refunds by hand of an order have this amount, the skipped ones left out but the fact `$withFact` counted. */
    public function manualCount(string $connectionId, string $source, string $localId, string $currency, int $amountMinor, string $withFact): int
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('order_source', substr($source, 0, 64))
            ->where('order_local_id', substr($localId, 0, 191))->where('currency', $currency)->where('amount_minor', $amountMinor)->where('manual', true)
            ->where(static fn ($q) => $q->where('status', '!=', self::SKIPPED)->orWhere('fact_ref', substr($withFact, 0, 191)))->count();
    }

    /** @return list<object> the refunds of an order from Finance that asked POSSIBLE_DUPLICATE_REFUND and were not called real or corrected since */
    public function askedAsDuplicate(string $connectionId, string $source, string $localId, string $currency): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('order_source', substr($source, 0, 64))
            ->where('order_local_id', substr($localId, 0, 191))->where('currency', $currency)->where('manual', false)
            ->whereIn('status', [self::REVIEW, self::RESOLVED])->where('review_code', ReviewRequired::POSSIBLE_DUPLICATE_REFUND)->whereNull('decision')
            ->whereNotNull('review_id')->orderBy('id')->get()->all();
    }

    /**
     * A refund by hand of the same order, amount and currency recorded before row `$row`; not a skipped one. One that
     * cancelled the invoice counts too: a person's "duplicate" is what keeps the money from counting twice.
     */
    public function byHandBefore(object $row): ?object
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $row->connection_id)->where('order_source', $row->order_source)
            ->where('order_local_id', $row->order_local_id)->where('currency', $row->currency)->where('amount_minor', $row->amount_minor)->where('manual', true)
            ->where('status', '!=', self::SKIPPED)->where('id', '<', $row->id)->orderBy('id')->first();
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values, ?ConnectionInterface $db = null): void
    {
        ($db ?? $this->db())->table(self::TABLE)->where('id', $id)->update($values + ['updated_at' => Carbon::now()]);
    }

    /**
     * Resolves a row still under review and linked to `$reviewId` (null: to no item), keeping who, when and why; answers
     * false when it was not so any more (another person or pass got there first), and nothing is overwritten. `$zone` is
     * the time zone kept with the decision; null for the website's.
     */
    public function resolve(int $id, ?int $reviewId, ?string $reason, ?string $by, \DateTimeInterface $at, ?string $zone = null, ?string $zoneFrom = null): bool
    {
        $query = $this->db()->table(self::TABLE)->where('id', $id)->where('status', self::REVIEW);
        $query = $reviewId === null ? $query->whereNull('review_id') : $query->where('review_id', $reviewId);

        return $query->update([
            'status' => self::RESOLVED,
            'resolution_reason' => $reason === null || $reason === '' ? null : mb_substr($reason, 0, 191),
            'resolved_by' => $by === null || $by === '' ? null : mb_substr($by, 0, 64),
            'updated_at' => Carbon::now(),
            'resolved_at' => Carbon::instance($at)->utc(), // in UTC as ever, unlike the other columns
        ] + $this->resolution($at, $zone, $zoneFrom)) === 1;
    }

    /**
     * When a refund was resolved in local time, with the seconds and the zone where the table has them.
     *
     * @return array<string, mixed>
     */
    public function resolution(\DateTimeInterface $at, ?string $zone = null, ?string $zoneFrom = null): array
    {
        return Times::columns($this->db(), self::TABLE, 'resolved_at', $at) + Times::zone($this->db(), self::TABLE, 'resolved_zone', $zone, $zoneFrom);
    }

    /** When the row was resolved. Without its seconds: `resolved_at` is in UTC, only NOT_DUE was written in local time. */
    public static function resolvedAt(object $row): ?Carbon
    {
        if (($row->resolved_at ?? null) === null || isset($row->resolved_ts)) {
            return isset($row->resolved_at) ? Carbon::createFromTimestamp((int) $row->resolved_ts) : null;
        }

        return ($row->decision ?? null) === self::NOT_DUE
            ? Times::fixed((object) ['resolved_at' => $row->resolved_at, 'day_zone' => $row->resolved_zone ?? null], 'resolved_at')
            : Carbon::parse((string) $row->resolved_at, 'UTC');
    }

    /**
     * @template T
     * @param \Closure(ConnectionInterface): T $work
     * @return T
     */
    public function transaction(\Closure $work): mixed
    {
        return $this->db()->transaction(fn () => $work($this->db()));
    }

    /** @return list<object> rows whose correction may still be due and has a deadline */
    public function open(int $afterId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->whereIn('status', self::OPEN)->whereNotNull('due_on')->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /** @return list<object> rows under review linked to no item (from before FK09b, and not backfilled): only a person resolves them */
    public function unlinked(int $limit = 200): array
    {
        return $this->db()->table(self::TABLE)->where('status', self::REVIEW)->whereNull('review_id')->orderBy('id')->limit($limit)->get()->all();
    }

    /** @return list<object> rows that left the open set but may still carry a deadline alert */
    public function closedWithAlert(int $afterId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->whereNotIn('status', self::OPEN)->whereNotNull('alerted')->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    public static function subjectKey(object $row): string
    {
        return 'fakturoid_refund:' . $row->id;
    }

    /** Whether the buyer is a business, from the shop's order; null when the shop does not know the order. */
    public static function business(?OrderSnapshot $order): ?bool
    {
        return $order === null ? null : \Elcreator\aFinaFakturoid\Subjects\Buyer::isBusiness($order);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
