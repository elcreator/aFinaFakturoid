<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\RefundAllocation;
use Elcreator\aFinaFakturoid\Refunds\RefundAllocations;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Times;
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
        . ' {--action= : With --decide: one of the item\'s decisions, e.g. duplicate|both_real (POSSIBLE_DUPLICATE_REFUND), real_payment|duplicate (POSSIBLE_DUPLICATE_PAYMENT), accept_total|no_refund_payment (CORRECTION_TOTAL_MISMATCH), accept_change (PROFORMA_ORDER_CHANGED), record_external|no_correction_due (CORRECTION_EXISTS, CORRECTION_NOT_RECORDED)}'
        . ' {--both-real : With --resolve on POSSIBLE_DUPLICATE_REFUND: the same as --decide=<id> --action=both_real}'
        . ' {--input=* : With --decide: a value the decision takes, key=value, e.g. --input="allocation=1=50.00; 3=12.10" --input=confirmation=<code> (allocate)}'
        . ' {--show= : Review item id of a refund to split: the invoice lines, what is left of each, earlier corrections and the deadline; or of a recorded correction: what of it is still to settle, and where}';

    protected $description = 'List the open Fakturoid review items, or resolve, dismiss or decide one.';

    public function handle(ReviewQueue $reviews, ReviewActions $actions, ?RefundAllocations $allocations = null): int
    {
        $show = trim((string) $this->option('show'));

        if ($show !== '') {
            return $this->show($reviews, $actions, $allocations, $show);
        }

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

        $inputs = [];

        foreach ((array) $this->option('input') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, null);

            if ($value === null || trim($key) === '' || $decide === '') {
                $this->error(Lang::get('console_reviews_options'));

                return self::FAILURE;
            }

            $inputs[trim($key)] = $value;
        }

        // A screen of aFina shows this text before the action; here it is confirmed by an input.
        if ($item?->code === ReviewRequired::CORRECTION_NOT_RECORDED && $action === ReviewActions::NO_CORRECTION_DUE && ($inputs['document_stays'] ?? null) !== 'yes') {
            $this->error(Lang::get('review_action_correction_not_recorded_no_correction_due_confirm') . ' ' . Lang::get('console_reviews_document_stays'));

            return self::FAILURE;
        }

        try {
            $closed = match (true) {
                $action !== '' && $inputs !== [] => $actions->decideWithInputs((int) $id, $action, 'console', $reason, $inputs),
                $action !== '' => $actions->decide((int) $id, $action, 'console', $reason),
                $resolve !== '' => $actions->resolve((int) $id, 'console', $reason),
                default => $actions->dismiss((int) $id, 'console', $reason),
            };
        } catch (ReviewException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $notice = CorrectionAdoptions::notice($closed);

        if ($notice !== null) {
            $this->warn($notice);
        }

        $this->info(Lang::get($action === ReviewActions::BOTH_REAL ? 'console_reviews_both_real' : 'console_reviews_closed', ['id' => $closed->id, 'status' => $closed->status]));

        return self::SUCCESS;
    }

    /** The case of a refund to split, read from Fakturoid and aFina's ledger now. */
    private function show(ReviewQueue $reviews, ReviewActions $actions, ?RefundAllocations $allocations, string $id): int
    {
        $item = preg_match('~^[1-9]\d{0,17}$~', $id) === 1 ? $reviews->find((int) $id) : null;
        $row = $allocations !== null && $item !== null && $item->isOpen() ? $actions->allocatable($item) : null;

        if ($row === null && $item !== null && ($settlement = $actions->settlement($item)) !== null) {
            return $this->showSettlement($item, $settlement);
        }

        if ($row === null) {
            $this->error(Lang::get('console_reviews_show_none', ['id' => $id]));

            return self::FAILURE;
        }

        try {
            $case = $allocations->caseOf($item, $row);
        } catch (ReviewException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());

            return self::FAILURE;
        }

        $money = static fn (?int $minor) => $minor === null ? '?' : RefundAllocation::decimal($minor, $case['currency']);
        $this->table(['line', 'name', 'quantity', 'unit', 'VAT %', 'amount', 'VAT', 'corrected', 'left'], array_map(static fn (array $p) => [$p['n'], $p['name'], $p['quantity'],
            $p['unit_name'] ?? '', $p['rate'], $money($p['gross_minor']), $money($p['vat_minor']), $money($p['taken_minor']), $money($p['remaining_minor'])], $case['positions']));
        $this->line(Lang::get('console_reviews_show_invoice', ['number' => $case['number'], 'refund' => $money($case['refund_minor']), 'currency' => $case['currency'],
            'due' => $case['due_on'] ?? '-']));

        if ($case['prior'] !== []) {
            $this->line(Lang::get('console_reviews_show_prior', ['corrections' => implode('; ', array_map(static fn (array $c) => $c['source'] . ' ' . $c['status']
                . ($c['blocked'] === null ? '' : ' (' . $c['blocked'] . ')') . ' ' . $money($c['net_minor']), $case['prior']))]));
        }

        return self::SUCCESS;
    }

    /**
     * The recorded correction of an item, open or closed, as aFina's ledger holds it now.
     *
     * @param array{correction: string, amount_minor: int, due_minor: int, currency: string, link: ?string} $settlement
     */
    private function showSettlement(ReviewItem $item, array $settlement): int
    {
        $values = ['correction' => $settlement['correction'], 'amount' => RefundAllocation::decimal($settlement['amount_minor'], $settlement['currency']),
            'due' => RefundAllocation::decimal($settlement['due_minor'], $settlement['currency']), 'currency' => $settlement['currency']];
        $this->line(Lang::get($settlement['due_minor'] === 0 ? 'console_reviews_settled' : 'console_reviews_settle_due', $values));

        if ($settlement['due_minor'] > 0) {
            foreach (array_filter([CorrectionAdoptions::notice($item), $settlement['link']]) as $line) {
                $this->line($line);
            }
        }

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
            array_map(static fn ($i) => [$i->id, $i->code, $i->subjectKey, $i->count, Times::text($i->raised(), $i->dayZone)], $items));

        return self::SUCCESS;
    }
}
