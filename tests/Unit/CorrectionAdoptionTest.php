<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Console\ReviewsCommand;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewInputs;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewNotices;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

// ACC-13: a correction Fakturoid does not take as a second one stays open until a person documents its outcome.

if (!class_exists(CorrectionLedger::class)) {
    it('needs an aFina with the correction ledger')->skip('this aFina has no Documents\\Corrections');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $order = $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c1', 'amount' => $order->total->amount_minor]));
    $this->fake->advance(3600);
    $this->refund = fn (string $fact, int $amount = 2420) => $this->s['delivery']->refund($this->s['connection']->id(),
        fakturoidRefunded(['factId' => $fact, 'amount' => $amount, 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-0000000' . substr(md5($fact), 0, 5)]));
    $this->invoice = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0];
    // A correction a person issues in Fakturoid's own screens, which take more than one per invoice.
    $this->byHand = function (string $gross, int $of = 0): int {
        $this->fake->switch('correction_multiple');
        $invoice = ($this->invoice)();
        $made = (array) $this->s['client']->post('invoices.json', ['document_type' => 'correction', 'correction_id' => $of ?: $invoice['id'], 'subject_id' => $invoice['subject_id'],
            'vat_price_mode' => 'from_total_with_vat', 'lines' => [['name' => 'Refund', 'quantity' => -1, 'unit_price' => $gross, 'vat_rate' => 21]]])->data;
        $this->fake->switch('correction_multiple', false);

        return (int) $made['id'];
    };
    // The aFina payment of the order and a Finance refund by its uuid, as aFina Finance holds them.
    $this->financeRefund = function (string $uuid, int $amount, string $currency = 'CZK', string $order = '1001'): void {
        $now = '2026-12-08 10:30:00.000';
        $paid = '0192a4f0-1111-7000-8000-00000000' . $order;
        $payment = DB::table('afina_payments')->where('uuid', $paid)->value('id')
            ?? DB::table('afina_payments')->insertGetId(['uuid' => $paid, 'connection_id' => 'c', 'provider' => 'card',
                'environment' => $this->s['connection']->environment(), 'commerce_source' => FAKTUROID_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => $order,
                'context' => '{}', 'amount_minor' => 12100, 'currency' => 'CZK', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12100,
                'create_operation_key' => 'acc13-test-payment-' . $order, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $payment, 'parent_fact_id' => 'fact-capture-1', 'amount_minor' => $amount, 'currency' => $currency,
            'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now]);
    };
    // The settlements still due for one correction.
    $this->dueFor = fn (string $id) => array_values(array_filter((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::SETTLE), static fn (CorrectionDuty $d) => $d->correctionId === $id));
    $this->actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']);
    $this->items = fn () => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::CORRECTION_EXISTS));
    $this->original = fn () => $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
    $this->ours = fn () => array_values(array_filter((new CorrectionQueries())->position(($this->original)())->corrections, static fn (CorrectionRecord $r) => $r->source === LedgerCorrections::SOURCE));
    $this->adopted = fn () => array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->route === Correction::EXTERNAL))[0];
    // Two refunds of the invoice, the second one's correction to be recorded by hand: its item and aFina refund id.
    $this->held = function (): array {
        ($this->refund)('refund-fact-1');
        ($this->refund)('refund-fact-2');

        return [($this->items)()[0], (string) DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->value('refund_id')];
    };
    $this->show = fn (int $id) => fakturoidRun(new ReviewsCommand(), ['--show' => (string) $id], $this->s['reviews'], $this->actions, $this->s['allocations']);
    $this->record = fn (int $id, string $document) => $this->actions->decideWithInputs($id, ReviewActions::RECORD_EXTERNAL, 'manager:7', 'issued by hand',
        [ReviewActions::INPUT_DOCUMENT => $document], false);
});

