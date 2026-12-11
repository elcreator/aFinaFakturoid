<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Refunds\Refunds;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * An operator closes a review item, from aFina's Reviews tab (FakturoidReviewSource) or `fakturoid:reviews`: the same
 * code, so both record the actor and the reason alike.
 *
 * Resolving POSSIBLE_DUPLICATE_REFUND means "both refunds are real": the refund's row is marked `both_real` and the
 * item closed in one transaction, which wakes the delivery parked on it; that delivery corrects the refund under its
 * own correction key (Refunds::handle), so nothing is sent here and a repeat sends nothing twice. Only an item linked
 * to a refund row with a key of its own and a delivery waiting (`on_resolve`) may be resolved; any other is corrected
 * by hand and dismissed. Dismissing it means "a duplicate": nothing is corrected, as before.
 *
 * An item the package can correct itself offers the two decisions as actions (decide()): `duplicate` dismisses it,
 * `both_real` resolves it.
 */
final class ReviewActions
{
    public const DUPLICATE = 'duplicate';
    public const BOTH_REAL = 'both_real';

    public function __construct(private readonly ReviewQueue $reviews, private readonly RefundLog $log)
    {
    }

    /** @throws ReviewException */
    public function resolve(int $id, string $actor, string $reason, bool $requireReason = true): ReviewItem
    {
        $item = $this->openItem($id);

        if ($item->code !== ReviewRequired::POSSIBLE_DUPLICATE_REFUND) {
            return $this->close(fn () => $this->reviews->resolve($id, $actor, $reason, $requireReason));
        }

        $row = $this->decidable($item) ?? throw new ReviewException(Lang::get('review_duplicate_refund_by_hand', ['id' => $id]));
        self::check($actor, $reason, $requireReason);

        return $this->close(fn () => $this->log->transaction(function ($db) use ($row, $item, $actor, $reason, $requireReason): ReviewItem {
            // Still under this item: a concurrent close or replay changed nothing yet.
            $marked = $db->table(RefundLog::TABLE)->where('id', $row->id)->where('status', RefundLog::REVIEW)->where('review_id', $item->id)
                ->update(['status' => RefundLog::PENDING, 'decision' => RefundLog::BOTH_REAL, 'updated_at' => \Carbon\Carbon::now()]);

            if ($marked !== 1) {
                throw new ReviewException(Lang::get('review_not_open', ['id' => $item->id]));
            }

            return $this->reviews->resolve($item->id, $actor, $reason, $requireReason);
        }));
    }

    /** @throws ReviewException */
    public function dismiss(int $id, string $actor, string $reason, bool $requireReason = true): ReviewItem
    {
        $this->openItem($id);

        return $this->close(fn () => $this->reviews->dismiss($id, $actor, $reason, $requireReason));
    }

    /**
     * The decisions an open item offers: `duplicate` and `both_real` for a POSSIBLE_DUPLICATE_REFUND whose refund the
     * package can correct itself, none for any other.
     *
     * @return list<string>
     */
    public function decisions(ReviewItem $item): array
    {
        return $item->isOpen() && $item->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND && $this->decidable($item) !== null
            ? [self::DUPLICATE, self::BOTH_REAL] : [];
    }

    /**
     * Applies one of the item's decisions: `both_real` resolves it (the refund is corrected), `duplicate` dismisses it.
     *
     * @throws ReviewException
     */
    public function decide(int $id, string $action, string $actor, string $reason, bool $requireReason = true): ReviewItem
    {
        $item = $this->openItem($id);

        if (!in_array($action, $this->decisions($item), true)) {
            throw new ReviewException(Lang::get('review_action_not_offered', ['id' => $id]));
        }

        self::check($actor, $reason, $requireReason);

        return $action === self::BOTH_REAL ? $this->resolve($id, $actor, $reason, $requireReason) : $this->dismiss($id, $actor, $reason, $requireReason);
    }

    /** @throws ReviewException */
    private function openItem(int $id): ReviewItem
    {
        $item = $this->reviews->find($id);

        if ($item === null || !$item->isOpen()) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => $id]));
        }

        return $item;
    }

    /** The refund row the duplicate item belongs to, when resolving it may correct that refund. */
    private function decidable(ReviewItem $item): ?object
    {
        if (($item->details['on_resolve'] ?? null) !== Refunds::ON_RESOLVE_CORRECT || preg_match('~^fakturoid_refund:([1-9]\d{0,18})$~', $item->subjectKey, $m) !== 1) {
            return null;
        }

        $row = $this->log->byId((int) $m[1]);

        return $row !== null && (bool) $row->split && $row->status === RefundLog::REVIEW && (string) $row->connection_id === $item->connectionId
            && (int) $row->review_id === $item->id ? $row : null;
    }

    private static function check(string $actor, string $reason, bool $requireReason = true): void
    {
        if (trim($actor) === '' || strlen(trim($actor)) > 64 || ($requireReason && trim($reason) === '')) {
            throw new ReviewException(Lang::get('review_close_options'));
        }
    }

    /**
     * @param \Closure(): ReviewItem $work
     * @throws ReviewException
     */
    private function close(\Closure $work): ReviewItem
    {
        try {
            return $work();
        } catch (ReviewException $e) {
            throw $e;
        } catch (\InvalidArgumentException) {
            throw new ReviewException(Lang::get('review_close_options'));
        } catch (\RuntimeException $e) {
            // ReviewQueue's plain RuntimeException: closed meanwhile. A database error stays what it is.
            if ($e::class !== \RuntimeException::class) {
                throw $e;
            }

            throw new ReviewException(Lang::get('review_not_open', ['id' => '-']));
        }
    }
}
