<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as InboxItem;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\AllocationRefused;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFinaFakturoid\Refunds\RefundAllocation;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewInputs;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

// ACC-13: a person splits a refund over the lines of its Fakturoid invoice.

/** Two lines named alike at 21 % and 12 %, and shipping at 21 %: 121.00 + 112.00 + 121.00 gross. */
function allocationInvoice(): array
{
    return ['id' => 7, 'number' => '2026-0001', 'currency' => 'CZK', 'vat_price_mode' => 'without_vat', 'lines' => [
        ['id' => 11, 'name' => 'Book', 'quantity' => 1.0, 'unit_price' => 100.0, 'vat_rate' => 21.0],
        ['id' => 12, 'name' => 'Book', 'quantity' => 1.0, 'unit_price' => 100.0, 'vat_rate' => 12.0],
        ['id' => 13, 'name' => 'Shipping', 'quantity' => 2.0, 'unit_price' => 50.0, 'vat_rate' => 21.0],
        ['id' => 14, 'name' => 'Discount', 'quantity' => 1.0, 'unit_price' => -10.0, 'vat_rate' => 21.0],
    ]];
}

it('shows each line of the invoice with its rate, amount and what is left after earlier corrections', function () {
    $positions = RefundAllocation::positions(allocationInvoice(), true, ['fakturoid-line-12' => [5000, 600]]);

    expect(array_map(fn (array $p) => [$p['n'], $p['key'], $p['name'], $p['rate'], $p['gross_minor'], $p['remaining_minor']], $positions))->toBe([
        [1, 'fakturoid-line-11', 'Book', '21', 12100, 12100],
        [2, 'fakturoid-line-12', 'Book', '12', 11200, 5600],
        [3, 'fakturoid-line-13', 'Shipping', '21', 12100, 12100],
        [4, 'fakturoid-line-14', 'Discount', '21', -1210, -1210],
    ])->and(RefundAllocation::positions(allocationInvoice(), true, [], true)[0]['remaining_minor'])->toBeNull()
        ->and(RefundAllocation::positions(allocationInvoice() + ['transferred_tax_liability' => true], false)[0])->toMatchArray(['vat_minor' => 0, 'gross_minor' => 10000]);
});

it('keeps every minor digit of a line in a currency with three decimals', function () {
    $invoice = ['id' => 7, 'currency' => 'KWD', 'vat_price_mode' => 'without_vat', 'lines' => [
        ['id' => 11, 'name' => 'Book', 'quantity' => 1.0, 'unit_price' => 12.345, 'vat_rate' => 0.0],
        ['id' => 12, 'name' => 'Pen', 'quantity' => 3.0, 'unit_price' => 0.333, 'vat_rate' => 0.0],
    ]];

    expect(array_column(RefundAllocation::positions($invoice, true), 'remaining_minor'))->toBe([12345, 999]);
});

it('reads a split of line numbers and amounts, a discount negative, and refuses anything else', function () {
    expect(RefundAllocation::parse("3=60.50;\n 2 = 112 ; 4=-12.10", 'CZK'))->toBe([2 => 11200, 3 => 6050, 4 => -1210]);

    foreach (['', '1=abc', '1=10; 1=20', 'x=10', '0=10'] as $text) {
        expect(fn () => RefundAllocation::parse($text, 'CZK'))->toThrow(AllocationRefused::class);
    }
});

it('proposes the correction at each line\'s own rate, a partial shipping line included, and holds a line taken in full exactly', function () {
    $positions = RefundAllocation::positions(allocationInvoice(), true);
    $proposal = RefundAllocation::propose($positions, [2 => 11200, 3 => 6050, 4 => -1210], 16040, 5, 'CZK', true);

    expect($proposal['lines'])->toBe([
        ['name' => 'Book', 'quantity' => '-1', 'unit_price' => '112.00', 'vat_rate' => '12'],
        ['name' => 'Shipping', 'quantity' => '-1', 'unit_price' => '60.50', 'vat_rate' => '21'],
        ['name' => 'Discount', 'quantity' => '-1', 'unit_price' => '-12.10', 'vat_rate' => '21'],
    ])->and($proposal['mode'])->toBe('from_total_with_vat')
        ->and($proposal['ledger'])->toBe([
            ['fakturoid-line-12', '12', -10000, -1200, 10000, 1200],
            ['fakturoid-line-13', '21', -5000, -1050, 10000, 2100],
            [null, '21', 1000, 210, null, null],
        ])->and($proposal)->toMatchArray(['total_minor' => 16040, 'difference_minor' => 0])
        ->and(RefundAllocation::propose($positions, [3 => 6050], 6050, 5, 'CZK', true)['lines'][0])->toMatchArray(['quantity' => '-1', 'unit_price' => '60.50'])
        ->and(RefundAllocation::propose($positions, [1 => 12100], 12100, 5, 'CZK', true)['rows'][0])->toMatchArray(['rounding_minor' => 0, 'remaining_after_minor' => 0]);
});

