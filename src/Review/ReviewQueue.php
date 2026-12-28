<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Http\Redactor;
use Elcreator\aFinaFakturoid\Support\Times;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The manual review queue (spec §20.3, table `fakturoid_reviews`): one open item per connection, code and subject;
 * raising it again bumps its count. Closing it (resolved or dismissed) keeps the row and frees the slot, so the same
 * problem coming back later opens a new item.
 *
 * Details hold ids, counts and field names only. Anything else is dropped on the way in: keys that name personal
 * data, nested structures, long strings; email addresses are masked.
 */
final class ReviewQueue
{
    public const TABLE = 'fakturoid_reviews';


    public const MAX_DETAILS = 20;

    /** Detail keys that name personal data, whatever the caller meant. */
    private const PERSONAL = '~(e-?mail|name|phone|street|address|city|zip|postcode)~i';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /** @param array<string, mixed> $details ids and field names only (see the class comment) */
    public function raise(string $connectionId, string $environment, string $code, string $subjectKey, array $details = []): ReviewItem
    {
        if (preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) !== 1) {
            throw new \InvalidArgumentException('A review code is 3 to 64 upper-case letters, digits and underscores.');
        }

        if ($subjectKey === '' || strlen($subjectKey) > 128 || $connectionId === '' || strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A review needs a connection id and a subject key of at most 128 bytes.');
        }