it('keeps a second correction open until the one issued by hand is checked and recorded by the external route', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $own = (string) DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-1')->value('correction_id');

    expect($this->actions->decisions($item))->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])
        ->and(fn () => $this->actions->resolve($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class, 'stays open')
        ->and(fn () => $this->actions->dismiss($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class, 'stays open')
        ->and(fn () => ($this->record)($item->id, ''))->toThrow(ReviewException::class, 'Give the id')
        // The package's own correction of the first refund, the invoice itself, and a credit of another amount are not this refund's.
        ->and(fn () => ($this->record)($item->id, $own))->toThrow(ReviewException::class, 'earlier refund')
        ->and(fn () => ($this->record)($item->id, (string) ($this->invoice)()['id']))->toThrow(ReviewException::class, 'not a correction')
        ->and(fn () => ($this->record)($item->id, (string) ($this->byHand)('30.00')))->toThrow(ReviewException::class, 'comes to -30.00 CZK, but -24.20 CZK');

    $document = ($this->byHand)('24.20');
    $closed = ($this->record)($item->id, (string) $document);
    $second = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->route === Correction::EXTERNAL))[0];
    $k44 = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $document);

    expect($closed->status)->toBe('resolved')
        ->and(DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first())->toMatchObject(['status' => RefundLog::CORRECTED, 'correction_id' => $document])
        ->and($second)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'actor' => 'manager:7', 'documentId' => $k44->id, 'netMinor' => -2420])
        ->and($second->evidence)->toContain((string) $document)
        ->and($k44->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(array_map(fn (DocumentLink $l) => [$l->type, $l->id, $l->relation], $k44->links))->toContain(['document', ($this->original)(), 'corrects'])
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and(fn () => ($this->record)($item->id, (string) $document))->toThrow(ReviewException::class);

    // The refund's delivery again: documented, it reserves and raises nothing.
    $replay = ($this->refund)('refund-fact-2');

    expect($replay->receipt)->toMatchArray(['skipped' => 'correction_documented'])
        ->and(($this->items)())->toBe([])
        ->and(DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->value('status'))->toBe(RefundLog::CORRECTED)
        ->and(($this->ours)())->toHaveCount(2)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('settles an adopted correction against the refund that already paid the customer', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $refundId = (string) DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->value('refund_id');
    ($this->financeRefund)($refundId, 2420);
    $document = ($this->byHand)('24.20');

    ($this->record)($item->id, (string) $document);
    $adopted = fn () => array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->route === Correction::EXTERNAL))[0];
    $k44 = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $document);

    expect($adopted()->settlements)->toHaveCount(1)
        ->and($adopted()->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refundId, 'amountMinor' => 2420, 'currency' => 'CZK'])
        ->and(array_map(fn (DocumentLink $l) => [$l->type, $l->id, $l->relation], $k44->links))->toContain(['payment', $refundId, 'refund'])
        ->and(($this->dueFor)($adopted()->id))->toBe([])
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::CORRECT))->toBe([]);
});

it('tells the person when the adopted correction\'s refund is not matched, and the adoption stands', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $document = ($this->byHand)('24.20');

    // No Finance refund exists for the refund: aFina cannot settle against it.
    $closed = ($this->record)($item->id, (string) $document);
    $adopted = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->route === Correction::EXTERNAL))[0];

    expect($closed->status)->toBe('resolved')
        ->and($closed->details['settlement_note'])->toStartWith('Correction recorded; refund matching remains unresolved: aFina does not know the refund.')->toContain('no new payment')
        ->and($this->s['reviews']->find($item->id)->details['settlement_note'])->toBe($closed->details['settlement_note'])
        ->and($adopted->settlements)->toBe([])
        ->and(DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->value('status'))->toBe(RefundLog::CORRECTED)
        ->and(($this->dueFor)($adopted->id))->toHaveCount(1);
});

it('adds no warning when the adopted correction is settled', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    ($this->financeRefund)((string) DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->value('refund_id'), 2420);

    $closed = ($this->record)($item->id, (string) ($this->byHand)('24.20'));

    expect($closed->details)->not->toHaveKey('settlement_note');
});

it('settles an adopted correction of a refund sent back by hand as an external refund with the refund as evidence', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->update(['manual' => true]);
    $document = ($this->byHand)('24.20');

    ($this->record)($item->id, (string) $document);
    $adopted = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->route === Correction::EXTERNAL))[0];

    expect($adopted->settlements)->toHaveCount(1)
        ->and($adopted->settlements[0])->toMatchObject(['kind' => Settlement::EXTERNAL_REFUND, 'amountMinor' => 2420])
        ->and($adopted->settlements[0]->evidence)->toContain('refund-fact-2')->toContain((string) $document)
        ->and(($this->dueFor)($adopted->id))->toBe([]);
});