it('refuses a split that takes more than a line has left, has the wrong sign, names no line or does not add up to the refund', function () {
    $positions = RefundAllocation::positions(allocationInvoice(), true, ['fakturoid-line-12' => [5000, 600]]);
    $refused = function (array $amounts, int $refund) use ($positions): array {
        try {
            RefundAllocation::propose($positions, $amounts, $refund, 5, 'CZK', true);
        } catch (AllocationRefused $e) {
            return [$e->reason, $e->lineNumber];
        }

        return [];
    };

    expect($refused([2 => 5601], 5601))->toBe(['exceeds_remaining', 2])
        ->and($refused([4 => 1210], 1210))->toBe(['line_sign', 4])
        ->and($refused([9 => 100], 100))->toBe(['line_unknown', 9])
        ->and($refused([1 => 5000], 5006))->toBe(['total_differs', null])
        ->and($refused([1 => 5000], 5005))->toBe([])
        ->and(fn () => RefundAllocation::propose(RefundAllocation::positions(allocationInvoice(), true, [], true), [1 => 100], 100, 5, 'CZK', true))
        ->toThrow(AllocationRefused::class, 'remaining_unknown');
});

it('changes the confirmation code with the refund, the lines left or the split', function () {
    $positions = RefundAllocation::positions(allocationInvoice(), true);
    $code = RefundAllocation::fingerprint('k1', 7, $positions, [1 => 100], 100);

    expect(RefundAllocation::fingerprint('k1', 7, $positions, [1 => 100], 100))->toBe($code)
        ->and(RefundAllocation::fingerprint('k2', 7, $positions, [1 => 100], 100))->not->toBe($code)
        ->and(RefundAllocation::fingerprint('k1', 7, $positions, [1 => 101], 100))->not->toBe($code)
        ->and(RefundAllocation::fingerprint('k1', 7, RefundAllocation::positions(allocationInvoice(), true, ['fakturoid-line-11' => [1, 0]]), [1 => 100], 100))->not->toBe($code);
});

