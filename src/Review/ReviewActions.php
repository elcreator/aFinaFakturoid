<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\RefundAllocations;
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
 *
 * A refund the package cannot split over the invoice's lines by itself (RefundAllocations::CODES) offers `allocate`,
 * with the amount per line as its input: first answered with the proposed correction and its code, then, given again
 * with that code, stored and resolved, which wakes the refund's delivery; and `by_hand`, which dismisses it and issues
 * nothing (the person corrects it in Fakturoid).
 *
 * A refund's correction Fakturoid does not take as a second one, or the rest of a cancelled order's unpaid invoice
 * after a partial correction (CORRECTION_EXISTS with a correction the ledger holds blocked, CorrectionAdoptions), stays
 * open until its outcome is documented: `record_external` takes the Fakturoid
 * document a person issued by hand (its id as input), `no_correction_due` abandons the reservation with a reason.
 * Resolve and Dismiss are refused for it. A credit note that stands in Fakturoid while aFina's ledger refuses it
 * (CORRECTION_NOT_RECORDED) offers the same two under the same rules; `no_correction_due` leaves the document standing.
 *
 * An agent may look and get a split proposed, but only a person confirms a split or documents a correction's outcome
 * (people()), whatever aFina's own action flags can say.
 */
final class ReviewActions
{
    public const DUPLICATE = 'duplicate';
    public const BOTH_REAL = 'both_real';
    public const REAL_PAYMENT = 'real_payment';
    public const ACCEPT_TOTAL = 'accept_total';
    public const NO_REFUND_PAYMENT = 'no_refund_payment';
    public const ACCEPT_CHANGE = 'accept_change';
    public const ALLOCATE = 'allocate';
    public const BY_HAND = 'by_hand';
    public const INPUT_ALLOCATION = 'allocation';
    public const INPUT_CONFIRMATION = 'confirmation';
    public const RECORD_EXTERNAL = 'record_external';
    public const NO_CORRECTION_DUE = 'no_correction_due';
    public const INPUT_DOCUMENT = 'document';

    /** Decisions that document what a customer is owed: for a person with aFina's refund permission. */
    public const CORRECTION_OUTCOMES = [self::RECORD_EXTERNAL, self::NO_CORRECTION_DUE];

    /** How aFina names the actor of its agent tools (Access::actorId()). */
    private const AGENT = 'mcp:';

    /** Per code, each action and the close it is: true resolves, false dismisses. */
    private const ACTIONS = [
        ReviewRequired::POSSIBLE_DUPLICATE_REFUND => [self::DUPLICATE => false, self::BOTH_REAL => true],
        ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT => [self::REAL_PAYMENT => true, self::DUPLICATE => false],
        ReviewRequired::CORRECTION_TOTAL_MISMATCH => [self::ACCEPT_TOTAL => true, self::NO_REFUND_PAYMENT => false],
        ReviewRequired::PROFORMA_ORDER_CHANGED => [self::ACCEPT_CHANGE => true],
        ReviewRequired::REFUND_MIXED_RATES => [self::ALLOCATE => true, self::BY_HAND => false],
        ReviewRequired::REFUND_LINE_UNKNOWN => [self::ALLOCATE => true, self::BY_HAND => false],
        ReviewRequired::REFUND_LINE_AMBIGUOUS => [self::ALLOCATE => true, self::BY_HAND => false],
        ReviewRequired::REFUND_ALLOCATION_CHANGED => [self::ALLOCATE => true, self::BY_HAND => false],
        ReviewRequired::CORRECTION_NOT_RECORDED => [self::RECORD_EXTERNAL => true, self::NO_CORRECTION_DUE => false],
        ReviewRequired::CORRECTION_EXISTS => [self::RECORD_EXTERNAL => true, self::NO_CORRECTION_DUE => false],
    ];

    public function __construct(private readonly ReviewQueue $reviews, private readonly RefundLog $log, private readonly ?RefundAllocations $allocations = null,
        private readonly ?CorrectionAdoptions $adoptions = null)
    {
    }