it('records a correction by hand that differs from the held amount within the rounding tolerance with what it says', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();

    ($this->record)($item->id, (string) ($this->byHand)('24.21'));
    $records = ($this->ours)();

    expect(array_map(fn (CorrectionRecord $r) => [$r->status, $r->route, $r->netMinor], $records))->toBe([
        [CorrectionRecord::ISSUED, Correction::API, -2420],
        [CorrectionRecord::ABANDONED, Correction::API, -2420],
        [CorrectionRecord::ISSUED, Correction::EXTERNAL, -2421],
    ])->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('keeps the reservation and its actions when recording a correction within the tolerance fails after the reservation is let go', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $document = (string) ($this->byHand)('24.21');
    // The ledger refuses the external record under the next key: a failure between letting the reservation go and recording.
    DB::unprepared("CREATE TRIGGER acc13_stop BEFORE INSERT ON afina_document_corrections WHEN NEW.route = 'external' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => ($this->record)($item->id, $document))->toThrow(Exception::class, 'stopped')
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->blockedCode], ($this->ours)()))->toBe([
            [CorrectionRecord::ISSUED, null],
            [CorrectionRecord::PENDING, LedgerCorrections::SECOND_UNSUPPORTED],
        ])
        ->and($this->s['adoptions']->blocked($item))->not->toBeNull()
        ->and($this->actions->decisions($item))->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE]);

    DB::unprepared('DROP TRIGGER acc13_stop');

    expect(($this->record)($item->id, $document)->status)->toBe('resolved')
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->route, $r->netMinor], ($this->ours)()))->toBe([
            [CorrectionRecord::ISSUED, Correction::API, -2420],
            [CorrectionRecord::ABANDONED, Correction::API, -2420],
            [CorrectionRecord::ISSUED, Correction::EXTERNAL, -2421],
        ]);
});

it('records a correction by hand that Fakturoid refused through the API, and never the same document for a second refund of the same amount', function () {
    // A credit someone issued in Fakturoid before: Fakturoid refuses the correction of each of two refunds of the same amount.
    ($this->byHand)('24.20');
    $refused = ($this->refund)('refund-fact-2');
    ($this->refund)('refund-fact-3');
    [$second, $third] = ($this->items)();
    $document = (string) ($this->byHand)('24.20');

    expect($refused->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->ours)())->toHaveCount(2)
        ->and(array_map(fn (CorrectionRecord $r) => $r->blockedCode, ($this->ours)()))->toBe([LedgerCorrections::SECOND_UNSUPPORTED, LedgerCorrections::SECOND_UNSUPPORTED]);

    ($this->record)($second->id, $document);

    expect(fn () => ($this->record)($third->id, $document))->toThrow(ReviewException::class, 'refuses')
        ->and($this->s['reviews']->find($third->id)->isOpen())->toBeTrue()
        ->and(DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-3')->value('status'))->toBe(RefundLog::REVIEW)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toHaveCount(1);
});

it('releases the held correction only with a reason when none is due, and keeps that reason', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();

    expect(fn () => $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', '', false))->toThrow(ReviewException::class)
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue();

    $closed = $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', 'the same money as refund 1', false);
    $held = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->reasonCode === CorrectionAdoptions::NOT_DUE))[0] ?? null;

    expect($closed->status)->toBe('dismissed')
        ->and(DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first())->toMatchObject(['status' => RefundLog::RESOLVED,
            'resolution_reason' => 'the same money as refund 1', 'resolved_by' => 'manager:7'])
        ->and($held?->status)->toBe(CorrectionRecord::ABANDONED)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and(($this->refund)('refund-fact-2')->receipt)->toMatchArray(['skipped' => 'correction_documented'])
        ->and(($this->items)())->toBe([])
        ->and(($this->ours)())->toHaveCount(2)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('takes the Fakturoid document id as the input of the Reviews tab action', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $source = new FakturoidReviewInputs(fn () => $this->s['reviews'], fn () => $this->actions);
    [$record] = $source->find((string) $item->id)->actions;

    expect($record->key)->toBe(ReviewActions::RECORD_EXTERNAL)
        ->and(array_map(fn ($i) => [$i->key, $i->required], $record->inputs))->toBe([['document', true]]);

    $source->resolveWithInputs((string) $item->id, ReviewActions::RECORD_EXTERNAL, 'manager:7', '', ['document' => (string) ($this->byHand)('24.20')]);

    expect($this->s['reviews']->find($item->id)->isOpen())->toBeFalse();
});

