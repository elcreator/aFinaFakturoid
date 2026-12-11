<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The review queue from the console: lists the open items, or closes one as aFina's Reviews tab does (ReviewActions,
 * actor `console`). Resolving POSSIBLE_DUPLICATE_REFUND corrects the refund, so it takes `--both-real` explicitly.
 */
class ReviewsCommand extends Command
{
    protected $signature = 'fakturoid:reviews {--code= : Only open items of this code} {--page=1 : The page of the list, 50 items each}'
        . ' {--resolve= : Review item id to resolve} {--dismiss= : Review item id to dismiss} {--reason= : Why it is closed (kept with the item)}'
        . ' {--both-real : With --resolve on POSSIBLE_DUPLICATE_REFUND: both refunds are real, the refund is corrected}';

    protected $description = 'List the open Fakturoid review items, or resolve or dismiss one.';

    public function handle(ReviewQueue $reviews, ReviewActions $actions): int
    {
        $resolve = trim((string) $this->option('resolve'));
        $dismiss = trim((string) $this->option('dismiss'));

        if ($resolve === '' && $dismiss === '') {
            return $this->list($reviews);
        }

        $id = $resolve !== '' ? $resolve : $dismiss;
        $reason = trim((string) $this->option('reason'));

        if (($resolve !== '' && $dismiss !== '') || preg_match('~^[1-9]\d{0,17}$~', $id) !== 1 || $reason === '') {
            $this->error(Lang::get('console_reviews_options'));

            return self::FAILURE;
        }

        $item = $reviews->find((int) $id);
        $bothReal = (bool) $this->option('both-real');

        // The choice is explicit: resolving a duplicate refund issues its correction, and --both-real means nothing elsewhere.
        if ($item !== null && $item->isOpen() && $bothReal !== ($resolve !== '' && ReviewActions::correctsOnResolve($item))) {
            $this->error(Lang::get($bothReal ? 'console_reviews_both_real_misplaced' : 'console_reviews_both_real_needed', ['id' => $id]));

            return self::FAILURE;
        }

        try {
            $closed = $resolve !== '' ? $actions->resolve((int) $id, 'console', $reason) : $actions->dismiss((int) $id, 'console', $reason);
        } catch (ReviewException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(Lang::get($bothReal ? 'console_reviews_both_real' : 'console_reviews_closed', ['id' => $closed->id, 'status' => $closed->status]));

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