        $now = Carbon::now();
        $changed = Times::columns($this->db(), self::TABLE, 'updated_at', $now);
        $json = json_encode(self::safeDetails($details), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $open = $this->openQuery($connectionId, $code, $subjectKey);

        // insertOrIgnore: a duplicate must not abort a caller's transaction on PostgreSQL (inbound sync raises inside one).
        if ($this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connectionId,
            'environment' => $environment,
            'code' => $code,
            'subject_key' => $subjectKey,
            'details' => $json,
            'count' => 1,
            'status' => ReviewItem::OPEN,
            'open_marker' => true,
        ] + Times::columns($this->db(), self::TABLE, 'created_at', $now) + $changed + Times::zone($this->db(), self::TABLE)) === 1) {
            return self::hydrate($open->clone()->first() ?? throw new \RuntimeException('The review item was not stored.'));
        }

        // Already open: count the repeat on that item, which keeps the zone it was raised in.
        $row = $open->clone()->first();

        if ($row !== null) {
            $changed['updated_at'] = Times::inZoneOf($row, $changed['updated_at']);
            $open->clone()->update(['count' => DB::raw('count + 1'), 'details' => $json] + $changed);
            $row = $open->first();
        }

        // Closed between the insert and the update: open a new one.
        return $row !== null ? self::hydrate($row) : $this->raise($connectionId, $environment, $code, $subjectKey, $details);
    }

    /**
     * Records the review of a failure and ends the delivery that met it: succeeded with `{review, review_id}`, as
     * nothing more can happen automatically (spec §20.3). Redelivering after the fix runs the delivery again.
     */
    public function settle(ReviewRequired $error, Connection $connection): DeliveryOutcome
    {
        $item = $this->raiseFor($error, $connection);

        return DeliveryOutcome::succeeded(['review' => $error->errorCode, 'review_id' => $item->id]);
    }

    /** The item of a failure: the one already raised for it (ReviewRequired::$reviewId), else a new one. */
    public function raiseFor(ReviewRequired $error, Connection $connection): ReviewItem
    {
        $item = $error->reviewId !== null ? $this->find($error->reviewId) : null;

        return $item ?? $this->raise($connection->id(), $connection->environment(), $error->errorCode, $error->subjectKey, $error->details);
    }

    public function resolve(int $id, string $actorId, string $reason, bool $requireReason = true): ReviewItem
    {
        return $this->close($id, ReviewItem::RESOLVED, $actorId, $reason, $requireReason);
    }

    /** Like resolve(), and keeps `$note` (safe details) on the item, so it outlives the action's result. */
    public function resolveNoted(int $id, string $actorId, string $reason, bool $requireReason, array $note): ReviewItem
    {
        return $this->db()->transaction(function () use ($id, $actorId, $reason, $requireReason, $note): ReviewItem {
            $item = $this->close($id, ReviewItem::RESOLVED, $actorId, $reason, $requireReason);
            $this->db()->table(self::TABLE)->where('id', $id)->update(['details' => json_encode(self::safeDetails($note + $item->details), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            return $this->find($id) ?? $item;
        });
    }

    /**
     * Resolves several items in one transaction: every row is locked and closed before the first wake takes the
     * signal counter, so a concurrent close of one of them cannot deadlock against this one. Items no longer open
     * (closed meanwhile) are skipped.
     *
     * @param array<int, string> $reasons reason by item id
     * @return list<int> the ids closed
     */
    public function resolveAll(array $reasons, string $actorId): array
    {
        if ($reasons === []) {
            return [];
        }

        foreach ($reasons as $reason) {
            self::checkClose($actorId, $reason);
        }

        return $this->db()->transaction(function () use ($reasons, $actorId): array {
            $ids = array_map('intval', $this->db()->table(self::TABLE)->whereIn('id', array_keys($reasons))->where('status', ReviewItem::OPEN)
                ->orderBy('id')->lockForUpdate()->pluck('id')->all());

            foreach ($ids as $id) {
                $this->markClosed($id, ReviewItem::RESOLVED, $actorId, $reasons[$id]);
            }

            foreach ($ids as $id) {
                Parking::wakeKey($this->db(), Subject::of(self::subject($id))->key(), Carbon::now());
            }

            return $ids;
        });
    }

    public function dismiss(int $id, string $actorId, string $reason, bool $requireReason = true): ReviewItem
    {
        return $this->close($id, ReviewItem::DISMISSED, $actorId, $reason, $requireReason);
    }

    /** @return array{source: string, entity_type: string, entity_id: string} the subject a delivery waiting for the item parks on */
    public static function subject(int $id): array
    {
        return ['source' => 'afinafakturoid', 'entity_type' => 'fakturoid_review', 'entity_id' => (string) $id];
    }

    public function find(int $id): ?ReviewItem
    {
        $row = $this->db()->table(self::TABLE)->where('id', $id)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /** Whether an item of the code was ever raised on the subject, open, resolved or dismissed. */
    public function exists(string $connectionId, string $code, string $subjectKey): bool
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('code', $code)->where('subject_key', $subjectKey)->exists();
    }

    /** The open item of a connection, code and subject, if any. */
    public function findOpen(string $connectionId, string $code, string $subjectKey): ?ReviewItem
    {
        $row = $this->openQuery($connectionId, $code, $subjectKey)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /** @return list<int> ids of the items of a connection, code and subject raised since `$since` (its second included; null: ever), oldest first */
    public function idsSince(string $connectionId, string $code, string $subjectKey, ?\DateTimeInterface $since): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('code', $code)->where('subject_key', $subjectKey)
            ->orderBy('id')->get()
            // In the hour the clocks repeat the later moment counts, so an item already raised is not raised again.
            ->filter(static fn (object $row) => $since === null || Times::fixed($row, 'created_at', Times::LATER)?->getTimestamp() >= $since->getTimestamp())
            ->map(static fn (object $row) => (int) $row->id)->values()->all();
    }

    /** The latest closed (resolved or dismissed) item of a connection, code and subject, if any. */
    public function lastClosed(string $connectionId, string $code, string $subjectKey): ?ReviewItem
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('code', $code)->where('subject_key', $subjectKey)
            ->where('status', '!=', ReviewItem::OPEN)->orderByDesc('id')->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Open items oldest first, one page after `$afterId`.
     *
     * @return list<ReviewItem>
     */
    public function open(?string $connectionId = null, ?string $code = null, int $limit = 50, int $afterId = 0): array
    {
        return $this->db()->table(self::TABLE)
            ->where('status', ReviewItem::OPEN)
            ->when($connectionId !== null, static fn ($q) => $q->where('connection_id', $connectionId))
            ->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)))
            ->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * Open items of all connections oldest first, `$limit` after the first `$offset` (the operator's inbox pages).
     *
     * @return list<ReviewItem>
     */
    public function openPage(int $offset, int $limit, ?string $code = null): array
    {
        return $this->db()->table(self::TABLE)->where('status', ReviewItem::OPEN)
            ->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->orderBy('id')->offset(max(0, $offset))->limit(max(1, min(500, $limit)))
            ->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /** Open items of all connections, only those raised at or after `$since` when given. */
    /** Open items of one connection per code, counted in the database (no page limit). @return array<string, int> */
    public function openCountsByCode(string $connectionId): array
    {
        $counts = [];

        foreach ($this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('status', ReviewItem::OPEN)
            ->selectRaw('code, COUNT(*) AS n')->groupBy('code')->orderBy('code')->get() as $row) {
            $counts[(string) $row->code] = (int) $row->n;
        }

        return $counts;
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        $open = fn () => $this->db()->table(self::TABLE)->where('status', ReviewItem::OPEN);

        if ($since === null) {
            return $open()->count();
        }

        if (!Times::has($this->db(), self::TABLE, 'created_ts')) {
            return $open()->where('created_at', '>=', Carbon::instance($since)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s'))->count();
        }

        // Without seconds the local time counts, in the row's zone; of two moments the later one, so none is missed.
        $older = $open()->whereNull('created_ts')->get(['created_at', 'created_ts', 'day_zone'])
            ->filter(static fn (object $row) => Times::read($row, 'created_at', Times::LATER)?->getTimestamp() >= $since->getTimestamp());

        return $open()->where('created_ts', '>=', $since->getTimestamp())->count() + $older->count();
    }

    /** @return list<ReviewItem> open items about one subject, such as an order */
    public function openFor(string $connectionId, string $subjectKey): array
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)->where('subject_key', $subjectKey)->where('status', ReviewItem::OPEN)
            ->orderBy('id')->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * What may be stored as details: scalars and short lists of scalars under keys that do not name personal data,
     * strings cut to 200 characters with email addresses masked, at most MAX_DETAILS keys.
     *
     * @param array<array-key, mixed> $details
     * @return array<string, scalar|list<scalar>|null>
     */
    public static function safeDetails(array $details): array
    {
        $safe = [];

        foreach ($details as $key => $value) {
            if (!is_string($key) || preg_match(self::PERSONAL, $key) === 1 || count($safe) >= self::MAX_DETAILS) {
                continue;
            }

            if (is_array($value) && array_is_list($value) && array_filter($value, static fn ($v) => !is_scalar($v) && $v !== null) === []) {
                $safe[$key] = array_map(self::scalar(...), array_slice($value, 0, 20));
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = self::scalar($value);
            }
        }

        return $safe;
    }

    private static function scalar(mixed $value): mixed
    {
        return is_string($value) ? Redactor::text($value, [], 200) : $value;
    }

    private function close(int $id, string $status, string $actorId, string $reason, bool $requireReason = true): ReviewItem
    {
        self::checkClose($actorId, $reason, $requireReason);

        // The close and its wake commit together. The wake also leaves a signal (aFina 0.1.34), so a delivery that
        // raised the item in a run still going parks due at once. A caller that publishes in the same transaction
        // publishes before closing: the wake holds the signal counter to the commit.
        $this->db()->transaction(function () use ($id, $status, $actorId, $reason): void {
            if ($this->markClosed($id, $status, $actorId, $reason) !== 1) {
                throw new \RuntimeException("Review item {$id} does not exist or is not open.");
            }

            Parking::wakeKey($this->db(), Subject::of(self::subject($id))->key(), Carbon::now());
        });

        return $this->find($id) ?? throw new \RuntimeException("Review item {$id} disappeared.");
    }

    private static function checkClose(string $actorId, string $reason, bool $requireReason = true): void
    {
        $actorId = trim($actorId);

        if ($actorId === '' || strlen($actorId) > 64 || ($requireReason && trim($reason) === '')) {
            throw new \InvalidArgumentException('Closing a review item needs an operator id (1 to 64 bytes) and a reason.');
        }
    }

    private function markClosed(int $id, string $status, string $actorId, string $reason): int
    {
        $row = $this->db()->table(self::TABLE)->where('id', $id)->where('status', ReviewItem::OPEN)->first();

        if ($row === null) {
            return 0;
        }

        $changed = Times::columns($this->db(), self::TABLE, 'updated_at', Carbon::now());

        // Without seconds the time it was raised is read in the zone of the row, which stays then.
        if (isset($row->day_zone) && !isset($row->created_ts)) {
            $changed['updated_at'] = Times::inZoneOf($row, $changed['updated_at']);
        } else {
            $changed += Times::zone($this->db(), self::TABLE);
        }

        return $this->db()->table(self::TABLE)->where('id', $id)->where('status', ReviewItem::OPEN)->update([
            'status' => $status,
            'open_marker' => null,
            'resolved_by' => trim($actorId),
            'reason' => trim($reason) === '' ? null : Redactor::text(trim($reason), [], 500),
        ] + $changed);
    }

    private function openQuery(string $connectionId, string $code, string $subjectKey): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)->where('code', $code)->where('subject_key', $subjectKey)->where('status', ReviewItem::OPEN);
    }

    private static function hydrate(object $row): ReviewItem
    {
        $details = is_string($row->details) ? json_decode($row->details, true) : null;

        return new ReviewItem(
            (int) $row->id,
            (string) $row->connection_id,
            (string) $row->environment,
            (string) $row->code,
            (string) $row->subject_key,
            is_array($details) ? $details : [],
            (int) $row->count,
            (string) $row->status,
            $row->resolved_by === null ? null : (string) $row->resolved_by,
            $row->reason === null ? null : (string) $row->reason,
            (string) $row->created_at,
            (string) $row->updated_at,
            Times::fixed($row, 'created_at')?->getTimestamp(),
            // The later one: a worker of an older version may have closed the item without the seconds.
            Times::read($row, 'updated_at', Times::LATER)?->getTimestamp(),
            isset($row->day_zone) ? (string) $row->day_zone : null,
            isset($row->day_zone_from) ? (string) $row->day_zone_from : null,
        );
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