it('lets a person record the correction by hand again when the item was not closed after the ledger took it', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $document = (string) ($this->byHand)('24.20');
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();

    // The ledger takes the correction, then closing the item fails (another review linked to the row meanwhile).
    $blocked = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->adopt($item, $blocked, $document, 'manager:7', 'issued by hand', false))->toThrow(ReviewException::class);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);
    // The refund's delivery again before the item is closed: it reserves and sends nothing, and parks on the same item.
    $replay = ($this->refund)('refund-fact-2');

    expect($replay->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS, 'review_id' => $item->id])
        ->and(($this->ours)())->toHaveCount(2)
        ->and(($this->items)())->toHaveCount(1)
        ->and(($this->ours)()[1])->toMatchObject(['status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL])
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue()
        ->and($this->actions->decisions($item))->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])
        ->and(fn () => $this->actions->resolve($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class, 'stays open')
        // The ledger holds the correction issued: it is not released as not due.
        ->and(fn () => $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', 'none', false))->toThrow(ReviewException::class, 'record_external');

    expect(($this->record)($item->id, $document)->status)->toBe('resolved')
        ->and(DB::table(RefundLog::TABLE)->where('id', $row->id)->first())->toMatchObject(['status' => RefundLog::CORRECTED, 'decision' => RefundLog::ADOPTED, 'correction_id' => $document])
        ->and(($this->ours)())->toHaveCount(2)
        ->and(($this->refund)('refund-fact-2')->receipt)->toMatchArray(['skipped' => 'correction_documented']);
});

it('lets a person release the correction as not due again when the item was not closed after the ledger released it', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();

    $blocked = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->abandon($item, $blocked, 'manager:7', 'the same money as refund 1'))->toThrow(ReviewException::class);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);
    $replay = ($this->refund)('refund-fact-2');

    expect($replay->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS, 'review_id' => $item->id])
        ->and(($this->ours)())->toHaveCount(2)
        ->and(($this->items)())->toHaveCount(1)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and(($this->ours)()[1])->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => CorrectionAdoptions::NOT_DUE])
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue()
        // Released already: no document is recorded for it now.
        ->and(fn () => ($this->record)($item->id, (string) ($this->byHand)('24.20')))->toThrow(ReviewException::class, 'no_correction_due');

    expect($this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', 'the same money as refund 1', false)->status)->toBe('dismissed')
        ->and(DB::table(RefundLog::TABLE)->where('id', $row->id)->first())->toMatchObject(['status' => RefundLog::RESOLVED, 'decision' => RefundLog::NOT_DUE])
        ->and(($this->ours)())->toHaveCount(2)
        ->and((new CorrectionQueries())->position(($this->original)())->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('lets a person record a correction within the tolerance again when the item was not closed after the ledger took it', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $document = (string) ($this->byHand)('24.21');
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();

    $blocked = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->adopt($item, $blocked, $document, 'manager:7', 'issued by hand', false))->toThrow(ReviewException::class);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);

    expect(($this->record)($item->id, $document)->status)->toBe('resolved')
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->route, $r->netMinor], ($this->ours)()))->toBe([
            [CorrectionRecord::ISSUED, Correction::API, -2420],
            [CorrectionRecord::ABANDONED, Correction::API, -2420],
            [CorrectionRecord::ISSUED, Correction::EXTERNAL, -2421],
        ]);
});