    /** @throws ReviewException */
    public function resolve(int $id, string $actor, string $reason, bool $requireReason = true): ReviewItem
    {
        $item = $this->openItem($id);

        // A split is resolved only with its amounts (decideWithInputs()), a blocked correction only with its outcome.
        if ($this->allocatable($item) !== null) {
            throw new ReviewException(Lang::get('review_allocation_needs_amounts', ['id' => $id]));
        }

        if ($this->blocked($item) !== null) {
            throw new ReviewException(Lang::get('review_correction_needs_outcome', ['id' => $id]));
        }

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
        if ($this->blocked($this->openItem($id)) !== null) {
            throw new ReviewException(Lang::get('review_correction_needs_outcome', ['id' => $id]));
        }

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
            ReviewRequired::REFUND_MIXED_RATES, ReviewRequired::REFUND_LINE_UNKNOWN, ReviewRequired::REFUND_LINE_AMBIGUOUS,
            ReviewRequired::REFUND_ALLOCATION_CHANGED => $this->allocatable($item) !== null,
            ReviewRequired::CORRECTION_EXISTS, ReviewRequired::CORRECTION_NOT_RECORDED => $this->blocked($item) !== null,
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

        if ($action === self::ALLOCATE) {
            throw new ReviewException(Lang::get('review_allocation_needs_amounts', ['id' => $id]));
        }

        if ($action === self::RECORD_EXTERNAL) {
            throw new ReviewException(Lang::get('review_adopt_document_id'));
        }

        if ($action === self::NO_CORRECTION_DUE) {
            self::people($actor);
            $blocked = $this->blocked($item) ?? throw new ReviewException(Lang::get('review_action_not_offered', ['id' => $id]));

            return $this->close(fn () => $this->adoptions->abandon($item, $blocked, $actor, $reason));
        }

        return self::ACTIONS[$item->code][$action] ? $this->resolve($id, $actor, $reason, $requireReason) : $this->dismiss($id, $actor, $reason, $requireReason);
    }

    /**
     * Like decide(), with the values the person filled in: `allocate` takes `allocation` (`<line>=<amount>; …`) and,
     * to confirm the proposal it answered, `confirmation` (RefundAllocations::confirm()).
     *
     * @param array<string, string|bool> $inputs
     * @throws ReviewException
     */
    public function decideWithInputs(int $id, string $action, string $actor, string $reason, array $inputs, bool $requireReason = true): ReviewItem
    {
        if ($action === self::RECORD_EXTERNAL) {
            self::people($actor);
            $item = $this->openItem($id);
            $blocked = $this->blocked($item) ?? throw new ReviewException(Lang::get('review_action_not_offered', ['id' => $id]));
            $document = $inputs[self::INPUT_DOCUMENT] ?? '';

            return $this->close(fn () => $this->adoptions->adopt($item, $blocked, is_string($document) ? $document : '', $actor, $reason, $requireReason));
        }

        if ($action !== self::ALLOCATE) {
            return $this->decide($id, $action, $actor, $reason, $requireReason);
        }

        $item = $this->openItem($id);
        $row = $this->allocatable($item) ?? throw new ReviewException(Lang::get('review_action_not_offered', ['id' => $id]));
        self::check($actor, $reason, $requireReason);
        $text = $inputs[self::INPUT_ALLOCATION] ?? '';

        if (!is_string($text) || trim($text) === '') {
            throw new ReviewException(Lang::get('review_allocation_needs_amounts', ['id' => $id]));
        }

        $code = $inputs[self::INPUT_CONFIRMATION] ?? '';

        if (is_string($code) && trim($code) !== '') {
            self::people($actor);
        }

        return $this->close(fn () => $this->allocations->confirm($item, $row, $text, is_string($code) ? $code : '', $actor, $reason, $requireReason));
    }

    /**
     * The refund row an open split review belongs to, when the package can correct the refund itself once split: a
     * delivery waits for the item (`on_resolve`), or a refund by hand, whose command is run again.
     */
    public function allocatable(ReviewItem $item): ?object
    {
        if ($this->allocations === null || !in_array($item->code, RefundAllocations::CODES, true) || ($item->details['on_resolve'] ?? null) !== Refunds::ON_RESOLVE_ALLOCATE
            || preg_match('~^fakturoid_refund:([1-9]\d{0,18})$~', $item->subjectKey, $m) !== 1) {
            return null;
        }

        $row = $this->log->byId((int) $m[1]);

        return $row !== null && $row->status === RefundLog::REVIEW && (string) $row->connection_id === $item->connectionId && (int) $row->review_id === $item->id ? $row : null;
    }

    /** @return array{correction: string, amount_minor: int, due_minor: int, currency: string, link: ?string}|null how the item's adopted correction is settled now */
    public function settlement(ReviewItem $item): ?array
    {
        return $this->adoptions?->settlement($item);
    }

    /** @throws ReviewException */
    private static function people(string $actor): void
    {
        if (str_starts_with($actor, self::AGENT)) {
            throw new ReviewException(Lang::get('review_people_only'));
        }
    }

    /** @return array<string, mixed>|null the correction the item holds until its outcome is documented (CorrectionAdoptions::blocked()) */
    private function blocked(ReviewItem $item): ?array
    {
        return in_array($item->code, [ReviewRequired::CORRECTION_EXISTS, ReviewRequired::CORRECTION_NOT_RECORDED], true) ? $this->adoptions?->blocked($item) : null;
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

        // Its own correction key: an order of a refund of several, or a shop refund that may repeat one by hand.
        return $row !== null && ((bool) $row->split || ($item->details['by_hand'] ?? null) === true) && $row->status === RefundLog::REVIEW && (string) $row->connection_id === $item->connectionId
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