describe('through the refund\'s delivery', function () {
    if (!class_exists(CorrectionLedger::class)) {
        it('needs an aFina with the correction ledger')->skip('this aFina has no Documents\\Corrections');

        return;
    }

    beforeEach(function () {
        fakturoidBoot();
        $this->fake = FakeFakturoid::seeded();
        fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
        $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
        // Book 21 % and Book 12 % (names alike), shipping 21 %: 121.00 + 112.00 + 121.00.
        $order = $this->s['orders']->put(fakturoidOrder(['total' => 35400, 'lines' => [
            fakturoidLine(['name' => 'Book']),
            fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12']),
            fakturoidLine(['lineKey' => 'l3', 'sku' => 'SHIP', 'name' => 'Shipping']),
        ]]));
        $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c1', 'amount' => $order->total->amount_minor]));
        $this->fake->advance(3600);
        $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded($o + ['amount' => 17250]));
        $this->corrections = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'correction'));
        $this->actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations']);
        $this->item = fn (string $code = ReviewRequired::REFUND_MIXED_RATES) => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
            static fn ($r) => $r->code === $code))[0] ?? null;
        $this->original = fn () => $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
        $this->lineKey = fn (int $n) => 'fakturoid-line-' . array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0]['lines'][$n - 1]['id'];
        // The proposal answers its code; nothing changes until it is given back.
        $this->propose = function (int $id, string $split): string {
            try {
                $this->actions->decideWithInputs($id, ReviewActions::ALLOCATE, 'manager:7', '', [ReviewActions::INPUT_ALLOCATION => $split], false);
            } catch (ReviewException $e) {
                preg_match('~confirmation code ([0-9a-f]{12})~', $e->getMessage(), $m);

                return $m[1] ?? $e->getMessage();
            }

            return '';
        };
        $this->confirm = fn (int $id, string $split, string $code) => $this->actions->decideWithInputs($id, ReviewActions::ALLOCATE, 'manager:7', 'split by the invoice',
            [ReviewActions::INPUT_ALLOCATION => $split, ReviewActions::INPUT_CONFIRMATION => $code], false);
    });

    it('keeps a refund resolved as both real when it is split, and clears only the split when it is asked again', function () {
        ($this->refund)();
        $item = ($this->item)();
        // A legacy multi-order refund a person resolved as "both are real" before its split was asked.
        DB::table(RefundLog::TABLE)->update(['decision' => RefundLog::BOTH_REAL]);
        ($this->confirm)($item->id, '2=112.00; 3=60.50', ($this->propose)($item->id, '2=112.00; 3=60.50'));
        $split = DB::table(RefundLog::TABLE)->first();
        // Someone else credits half of the 12 % line meanwhile: the split is asked again.
        (new CorrectionLedger())->reserve(new Correction(($this->original)(), 'manager', 'by-hand-1', 'CZK',
            [new CorrectionLine('12', -5000, -600, lineKey: ($this->lineKey)(2), originalBaseMinor: 10000, originalVatMinor: 1200)]));
        ($this->refund)();
        $asked = DB::table(RefundLog::TABLE)->first();
        $changed = ($this->item)(ReviewRequired::REFUND_ALLOCATION_CHANGED);
        ($this->confirm)($changed->id, '2=56.00; 3=116.50', ($this->propose)($changed->id, '2=56.00; 3=116.50'));
        $outcome = ($this->refund)();
        $corrected = DB::table(RefundLog::TABLE)->first();

        expect([$split->decision, $split->status])->toBe([RefundLog::BOTH_REAL, RefundLog::PENDING])
            ->and(json_decode($split->allocation, true)['amounts'])->toBe([2 => 11200, 3 => 6050])
            ->and([$asked->decision, $asked->allocation])->toBe([RefundLog::BOTH_REAL, null])
            ->and($outcome->receipt)->toHaveKey('correction_id')
            ->and([$corrected->decision, $corrected->status])->toBe([RefundLog::BOTH_REAL, RefundLog::CORRECTED])
            ->and(json_decode($corrected->allocation, true)['amounts'])->toBe([2 => 5600, 3 => 11650]);
    });

    it('parks the refund on a split review that shows the lines, and corrects what the person confirmed, once', function () {
        $parked = ($this->refund)();
        $item = ($this->item)();

        expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
            ->and($this->actions->decisions($item))->toBe([ReviewActions::ALLOCATE, ReviewActions::BY_HAND])
            ->and($item->details['lines'])->toBe(['1. Book, 1 × at 21 %: 121.00, left 121.00', '2. Book, 1 × at 12 %: 112.00, left 112.00', '3. Shipping, 1 × at 21 %: 121.00, left 121.00'])
            ->and(fn () => $this->actions->resolve($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class)
            ->and(fn () => $this->actions->decide($item->id, ReviewActions::ALLOCATE, 'manager:7', 'done'))->toThrow(ReviewException::class);

        $code = ($this->propose)($item->id, '2=112.00; 3=60.50');

        expect($code)->toMatch('~^[0-9a-f]{12}$~')
            ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue()
            ->and(fn () => ($this->confirm)($item->id, '2=112.00; 3=60.50', 'aaaaaaaaaaaa'))->toThrow(ReviewException::class, 'does not match')
            ->and(fn () => ($this->confirm)($item->id, '2=112.00; 3=60.40', $code))->toThrow(ReviewException::class, 'do not add up');

        $closed = ($this->confirm)($item->id, '2=112.00; 3=60.50', $code);
        $row = DB::table(RefundLog::TABLE)->first();

        expect($closed->status)->toBe('resolved')
            ->and($row)->toMatchObject(['decision' => null, 'status' => RefundLog::PENDING])
            ->and(json_decode($row->allocation, true))->toMatchArray(['amounts' => [2 => 11200, 3 => 6050], 'code' => $code, 'by' => 'manager:7'])
            // Confirmed twice: the item is closed and nothing changes.
            ->and(fn () => ($this->confirm)($item->id, '2=112.00; 3=60.50', $code))->toThrow(ReviewException::class);

        $outcome = ($this->refund)();
        $again = ($this->refund)();
        [$correction] = ($this->corrections)();
        $record = array_values(array_filter((new CorrectionQueries())->position(($this->original)())->corrections, static fn (CorrectionRecord $r) => $r->source === LedgerCorrections::SOURCE))[0];

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt)->toHaveKey('correction_id')
            ->and($outcome->receipt)->not->toHaveKey('review')
            ->and($again->receipt['correction_id'])->toBe($outcome->receipt['correction_id'])
            ->and(($this->corrections)())->toHaveCount(1)
            ->and(array_map(fn (array $l) => [$l['name'], $l['quantity'], $l['unit_price'], $l['vat_rate']], $correction['lines']))
            ->toBe([['Book', -1.0, 112.0, 12.0], ['Shipping', -1.0, 60.5, 21.0]])
            ->and($correction['total'])->toBe(-172.5)
            ->and($record->status)->toBe(CorrectionRecord::ISSUED)
            ->and(array_map(fn (CorrectionLine $l) => [$l->lineKey, $l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor, $l->originalBaseMinor], $record->lines))->toBe([
                [($this->lineKey)(2), '12', -10000, -1200, 10000],
                [($this->lineKey)(3), '21', -5000, -1050, 10000],
            ]);
    });

    it('asks again when a conflicting credit took a line after the split was confirmed, and issues nothing', function () {
        ($this->refund)();
        $item = ($this->item)();
        ($this->confirm)($item->id, '2=112.00; 3=60.50', ($this->propose)($item->id, '2=112.00; 3=60.50'));
        // Someone else credits half of the 12 % line meanwhile.
        (new CorrectionLedger())->reserve(new Correction(($this->original)(), 'manager', 'by-hand-1', 'CZK',
            [new CorrectionLine('12', -5000, -600, lineKey: ($this->lineKey)(2), originalBaseMinor: 10000, originalVatMinor: 1200)]));

        $outcome = ($this->refund)();
        $changed = ($this->item)(ReviewRequired::REFUND_ALLOCATION_CHANGED);

        expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
            ->and(($this->corrections)())->toBe([])
            ->and($changed)->not->toBeNull()
            ->and($changed->details['lines'][1])->toBe('2. Book, 1 × at 12 %: 112.00, left 56.00')
            ->and(DB::table(RefundLog::TABLE)->value('decision'))->toBeNull()
            ->and(DB::table(RefundLog::TABLE)->value('allocation'))->toBeNull()
            ->and($this->actions->decisions($changed))->toBe([ReviewActions::ALLOCATE, ReviewActions::BY_HAND])
            ->and(($this->propose)($changed->id, '2=112.00; 3=60.50'))->toContain('less left');
    });

    it('keeps two refunds of the same amount apart, and the second meets the invoice\'s one correction', function () {
        ($this->refund)(['amount' => 5600]);
        ($this->refund)(['amount' => 5600, 'factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);
        [$first, $second] = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::REFUND_MIXED_RATES));
        $firstCode = ($this->propose)($first->id, '2=56.00');

        expect($first->subjectKey)->not->toBe($second->subjectKey)
            ->and(($this->propose)($second->id, '2=56.00'))->not->toBe($firstCode)
            // A code confirms only the refund it was proposed for.
            ->and(fn () => ($this->confirm)($second->id, '2=56.00', $firstCode))->toThrow(ReviewException::class, 'does not match');

        ($this->confirm)($first->id, '2=56.00', $firstCode);
        ($this->refund)(['amount' => 5600]);
        ($this->confirm)($second->id, '2=56.00', ($this->propose)($second->id, '2=56.00'));
        $outcome = ($this->refund)(['amount' => 5600, 'factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);
        $issue = (new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE);

        expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
            ->and(($this->corrections)())->toHaveCount(1)
            ->and($issue)->toHaveCount(1)
            ->and($issue[0]->code)->toBe(LedgerCorrections::SECOND_UNSUPPORTED);
    });

    it('corrects a refund recorded by hand once split, when it is run again', function () {
        $refund = new \Elcreator\aFinaFakturoid\Refunds\Refund(FAKTUROID_TEST_SOURCE, '1001', new \Elcreator\aFina\Events\Money(17250, 'CZK'), 'fakturoid',
            new DateTimeImmutable('2026-12-08 12:00:00'), 'bank-ref-1', 'bank-ref-1', [], true, 'sent back by bank transfer');
        $run = fn () => $this->s['refunds']->handle($this->s['connection'], $refund, $this->s['client']);

        try {
            $run();
            $raised = null;
        } catch (ReviewRequired $e) {
            $raised = $e;
        }

        $item = $this->s['reviews']->find((int) $raised?->reviewId);
        ($this->confirm)($item->id, '2=112.00; 3=60.50', ($this->propose)($item->id, '2=112.00; 3=60.50'));
        $receipt = $run();

        expect($raised?->errorCode)->toBe(ReviewRequired::REFUND_MIXED_RATES)
            ->and($this->s['reviews']->raiseFor($raised, $this->s['connection'])->id)->toBe($item->id)
            ->and($receipt)->toHaveKey('correction_id')
            ->and(($this->corrections)()[0]['total'])->toBe(-172.5);
    });

    it('issues nothing when the person corrected the refund by hand', function () {
        ($this->refund)();
        $item = ($this->item)();

        $closed = $this->actions->decide($item->id, ReviewActions::BY_HAND, 'manager:7', 'credit note issued in Fakturoid');
        $outcome = ($this->refund)();

        expect($closed->status)->toBe('dismissed')
            ->and($outcome->receipt)->toMatchArray(['skipped' => 'review_closed'])
            ->and(($this->corrections)())->toBe([]);
    });

    it('offers the split in aFina\'s Reviews tab as an action with the amounts as its input', function () {
        ($this->refund)();
        $item = ($this->item)();
        $source = new FakturoidReviewInputs(fn () => $this->s['reviews'], fn () => $this->actions);
        $inbox = $source->find((string) $item->id);
        [$allocate, $byHand] = $inbox->actions;

        expect($inbox->closableBy)->toBe(InboxItem::CLOSABLE_ACTIONS_ONLY)
            ->and($allocate->key)->toBe(ReviewActions::ALLOCATE)
            ->and($byHand->key)->toBe(ReviewActions::BY_HAND)
            ->and($allocate->needsConfirm)->toBeTrue();

        if (!interface_exists(ResolvesWithActionInputs::class)) {
            return;
        }

        expect(array_map(fn ($i) => [$i->key, $i->required], $allocate->inputs))->toBe([['allocation', true], ['confirmation', false]])
            ->and(fn () => $source->resolveWithInputs((string) $item->id, ReviewActions::ALLOCATE, 'manager:7', '', ['allocation' => '1=121.00; 3=51.50']))
            ->toThrow(ReviewException::class, 'confirmation code');

        $code = ($this->propose)($item->id, '1=121.00; 3=51.50');

        // An agent gets the proposal; only a person confirms it.
        expect(fn () => $source->resolveWithInputs((string) $item->id, ReviewActions::ALLOCATE, 'mcp:7', '', ['allocation' => '1=121.00; 3=51.50']))
            ->toThrow(ReviewException::class, 'confirmation code')
            ->and(fn () => $source->resolveWithInputs((string) $item->id, ReviewActions::ALLOCATE, 'mcp:7', '', ['allocation' => '1=121.00; 3=51.50', 'confirmation' => $code]))
            ->toThrow(ReviewException::class, 'Only a person')
            ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue();

        $source->resolveWithInputs((string) $item->id, ReviewActions::ALLOCATE, 'manager:7', '', ['allocation' => '1=121.00; 3=51.50', 'confirmation' => $code]);

        expect($this->s['reviews']->find($item->id)->isOpen())->toBeFalse()
            ->and(DB::table(RefundLog::TABLE)->value('allocation'))->not->toBeNull();
    });

    it('shows the case and takes the split in fakturoid:reviews', function () {
        ($this->refund)();
        $item = ($this->item)();
        $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), $input, $this->s['reviews'], $this->actions, $this->s['allocations']);

        [$shown, $case] = $run(['--show' => (string) $item->id]);
        [$asked, $proposal] = $run(['--decide' => (string) $item->id, '--action' => 'allocate', '--input' => ['allocation=2=112.00; 3=60.50'], '--reason' => 'split']);
        preg_match('~confirmation code ([0-9a-f]{12})~', $proposal, $m);
        [$done] = $run(['--decide' => (string) $item->id, '--action' => 'allocate', '--input' => ['allocation=2=112.00; 3=60.50', 'confirmation=' . $m[1]], '--reason' => 'split']);

        expect($shown)->toBe(0)
            ->and($case)->toContain('Shipping')->toContain('112.00')->toContain('correction due by 2026-12-23')
            ->and($asked)->toBe(1)
            ->and($proposal)->toContain('line 2 Book (12 %) -112.00')
            ->and($done)->toBe(0)
            ->and($this->s['reviews']->find($item->id)->isOpen())->toBeFalse();
    });
});
