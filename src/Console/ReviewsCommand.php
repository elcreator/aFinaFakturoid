<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The review queue from the console: lists the open items, or closes one as aFina's Reviews tab does (ReviewActions,
 * actor `console`). An item with decisions (ReviewActions::decisions()) is closed only by one:
 * `--decide=<id> --action=<decision>` (`--resolve --both-real` stays the older spelling of `--action=both_real`).
 */
class ReviewsCommand extends Command
{
    protected $signature = 'fakturoid:reviews {--code= : Only open items of this code} {--page=1 : The page of the list, 50 items each}'
        . ' {--resolve= : Review item id to resolve} {--dismiss= : Review item id to dismiss} {--reason= : Why it is closed (kept with the item)}'
        . ' {--decide= : Review item id to close with a decision (--action)}'
        . ' {--action= : With --decide: one of the item\'s decisions, e.g. duplicate|both_real (POSSIBLE_DUPLICATE_REFUND), real_payment|duplicate (POSSIBLE_DUPLICATE_PAYMENT), accept_total|no_refund_payment (CORRECTION_TOTAL_MISMATCH), accept_change (PROFORMA_ORDER_CHANGED)}'
        . ' {--both-real : With --resolve on POSSIBLE_DUPLICATE_REFUND: the same as --decide=<id> --action=both_real}';

    protected $description = 'List the open Fakturoid review items, or resolve, dismiss or decide one.';

    public function handle(ReviewQueue $reviews, ReviewActions $actions): int
    {
        $resolve = trim((string) $this->option('resolve'));
        $dismiss = trim((string) $this->option('dismiss'));
        $decide = trim((string) $this->option('decide'));
        $given = array_values(array_filter([$resolve, $dismiss, $decide], static fn (string $v) => $v !== ''));

        if ($given === []) {
            return $this->list($reviews);
        }

        $id = $given[0];
        $reason = trim((string) $this->option('reason'));
        $bothReal = (bool) $this->option('both-real');
        $action = trim((string) $this->option('action'));
        // --both-real is --action=both_real spelled for --resolve; never together with another choice.
        $conflict = $bothReal && ($action !== '' || $decide !== '');
        $action = $bothReal && $resolve !== '' && !$conflict ? ReviewActions::BOTH_REAL : $action;

        if ($conflict || count($given) > 1 || preg_match('~^[1-9]\d{0,17}$~', $id) !== 1 || $reason === '' || ($decide !== '' && $action === '')) {
            $this->error(Lang::get('console_reviews_options'));

            return self::FAILURE;
        }

        $item = $reviews->find((int) $id);
        $decisions = $item !== null ? $actions->decisions($item) : [];

        // --both-real and --action mean nothing on an item without decisions; one with decisions takes nothing else.
        if ($item !== null && $item->isOpen() && ($decisions === [] ? ($bothReal || $decide !== '' || $action !== '') : ($decide === '' && !($resolve !== '' && $bothReal)))) {
            $this->error(match (true) {
                $decisions === [] => Lang::get('console_reviews_action_misplaced', ['id' => $id]),
                $item->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND => Lang::get('console_reviews_action_needed', ['id' => $id]),
                default => Lang::get('console_reviews_action_choose', ['id' => $id, 'actions' => implode('; ', array_map(static fn (string $key) => $key . ' ('
                    . Lang::get(FakturoidReviewSource::actionKey(strtolower($item->code), $key)) . ')', $decisions))]),
            });

            return self::FAILURE;
        }

        try {
            $closed = match (true) {
                $action !== '' => $actions->decide((int) $id, $action, 'console', $reason),
                $resolve !== '' => $actions->resolve((int) $id, 'console', $reason),
                default => $actions->dismiss((int) $id, 'console', $reason),
            };
        } catch (ReviewException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(Lang::get($action === ReviewActions::BOTH_REAL ? 'console_reviews_both_real' : 'console_reviews_closed', ['id' => $closed->id, 'status' => $closed->status]));

        return self::SUCCESS;
    }

    private function list(ReviewQueue $reviews): int
    {
        $code = trim((string) $this->option('code'));
        $page = max(1, (int) $this->option('page'));
        $items = $reviews->openPage(($page - 1) * 50, 50, $code === '' ? null : strtoupper($code));

        if ($items === []) {
            $this->info(Lang::get('console_reviews_none'));

            return self::SUCCESS;
        }

        $this->table(['id', 'code', 'subject', 'count', 'created_at'],
            array_map(static fn ($i) => [$i->id, $i->code, $i->subjectKey, $i->count, $i->createdAt], $items));

        return self::SUCCESS;
    }
}