it('keeps the item and the reservation when the next key holds another correction', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $key = ($this->ours)()[1]->key;
    (new \Elcreator\aFina\Documents\Corrections\CorrectionLedger())->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, $key . '/2', 'CZK',
        [new \Elcreator\aFina\Documents\Corrections\CorrectionLine('21', -100, -21)]));

    expect(fn () => ($this->record)($item->id, (string) ($this->byHand)('24.21')))->toThrow(ReviewException::class, LedgerCorrections::TARGET_TAKEN)
        ->and(($this->items)())->toHaveCount(1)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, $r->blockedCode], array_slice(($this->ours)(), 1)))->toBe([
            [$key, CorrectionRecord::PENDING, LedgerCorrections::SECOND_UNSUPPORTED],
            [$key . '/2', CorrectionRecord::PENDING, null],
        ]);
});

it('takes a correction another request reissued meanwhile as recorded', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $document = (string) ($this->byHand)('24.21');
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();
    $stale = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->adopt($item, $stale, $document, 'manager:7', 'issued by hand', false))->toThrow(ReviewException::class);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);

    expect($this->s['adoptions']->adopt($item, $stale, $document, 'manager:8', 'issued by hand', false)->status)->toBe('resolved')
        ->and(($this->ours)())->toHaveCount(3);
});

it('reissues a correction held under a next key under the one after it, counted from the refund\'s own key', function () {
    ($this->refund)('refund-fact-1');
    ($this->refund)('refund-fact-2');
    [$item] = ($this->items)();
    $held = ($this->ours)()[1];
    $ledger = new \Elcreator\aFina\Documents\Corrections\CorrectionLedger();
    $ledger->abandon($held->id, LedgerCorrections::ISSUER_REFUSED);
    $again = $ledger->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, $held->key . '/2', 'CZK',
        [new \Elcreator\aFina\Documents\Corrections\CorrectionLine('21', -2000, -420)], reasonCode: 'refund'));
    $ledger->block($again->id, LedgerCorrections::SECOND_UNSUPPORTED);

    expect(($this->record)($item->id, (string) ($this->byHand)('24.21'))->status)->toBe('resolved')
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status], array_slice(($this->ours)(), 1)))->toBe([
            [$held->key, CorrectionRecord::ABANDONED],
            [$held->key . '/2', CorrectionRecord::ABANDONED],
            [$held->key . '/3', CorrectionRecord::ISSUED],
        ]);
});

// ACC-13fk-match: what aFina does not settle by itself leads to its Documents tab, where a person settles it.

$settles = class_exists(CorrectionDecisions::class);
$notices = interface_exists(ResolvesWithNotice::class);

it('says at once why the refund is not matched, and keeps the note, the refund and the link on the closed item', function (string $reason, ?array $refund) {
    [$item, $refundId] = ($this->held)();

    if ($refund !== null) {
        ($this->financeRefund)($refundId, ...$refund);
    }

    if ($reason === 'other corrections already use this refund') {
        // The first refund's correction holds the second refund's money.
        $first = ($this->ours)()[0];
        (new CorrectionLedger())->settle($first->id, new Settlement(Settlement::REFUND, $refundId, 2420, 'CZK'));
    }

    $document = (string) ($this->byHand)('24.20');
    $notice = (new FakturoidReviewNotices(fn () => $this->s['reviews'], fn () => $this->actions))
        ->resolveWithNotice(new ReviewDecision((string) $item->id, ReviewActions::RECORD_EXTERNAL, 'manager:7', '', ['document' => $document]));
    // Read afresh, as after a redirect or a reload.
    $details = $this->s['reviews']->find($item->id)->details;
    $adopted = ($this->adopted)();
    $number = ($this->invoice)()['number'];

    expect($notice->level)->toBe('warning')
        ->and($notice->toArray()['text'])->toStartWith("Correction recorded; refund matching remains unresolved: {$reason}. It asks for no new payment to the customer.")
        ->toContain("Documents tab, at invoice {$number}")->toEndWith("The refund: {$refundId}, 24.20 CZK, 2026-12-08.")
        ->and($details)->toMatchArray(['settlement_link' => "?tab=documents&number={$number}#correction-{$adopted->id}", 'settlement_correction' => $adopted->id,
            'settlement_refund' => $refundId, 'settlement_refund_amount' => '24.20 CZK', 'settlement_refunded_on' => '2026-12-08'])
        ->and($details['settlement_evidence'])->toBe($adopted->evidence)->toContain($document)
        ->and((new ReviewLink('x', $details['settlement_link']))->url)->toBe($details['settlement_link'])
        ->and(DB::table('afina_documents')->where('number', $number)->value('uuid'))->toBe($adopted->originalId)
        ->and($this->s['reviews']->find($item->id)->status)->toBe('resolved')
        ->and($adopted->settlements)->toBe([])
        ->and(($this->dueFor)($adopted->id))->toHaveCount(1);
})->with([
    'unknown' => ['aFina does not know the refund', null],
    'unrelated' => ['aFina holds the refund for another order', [2420, 'CZK', '1002']],
    'exhausted' => ['other corrections already use this refund', [2420]],
    'wrong currency' => ['aFina holds the refund in another currency', [2420, 'EUR']],
])->skip(!$settles || !$notices, 'this aFina has no notices or decisions about corrections by hand (0.1.86)');

