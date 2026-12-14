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
 *
 * Three more codes name their resolve and dismiss as actions, because the generic buttons would hide what they do:
 * POSSIBLE_DUPLICATE_PAYMENT held by the capture (`real_payment` lets the payment into Finance, `duplicate` never
 * captures it), CORRECTION_TOTAL_MISMATCH (`accept_total` lets the refund payment be recorded, `no_refund_payment`
 * records none) and PROFORMA_ORDER_CHANGED (`accept_change` only: any close lets payments through, so there is no
 * Dismiss to read as "reject"; not accepting it means cancelling the order).
 */
final class ReviewActions
{
    public const DUPLICATE = 'duplicate';
    public const BOTH_REAL = 'both_real';
    public const REAL_PAYMENT = 'real_payment';
    public const ACCEPT_TOTAL = 'accept_total';
    public const NO_REFUND_PAYMENT = 'no_refund_payment';
    public const ACCEPT_CHANGE = 'accept_change';

    /** Per code, each action and the close it is: true resolves, false dismisses. */
    private const ACTIONS = [
        ReviewRequired::POSSIBLE_DUPLICATE_REFUND => [self::DUPLICATE => false, self::BOTH_REAL => true],
        ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT => [self::REAL_PAYMENT => true, self::DUPLICATE => false],
        ReviewRequired::CORRECTION_TOTAL_MISMATCH => [self::ACCEPT_TOTAL => true, self::NO_REFUND_PAYMENT => false],
        ReviewRequired::PROFORMA_ORDER_CHANGED => [self::ACCEPT_CHANGE => true],
    ];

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
     * The decisions an open item offers (ACTIONS): a POSSIBLE_DUPLICATE_REFUND only when the package can correct its
     * refund itself, a POSSIBLE_DUPLICATE_PAYMENT only when the capture holds it (other sources read neither close).
     *
     * @return list<string>
     */
    public function decisions(ReviewItem $item): array
    {
        $offered = $item->isOpen() && match ($item->code) {
            ReviewRequired::POSSIBLE_DUPLICATE_REFUND => $this->decidable($item) !== null,
            ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT => ($item->details['reason'] ?? null) === 'duplicate' && str_starts_with($item->subjectKey, 'fakturoid_payment:'),
            default => isset(self::ACTIONS[$item->code]),
        };

        return $offered ? array_keys(self::ACTIONS[$item->code]) : [];
    }

    /**
     * Applies one of the item's decisions as the resolve or dismiss it stands for (ACTIONS).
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

        return self::ACTIONS[$item->code][$action] ? $this->resolve($id, $actor, $reason, $requireReason) : $this->dismiss($id, $actor, $reason, $requireReason);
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
