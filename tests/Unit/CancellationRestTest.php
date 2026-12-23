<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;

// ACC-12fk-b: what a cancelled order leaves of its unpaid invoice after a partial correction.

if (!class_exists(CorrectionLedger::class)) {
    it('needs an aFina with the correction ledger')->skip('this aFina has no Documents\\Corrections');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'orders' => ['cancelled_statuses' => [9]]]);
    // An unpaid invoice of 121.00, a refund of 24.20 corrected, then the order cancelled.
    $this->s['exporter']->export($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['total' => 12100])), $this->s['client'], InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded(['amount' => 2420]));
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));
    $this->cancel = fn () => $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));
    $this->invoice = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0];
    // A correction a person issues in Fakturoid's own screens, which take more than one per invoice.
    $this->byHand = function (string $gross): int {
        $this->fake->switch('correction_multiple');
        $invoice = ($this->invoice)();
        $made = (array) $this->s['client']->post('invoices.json', ['document_type' => 'correction', 'correction_id' => $invoice['id'], 'subject_id' => $invoice['subject_id'],
            'vat_price_mode' => 'from_total_with_vat', 'lines' => [['name' => 'Cancelled', 'quantity' => -1, 'unit_price' => $gross, 'vat_rate' => 21]]])->data;
        $this->fake->switch('correction_multiple', false);

        return (int) $made['id'];
    };
    $this->actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']);
    $this->items = fn () => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::CORRECTION_EXISTS));
    $this->original = fn () => $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
    $this->position = fn () => (new CorrectionQueries())->position(($this->original)());
    $this->ours = fn () => array_values(array_filter(($this->position)()->corrections, static fn (CorrectionRecord $r) => $r->source === LedgerCorrections::SOURCE));
    $this->rest = fn () => array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->relation === Correction::CANCELS))[0] ?? null;
    $this->record = fn (int $id, string $document) => $this->actions->decideWithInputs($id, ReviewActions::RECORD_EXTERNAL, 'manager:7', 'issued by hand',
        [ReviewActions::INPUT_DOCUMENT => $document], false);
});