it('gives no notice when the refund settles the correction', function () {
    [$item, $refundId] = ($this->held)();
    ($this->financeRefund)($refundId, 2420);

    expect((new FakturoidReviewNotices(fn () => $this->s['reviews'], fn () => $this->actions))
        ->resolveWithNotice(new ReviewDecision((string) $item->id, ReviewActions::RECORD_EXTERNAL, 'manager:7', '', ['document' => (string) ($this->byHand)('24.20')])))->toBeNull()
        ->and($this->s['reviews']->find($item->id)->details)->not->toHaveKeys(['settlement_note', 'settlement_link'])
        ->and(($this->show)($item->id))->toMatchArray([0 => 0])
        ->and(($this->show)($item->id)[1])->toContain('of 24.20 CZK is settled in aFina');
})->skip(!$notices, 'this aFina shows no notices (0.1.86)');

it('keeps a rounding rest due and says how much', function () {
    [$item, $refundId] = ($this->held)();
    ($this->financeRefund)($refundId, 2420);

    $closed = ($this->record)($item->id, (string) ($this->byHand)('24.21'));

    expect($closed->details['settlement_note'])->toContain('only a part of it: 0.01 CZK stays open')
        ->and(($this->adopted)()->settledMinor())->toBe(2420)
        ->and(($this->dueFor)(($this->adopted)()->id)[0]->amountMinor)->toBe(1)
        ->and(($this->show)($item->id)[1])->toContain('0.01 CZK is still to settle');
});

it('shows the correction as settled once a person settles it in aFina, with no second settlement or payout', function () {
    [$item] = ($this->held)();
    $document = (string) ($this->byHand)('24.20');
    ($this->record)($item->id, $document);
    $adopted = ($this->adopted)();
    $decisions = new CorrectionDecisions();
    $outside = fn (int $amount, string $evidence) => $decisions->settleOutside($adopted->id, $amount, '2026-12-08', $evidence,
        $decisions->options($adopted->originalId)[$adopted->id]['seen'], 'manager:7');
    $payments = fn () => array_sum(array_map(static fn (array $i) => count($i['payments'] ?? []), $this->fake->records('invoices')));
    $paid = $payments();

    expect(($this->show)($item->id)[1])->toContain('24.20 CZK is still to settle')->toContain('#correction-' . $adopted->id);

    // A part first: the rest stays due.
    $outside(1000, 'bank statement 12/1');
    expect(($this->dueFor)($adopted->id)[0]->amountMinor)->toBe(1420)
        ->and($this->actions->settlement($this->s['reviews']->find($item->id)))->toMatchArray(['amount_minor' => 2420, 'due_minor' => 1420]);

    $outside(1420, 'bank statement 12/2');
    $replay = ($this->refund)('refund-fact-2');

    expect(($this->dueFor)($adopted->id))->toBe([])
        ->and($this->actions->settlement($this->s['reviews']->find($item->id)))->toMatchArray(['due_minor' => 0, 'link' => null])
        ->and(($this->show)($item->id)[1])->toContain('is settled in aFina')->not->toContain('?tab=')
        ->and($replay->receipt)->toMatchArray(['skipped' => 'correction_documented'])
        ->and(($this->adopted)()->settlements)->toHaveCount(2)
        ->and($payments())->toBe($paid);
})->skip(!$settles, 'this aFina has no decisions about corrections by hand (0.1.86)');