it('offers the order\'s CORRECTION_EXISTS the outcomes of the rest it holds blocked, and refuses Resolve and Dismiss', function () {
    ($this->cancel)();
    [$item] = ($this->items)();

    expect(($this->rest)())->toMatchObject(['status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::SECOND_UNSUPPORTED, 'netMinor' => -9680])
        ->and($item->subjectKey)->toBe('order:' . FAKTUROID_TEST_SOURCE . ':1001')
        ->and($this->actions->decisions($item))->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])
        ->and(fn () => $this->actions->resolve($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class, 'stays open')
        ->and(fn () => $this->actions->dismiss($item->id, 'manager:7', 'done'))->toThrow(ReviewException::class, 'stays open');
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('records the rest issued by hand by the external route, applies it to the unpaid invoice and closes the review once', function () {
    ($this->cancel)();
    [$item] = ($this->items)();
    $own = (string) $this->s['orderRefs']->correction($this->s['connection'], fakturoidOrder())->id;

    // The refund's own correction and a credit of another amount are not the rest.
    expect(fn () => ($this->record)($item->id, $own))->toThrow(ReviewException::class, 'earlier refund')
        ->and(fn () => ($this->record)($item->id, (string) ($this->byHand)('30.00')))->toThrow(ReviewException::class, 'comes to -30.00 CZK, but -96.80 CZK');

    $document = ($this->byHand)('96.80');
    $lifecycle = $this->s['queries']->find(($this->original)())->status();
    $closed = ($this->record)($item->id, (string) $document);
    $rest = ($this->rest)();
    $k44 = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $document);
    $position = ($this->position)();

    expect($closed->status)->toBe('resolved')
        ->and($rest)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'actor' => 'manager:7', 'documentId' => $k44->id, 'netMinor' => -9680])
        ->and($rest->evidence)->toContain((string) $document)
        ->and($k44->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(array_map(fn (DocumentLink $l) => [$l->type, $l->id, $l->relation], $k44->links))->toContain(['document', ($this->original)(), 'cancels'])
        ->and($position->remainingMinor)->toBe(0)
        ->and($position->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and($position->duties(CorrectionDuty::REVIEW))->toBe([])
        ->and($position->duties(CorrectionDuty::RECORD))->toBe([])
        // The invoice stays issued in aFina's legal documents: the credit note takes back its rest, it does not void it.
        ->and($this->s['queries']->find(($this->original)())->status())->toBe($lifecycle)
        ->and(fn () => ($this->record)($item->id, (string) $document))->toThrow(ReviewException::class);

    if (defined(Settlement::class . '::APPLIED')) {
        expect(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor, $s->actor], $rest->settlements))->toBe([[Settlement::APPLIED, ($this->original)(), 9680, LedgerCorrections::ACTOR]])
            ->and(array_filter($position->duties(CorrectionDuty::SETTLE), static fn (CorrectionDuty $d) => $d->correctionId === $rest->id))->toBe([]);
    }

    // The cancellation again: documented, it holds and raises nothing.
    $replay = ($this->cancel)();

    expect($replay->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($replay->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'correction_documented'])
        ->and(($this->items)())->toBe([])
        ->and(($this->ours)())->toHaveCount(2);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('releases the held rest only with a reason when no correction is due, and keeps it released', function () {
    ($this->cancel)();
    [$item] = ($this->items)();

    expect(fn () => $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', '', false))->toThrow(ReviewException::class)
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue();

    $closed = $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', 'the customer keeps the goods', false);
    $replay = ($this->cancel)();

    expect($closed)->toMatchObject(['status' => 'dismissed', 'resolvedBy' => 'manager:7', 'reason' => 'the customer keeps the goods'])
        ->and(($this->rest)())->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => CorrectionAdoptions::NOT_DUE])
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and($replay->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'correction_documented'])
        ->and(($this->items)())->toBe([])
        ->and(($this->ours)())->toHaveCount(2);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('closes the item without a second ledger change when the outcome reached the ledger and the item stayed open', function (string $action) {
    ($this->cancel)();
    [$item] = ($this->items)();
    $blocked = $this->s['adoptions']->blocked($item);
    $document = (string) ($this->byHand)('96.80');
    $ledger = $this->s['corrections']->ledger();

    // A stop between the ledger's change and the item's close.
    if ($action === ReviewActions::RECORD_EXTERNAL) {
        $k44 = $this->s['corrections']->record($this->s['connection'], $blocked['order'], \Elcreator\aFinaFakturoid\Invoice\IssuedInvoice::fromApi(
            (array) $this->s['client']->get("invoices/{$document}.json")->data, 'CZK'), $this->s['client'], 'correction:' . $document, Correction::CANCELS);
        $ledger->adopt($blocked['original'], $blocked['record']->key, 'CZK', $k44['document_id'], null, 'Fakturoid correction', 'manager:7', Correction::CANCELS, 'cancel');
    } else {
        $ledger->abandon($blocked['record']->id, CorrectionAdoptions::NOT_DUE);
    }

    $before = array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, count($r->settlements)], ($this->ours)());
    $replay = ($this->cancel)();
    $offered = $this->actions->decisions($item);
    $closed = $action === ReviewActions::RECORD_EXTERNAL ? ($this->record)($item->id, $document)
        : $this->actions->decide($item->id, ReviewActions::NO_CORRECTION_DUE, 'manager:7', 'none due', false);
    $after = array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, count($r->settlements)], ($this->ours)());

    expect($replay->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'correction_documented'])
        ->and($offered)->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])
        ->and($closed->status)->toBe($action === ReviewActions::RECORD_EXTERNAL ? 'resolved' : 'dismissed')
        ->and(($this->items)())->toBe([])
        ->and(array_map(fn (array $r) => [$r[0], $r[1]], $after))->toBe(array_map(fn (array $r) => [$r[0], $r[1]], $before));
})->with([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('offers nothing for an order\'s CORRECTION_EXISTS whose details do not name its subject', function () {
    ($this->cancel)();
    [$item] = ($this->items)();
    $other = new \Elcreator\aFinaFakturoid\Review\ReviewItem($item->id, $item->connectionId, $item->environment, $item->code, $item->subjectKey,
        ['order_local_id' => '1002'] + $item->details, $item->count, $item->status, null, null, $item->createdAt, $item->updatedAt);

    expect($this->s['adoptions']->blocked($item))->not->toBeNull()
        ->and($this->s['adoptions']->blocked($other))->toBeNull();
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('applies a credit only to an invoice Fakturoid shows with an empty payments list', function () {
    expect(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'open', 'payments' => []]))->toBeTrue()
        ->and(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'sent']))->toBeFalse()
        ->and(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'open', 'payments' => null]))->toBeFalse()
        ->and(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'open', 'payments' => 'none']))->toBeFalse()
        ->and(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'paid', 'payments' => []]))->toBeFalse()
        ->and(\Elcreator\aFinaFakturoid\Refunds\Corrections::unpaid(['status' => 'open', 'payments' => [['id' => 1, 'amount' => '50.00']]]))->toBeFalse();
});