it('settles once when the item was not closed after the settlement, also when two people record the same correction', function () {
    [$item, $refundId] = ($this->held)();
    ($this->financeRefund)($refundId, 2420);
    $document = (string) ($this->byHand)('24.20');
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();
    $stale = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->adopt($item, $stale, $document, 'manager:7', '', false))->toThrow(ReviewException::class)
        ->and(($this->adopted)()->settlements)->toHaveCount(1);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);

    $closed = ($this->record)($item->id, $document);

    // The other person's page still holds the item as it was.
    expect($closed->details)->not->toHaveKey('settlement_note')
        ->and(fn () => $this->s['adoptions']->adopt($item, $stale, $document, 'manager:8', '', false))->toThrow(ReviewException::class)
        ->and(($this->adopted)()->settlements)->toHaveCount(1)
        ->and(($this->dueFor)(($this->adopted)()->id))->toBe([]);
});

it('tells nothing open when a person settled the correction before the item was closed', function () {
    [$item] = ($this->held)();
    $document = (string) ($this->byHand)('24.20');
    $row = DB::table(RefundLog::TABLE)->where('fact_ref', 'refund-fact-2')->first();
    $blocked = $this->s['adoptions']->blocked($item);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id + 1000]);
    expect(fn () => $this->s['adoptions']->adopt($item, $blocked, $document, 'manager:7', '', false))->toThrow(ReviewException::class);
    DB::table(RefundLog::TABLE)->where('id', $row->id)->update(['review_id' => $item->id]);
    (new CorrectionLedger())->settle(($this->adopted)()->id, new Settlement(Settlement::EXTERNAL_REFUND, 'statement 12', 2420, 'CZK', '2026-12-08', 'statement 12', 'manager:7'));

    expect(($this->record)($item->id, $document)->details)->not->toHaveKey('settlement_note')
        ->and(($this->adopted)()->settlements)->toHaveCount(1);
});

it('refuses a cancelled correction', function () {
    [$item] = ($this->held)();
    $document = ($this->byHand)('24.20');
    $this->fake->merchant()->edit($document, ['status' => 'cancelled']);

    expect(fn () => ($this->record)($item->id, (string) $document))->toThrow(ReviewException::class, 'is cancelled')
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue();
});

it('closes the item with the note on an aFina without notices, and links nothing without the screen', function () use ($settles) {
    [$item] = ($this->held)();
    (new FakturoidReviewInputs(fn () => $this->s['reviews'], fn () => $this->actions))
        ->resolveWithInputs((string) $item->id, ReviewActions::RECORD_EXTERNAL, 'manager:7', '', ['document' => (string) ($this->byHand)('24.20')]);
    $closed = $this->s['reviews']->find($item->id);

    expect($closed->status)->toBe('resolved')
        ->and($closed->details['settlement_note'])->toStartWith('Correction recorded; refund matching remains unresolved')
        ->and(isset($closed->details['settlement_link']))->toBe($settles);
});

it('offers the outcomes of a correction to a person with the refund permission only', function () use ($notices) {
    [$item] = ($this->held)();
    $actions = (new FakturoidReviewInputs(fn () => $this->s['reviews'], fn () => $this->actions))->find((string) $item->id)->toArray()['actions'];

    expect(array_column($actions, 'permission', 'key'))->toBe([ReviewActions::RECORD_EXTERNAL => 'afina_refund', ReviewActions::NO_CORRECTION_DUE => 'afina_refund'])
        ->and(array_column($actions, 'people_only', 'key'))->toBe($notices ? [ReviewActions::RECORD_EXTERNAL => true, ReviewActions::NO_CORRECTION_DUE => true] : [])
        // Also on an aFina that cannot say so.
        ->and(fn () => $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'mcp:1', 'none', false))->toThrow(ReviewException::class, 'Only a person')
        ->and(fn () => $this->actions->decideWithInputs($item->id, ReviewActions::RECORD_EXTERNAL, 'mcp:1', '', ['document' => '1'], false))->toThrow(ReviewException::class, 'Only a person')
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue();
});