it('holds nothing and raises the review as before on an aFina whose ledger applies no credit to the original', function () {
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), applies: false);
    $corrections = new \Elcreator\aFinaFakturoid\Refunds\Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock'], $ledger);
    $cancellations = new \Elcreator\aFinaFakturoid\Refunds\Cancellations($this->s['runner'], $this->s['orderRefs'], $corrections, $this->s['queries'], $this->s['registry'],
        $this->s['reviews'], $this->s['settings'], $this->s['clock'], $this->s['issueIntents'], $this->s['financePayments']);
    $adoptions = new CorrectionAdoptions($this->s['connections'], $this->s['clients'], $this->s['orderRefs'], $corrections, $this->s['reviews'], $this->s['refundLog'], $this->s['settings']);
    $actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $adoptions);

    $receipt = $cancellations->order($this->s['connection'], fakturoidOrder(['total' => 12100, 'status' => 9]), $this->s['client'], '2026-12-08');
    [$item] = ($this->items)();

    expect($receipt['invoice']['review'] ?? null)->toBe(ReviewRequired::CORRECTION_EXISTS)
        ->and(($this->rest)())->toBeNull()
        ->and($actions->decisions($item))->toBe([])
        ->and($actions->resolve($item->id, 'manager:7', 'corrected by hand')->status)->toBe('resolved');
});

it('records the rest by hand, notes why aFina did not apply it when the invoice\'s money is in aFina, and closes the review', function () {
    // The order's payment captured in aFina Finance: the invoice has nothing open in aFina.
    $now = '2026-12-08 10:30:00.000';
    \Illuminate\Support\Facades\DB::table('afina_payments')->insert(['uuid' => '0192a4f0-1111-7000-8000-000000000001', 'connection_id' => 'c', 'provider' => 'card',
        'environment' => $this->s['connection']->environment(), 'commerce_source' => FAKTUROID_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001',
        'context' => '{}', 'amount_minor' => 12100, 'currency' => 'CZK', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12100,
        'create_operation_key' => 'acc12fkb-test-payment', 'created_at' => $now, 'updated_at' => $now]);
    ($this->cancel)();
    [$item] = ($this->items)();

    $closed = ($this->record)($item->id, (string) ($this->byHand)('96.80'));

    expect($closed->status)->toBe('resolved')
        ->and($closed->details['settlement_note'] ?? '')->toContain('did not apply it')
        ->and(($this->rest)())->toMatchObject(['status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'settlements' => []]);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina has no applied settlement (ACC-12s)');

it('records the rest by hand and applies nothing when Fakturoid shows a payment on the invoice', function () {
    ($this->cancel)();
    [$item] = ($this->items)();
    $this->s['client']->post('invoices/' . ($this->invoice)()['id'] . '/payments.json', ['paid_on' => '2026-12-08', 'amount' => '10.00']);

    $closed = ($this->record)($item->id, (string) ($this->byHand)('96.80'));

    expect($closed->status)->toBe('resolved')
        ->and($closed->details)->not->toHaveKey('settlement_note')
        ->and(($this->rest)())->toMatchObject(['status' => CorrectionRecord::ISSUED, 'settlements' => []]);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('takes the document id of the rest issued by hand from aFina\'s Reviews tab', function () {
    ($this->cancel)();
    [$item] = ($this->items)();
    $source = new \Elcreator\aFinaFakturoid\Review\FakturoidReviewInputs(fn () => $this->s['reviews'], fn () => $this->actions);
    $offered = $source->find((string) $item->id)->actions;

    expect(array_map(fn ($a) => $a->key, $offered))->toBe([ReviewActions::RECORD_EXTERNAL, ReviewActions::NO_CORRECTION_DUE])
        ->and(array_map(fn ($i) => [$i->key, $i->required], $offered[0]->inputs))->toBe([['document', true]]);

    $source->resolveWithInputs((string) $item->id, ReviewActions::RECORD_EXTERNAL, 'manager:7', '', ['document' => (string) ($this->byHand)('96.80')]);

    expect($this->s['reviews']->find($item->id)->status)->toBe('resolved')
        ->and(($this->rest)()->status)->toBe(CorrectionRecord::ISSUED);
})->skip(!interface_exists(\Elcreator\aFina\Review\ResolvesWithActionInputs::class), 'this aFina takes no action inputs')->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');
