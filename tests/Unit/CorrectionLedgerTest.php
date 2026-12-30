<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\Corrections;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

// ACC-12: the Fakturoid side of aFina's correction ledger.

if (!class_exists(CorrectionLedger::class)) {
    it('needs an aFina with the correction ledger')->skip('this aFina has no Documents\\Corrections');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], bool $vatPayer = true): void {
        if (!$vatPayer) {
            $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['vat_mode' => 'non_vat_payer']);
        }

        $this->s = fakturoidInbound($this->fake, array_replace_recursive(['invoice' => ['taxable_date' => 'issue_date']], $package));

        if (!$vatPayer) {
            $this->s['snapshots']->refresh($this->s['connection'], $this->s['client']);
            $this->s['connection'] = $this->s['repo']->get($this->s['connection']->id());
        }
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    $this->paid = function (array $o = []) {
        $order = ($this->order)($o);

        return $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c1', 'amount' => $order->total->amount_minor]));
    };
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded($o));
    $this->corrections = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'correction'));
    $this->original = fn () => $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
    $this->position = fn () => (new CorrectionQueries())->position(($this->original)());
    $this->ours = fn () => array_values(array_filter(($this->position)()->corrections, static fn (CorrectionRecord $r) => $r->source === LedgerCorrections::SOURCE));
    $this->key = fn (string $fact = 'refund-fact-1') => Corrections::operationKey($this->s['connection'], fakturoidOrder(), $fact);
    // An aFina payment of order 1001 and its refund, as aFina Finance holds them.
    $this->financeRefund = function (string $uuid, int $amount, string $status = 'confirmed'): void {
        $now = '2026-12-08 10:30:00.000';
        $payment = DB::table('afina_payments')->insertGetId(['uuid' => '0192a4f0-1111-7000-8000-000000000001', 'connection_id' => 'c', 'provider' => 'card',
            'environment' => $this->s['connection']->environment(), 'commerce_source' => FAKTUROID_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001',
            'context' => '{}', 'amount_minor' => 12100, 'currency' => 'CZK', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12100, 'create_operation_key' => 'acc12-test-payment',
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $payment, 'parent_fact_id' => 'fact-capture-1', 'amount_minor' => $amount, 'currency' => 'CZK',
            'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
    };
});

it('records a refund correction in the ledger, issued with its credit note', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 2420]);
    $again = ($this->refund)(['amount' => 2420]);
    [$record] = ($this->ours)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($record->id)->toBe($outcome->receipt['ledger_correction_id'])
        ->and($record)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'key' => ($this->key)(), 'documentId' => $outcome->receipt['document_id'],
            'netMinor' => -2420, 'direction' => CorrectionRecord::CREDIT, 'reasonCode' => 'refund', 'issuedOn' => '2026-12-08', 'route' => Correction::API])
        ->and(array_map(fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $record->lines))->toBe([['21', -2000, -420]])
        ->and($again->receipt['ledger_correction_id'])->toBe($record->id)
        ->and(($this->ours)())->toHaveCount(1)
        ->and(($this->position)()->remainingMinor)->toBe(12100 - 2420)
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('settles the correction by the aFina refund that paid it back, once, and leaves no correction due', function () {
    ($this->financeRefund)('0192a4f0-7c1e-7d3a-9b1e-00000000f001', 2420);
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 2420]);
    $again = ($this->refund)(['amount' => 2420]);
    [$record] = ($this->ours)();
    $position = ($this->position)();

    expect($outcome->receipt)->toHaveKey('ledger_settlement_id')
        ->and($again->receipt['ledger_settlement_id'])->toBe($outcome->receipt['ledger_settlement_id'])
        ->and($record->settlements)->toHaveCount(1)
        ->and($record->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => '0192a4f0-7c1e-7d3a-9b1e-00000000f001', 'amountMinor' => 2420,
            'currency' => 'CZK', 'settledOn' => '2026-12-08', 'actor' => LedgerCorrections::ACTOR])
        ->and($record->outstandingMinor())->toBe(0)
        ->and($position->duties(CorrectionDuty::SETTLE))->toBe([])
        ->and($position->duties(CorrectionDuty::CORRECT))->toBe([]);
});

it('tells a refund aFina does not know without failing the correction', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 2420]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['ledger_settlement_error' => 'refund_unknown'])
        ->and(($this->position)()->duties(CorrectionDuty::SETTLE)[0]->amountMinor)->toBe(2420);
});

it('reserves and blocks a second correction the invoice cannot take, so it stays due for a person', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    ($this->refund)(['factId' => 'refund-fact-1']);

    $second = ($this->refund)(['factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);
    $again = ($this->refund)(['factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);
    $issue = ($this->position)()->duties(CorrectionDuty::ISSUE);

    expect($second->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and($again->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, $r->blockedCode, $r->netMinor], ($this->ours)()))->toBe([
            [($this->key)('refund-fact-1'), CorrectionRecord::ISSUED, null, -2100],
            [($this->key)('refund-fact-2'), CorrectionRecord::PENDING, LedgerCorrections::SECOND_UNSUPPORTED, -2100],
        ])
        ->and($issue)->toHaveCount(1)
        ->and($issue[0])->toMatchObject(['amountMinor' => 2100, 'code' => LedgerCorrections::SECOND_UNSUPPORTED])
        ->and(($this->position)()->remainingMinor)->toBe(12100 - 4200);
});

it('keeps CORRECTION_EXISTS and holds nothing for a second refund of an invoice taken back in full', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    ($this->refund)(['factId' => 'refund-fact-1', 'amount' => 12100]);

    $second = ($this->refund)(['factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);

    expect($second->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->netMinor], ($this->ours)()))->toBe([[CorrectionRecord::ISSUED, -12100]])
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toBe([]);
});

it('abandons a VAT payer\'s correction Fakturoid refuses for its document type: nothing was issued', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::refused('document_type', 'is not included in the list'), 'POST', 'accounts/*/invoices.json');

    ($this->refund)();

    expect(array_map(fn (CorrectionRecord $r) => [$r->status, $r->blockedCode, $r->reasonCode], ($this->ours)()))->toBe([
        [CorrectionRecord::ABANDONED, null, LedgerCorrections::ISSUER_REFUSED],
    ]);
});

it('blocks the correction Fakturoid refuses as a second one, and issues it by the external route later', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::refused('correction_id', 'has already been corrected'), 'POST', 'accounts/*/invoices.json');

    $outcome = ($this->refund)();
    [$record] = ($this->ours)();
    $issued = app(CorrectionLedger::class)->record(new Correction(($this->original)(), LedgerCorrections::SOURCE, ($this->key)(), 'CZK', route: Correction::EXTERNAL,
        evidence: 'Fakturoid correction 2026-0007', actor: 'manager:7', issuedOn: '2026-12-09'));

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and($record)->toMatchObject(['status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::SECOND_UNSUPPORTED, 'netMinor' => -2100])
        ->and($issued)->toMatchObject(['id' => $record->id, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'blockedCode' => null]);
});

it('abandons a correction Fakturoid refuses for sure, and reserves it afresh under the next key when it is asked again', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::refused('lines', 'is invalid'), 'POST', 'accounts/*/invoices.json');

    $refused = ($this->refund)();
    $abandoned = ($this->ours)();
    $retried = $this->s['corrections']->issue($this->s['connection'], fakturoidOrder(), $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder()),
        (array) $this->s['client']->get('invoices/' . $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder())->id . '.json')->data,
        'refund-fact-1', [['name' => 'Refund', 'quantity' => '-1', 'unit_price' => '21.00', 'vat_rate' => '21']], Corrections::GROSS, '2026-12-08', 'refunds.reason', 2100,
        $this->s['client']);

    expect($refused->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], $abandoned))->toBe([[CorrectionRecord::ABANDONED, LedgerCorrections::ISSUER_REFUSED]])
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status], ($this->ours)()))->toBe([
            [($this->key)(), CorrectionRecord::ABANDONED], [($this->key)() . '/2', CorrectionRecord::ISSUED],
        ])
        ->and($retried['ledger_correction_id'])->toBe(($this->ours)()[1]->id)
        ->and(($this->position)()->remainingMinor)->toBe(12100 - 2100);
});

it('keeps a correction whose answer was lost reserved, and issues the same reservation once it is found', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $lost = ($this->refund)();
    $pending = ($this->ours)();
    $this->fake->advance(3600);
    $found = ($this->refund)();

    expect($lost->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->blockedCode], $pending))->toBe([[CorrectionRecord::PENDING, null]])
        ->and($found->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->id, $r->status], ($this->ours)()))->toBe([[$pending[0]->id, CorrectionRecord::ISSUED]]);
});

it('sends nothing when the ledger refuses the correction: another worker holds what is left', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    // Another worker reserved most of the invoice and has not issued it yet.
    app(CorrectionLedger::class)->reserve(new Correction(($this->original)(), 'manager', 'held-elsewhere', 'CZK', [new CorrectionLine('21', -8264, -1736)]));
    $this->fake->clearJournal();

    $outcome = ($this->refund)(['amount' => 2420]);

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_NOT_CORRECTABLE])
        ->and($this->s['reviews']->open($this->s['connection']->id())[0]->details)->toMatchArray(['reason' => 'exceeds_correctable'])
        ->and($this->fake->calls('POST', 'accounts/*/invoices.json'))->toBe([])
        ->and(($this->ours)())->toBe([]);
});

it('abandons a reservation the issued credit note does not match and records the credit note as Fakturoid issued it', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');

    $outcome = ($this->refund)();
    $records = ($this->ours)();
    $credit = $this->s['queries']->find($records[1]->documentId);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->s['reviews']->open($this->s['connection']->id()))[0]->code)->toBe(ReviewRequired::CORRECTION_TOTAL_MISMATCH)
        ->and($credit->kind)->toBe(\Elcreator\aFina\Documents\LegalDocument::CREDIT_NOTE)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, $r->reasonCode, $r->netMinor, $r->documentId !== null], $records))->toBe([
            [($this->key)(), CorrectionRecord::ABANDONED, LedgerCorrections::TOTAL_DIFFERS, -2100, false],
            [($this->key)() . '/2', CorrectionRecord::ISSUED, 'refund', -$credit->totals->total->amount_minor, true],
        ])
        ->and($credit->totals->total->amount_minor)->not->toBe(2100);
});

it('blocks a non-payer\'s partial refund Fakturoid cannot correct, for a person to issue', function () {
    ($this->setUp)([], false);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);

    $partial = ($this->refund)(['amount' => 4000]);

    expect($partial->receipt)->toMatchArray(['review' => ReviewRequired::PARTIAL_REFUND_NON_VAT])
        ->and(array_map(fn (CorrectionRecord $r) => [$r->status, $r->blockedCode, $r->netMinor], ($this->ours)()))->toBe([
            [CorrectionRecord::PENDING, LedgerCorrections::TYPE_UNSUPPORTED, -4000],
        ]);
});

// Known limit (kernel 0.1.81): a non-payer's storno cancels the invoice in place, with no correcting document for the
// ledger to record or a refund to settle; aFina lists the refund as correction_due until it can hold one.
it('records nothing in the ledger for a non-payer\'s full refund that cancels the invoice in place', function () {
    ($this->setUp)([], false);
    ($this->financeRefund)('0192a4f0-7c1e-7d3a-9b1e-00000000f001', 10000);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);

    $full = ($this->refund)(['amount' => 10000]);
    $position = ($this->position)();

    expect($full->receipt)->toMatchArray(['cancelled' => $full->receipt['invoice_id']])
        ->and($full->receipt)->not->toHaveKey('ledger_correction_id')
        ->and(($this->corrections)())->toBe([])
        ->and($position->corrections)->toBe([])
        ->and(array_map(fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->refundId], $position->duties))
        ->toBe([[CorrectionDuty::CORRECT, 10000, '0192a4f0-7c1e-7d3a-9b1e-00000000f001']]);
});

it('records a cancelled order\'s correction of its unpaid invoice in full', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));
    [$record] = ($this->ours)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($record)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'reasonCode' => 'cancel', 'netMinor' => -12100,
            'key' => Corrections::operationKey($this->s['connection'], fakturoidOrder(), Corrections::CANCEL)])
        ->and(($this->position)()->remainingMinor)->toBe(0);
});

it('applies a cancelled order\'s correction of its unpaid invoice to that invoice, so no settlement stays due', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));
    $again = $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));
    [$record] = ($this->ours)();
    $position = ($this->position)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($record)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'netMinor' => -12100])
        ->and(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $record->settlements))->toBe([[Settlement::APPLIED, ($this->original)(), 12100]])
        ->and($position->remainingMinor)->toBe(0)
        ->and($position->duties(CorrectionDuty::SETTLE))->toBe([])
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina has no applied settlement (ACC-12s)');

it('issues a cancelled order\'s correction of its unpaid invoice and applies nothing on an aFina whose ledger applies no credit to the original', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $old = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), applies: false);
    $corrections = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock'], $old);
    $cancellations = new \Elcreator\aFinaFakturoid\Refunds\Cancellations($this->s['runner'], $this->s['orderRefs'], $corrections, $this->s['queries'], $this->s['registry'],
        $this->s['reviews'], $this->s['settings'], $this->s['clock'], $this->s['issueIntents'], $this->s['financePayments']);

    $receipt = $cancellations->order($this->s['connection'], fakturoidOrder(['total' => 12100, 'status' => 9]), $this->s['client'], '2026-12-08');
    [$record] = ($this->ours)();

    expect($receipt['invoice'])->not->toHaveKey('ledger_applied_id')->not->toHaveKey('ledger_applied_error')
        ->and($record)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'netMinor' => -12100])
        ->and($record->settlements)->toBe([])
        ->and($old->apply($record->id, ($this->original)(), 'CZK', '2026-12-08'))->toBeNull()
        ->and(($this->ours)()[0]->settlements)->toBe([]);
});

it('holds the rest of an unpaid invoice a cancelled order leaves after a partial correction, blocked, once', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $refund = ($this->refund)(['amount' => 2420]);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));
    $cancel = fn () => $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));

    $first = $cancel();
    $second = $cancel();
    $rest = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->relation === Correction::CANCELS));
    $items = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::CORRECTION_EXISTS));

    expect($refund->receipt)->toHaveKey('correction_id')
        ->and($first->receipt['cancellation']['invoice']['review'] ?? null)->toBe(ReviewRequired::CORRECTION_EXISTS)
        ->and($second->receipt['cancellation']['invoice']['review_id'] ?? null)->toBe($first->receipt['cancellation']['invoice']['review_id'])
        ->and($rest)->toHaveCount(1)
        ->and($rest[0])->toMatchObject(['status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::SECOND_UNSUPPORTED, 'netMinor' => -9680, 'reasonCode' => 'cancel',
            'key' => Corrections::operationKey($this->s['connection'], fakturoidOrder(), Corrections::CANCEL_REST)])
        ->and($items)->toHaveCount(1)
        ->and($items[0]->subjectKey)->toBe('order:' . FAKTUROID_TEST_SOURCE . ':1001')
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toHaveCount(1);
})->skip(!defined(Settlement::class . '::APPLIED'), 'this aFina holds no rest: its ledger applies no credit (ACC-12s, 0.1.84)');

it('holds nothing for the rest of a cancelled order\'s invoice on an aFina without the ledger, and raises the review as before', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    ($this->refund)(['amount' => 2420]);
    $without = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock']);
    $issued = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());

    expect($without->holdCancelRest($this->s['connection'], fakturoidOrder(), $issued))->toBeFalse()
        ->and(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->relation === Correction::CANCELS))->toBe([]);
});

it('settles a bank transfer sent back by hand as an external refund once Fakturoid recorded its payment back', function (bool $ledger) {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    // ACC-07: the same for a bank payment the external money ledger adopted.
    $this->s['ledgerOn']['on'] = $ledger;
    $receipt = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Proforma\ProformaExporter::MANUAL, 'console');
    $this->fake->merchant()->bankTransfer($receipt['variable_symbol'], 121.00, '2026-12-08');
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $command = fn () => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\RefundCommand(), ['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08',
        '--reason' => 'sent back by bank'], $this->s['reader'], $this->s['connections'], $this->s['orderRefs'], $this->s['clients'], $this->s['refunds'], $this->s['reviews'],
        $this->s['settings']);

    [$code] = $command();
    [$again] = $command();
    $correction = ($this->corrections)()[0];
    [$record] = ($this->ours)();

    expect([$code, $again])->toBe([0, 0])
        ->and($record)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'netMinor' => -2420])
        ->and($record->settlements)->toHaveCount(1)
        ->and($record->settlements[0])->toMatchObject(['kind' => Settlement::EXTERNAL_REFUND, 'ref' => 'fakturoid-payment-' . $correction['payments'][0]['id'],
            'amountMinor' => 2420, 'settledOn' => '2026-12-08', 'evidence' => 'Fakturoid payment ' . $correction['payments'][0]['id'] . ' of correction ' . $correction['number']])
        ->and(($this->position)()->duties(CorrectionDuty::SETTLE))->toBe([])
        ->and(DB::table('fakturoid_advances')->value('ledger_movement') !== null)->toBe($ledger && class_exists(\Elcreator\aFina\Finance\External\ExternalMoneyLedger::class));
})->with(['captured before the ledger' => false, 'adopted by the ledger' => true]);

it('issues the reservation of a cancel correction its delivery left between the reference and the record', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $key = Corrections::operationKey($this->s['connection'], fakturoidOrder(), Corrections::CANCEL);
    // The delivery reserved the correction and stopped after Fakturoid issued it, before the ledger heard of it.
    app(CorrectionLedger::class)->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, $key, 'CZK', [new CorrectionLine('21', -10000, -2100)], reasonCode: 'cancel'));
    $without = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock']);
    $issued = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());
    $invoice = (array) $this->s['client']->get("invoices/{$issued->id}.json")->data;
    $without->issue($this->s['connection'], fakturoidOrder(), $issued, $invoice, Corrections::CANCEL, Corrections::cancelLines($invoice),
        (string) $invoice['vat_price_mode'], '2026-12-08', 'orders.cancel_reason', 12100, $this->s['client']);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));
    $position = ($this->position)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, $r->documentId !== null], ($this->ours)()))->toBe([[$key, CorrectionRecord::ISSUED, true]])
        ->and($position->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and($position->duties(CorrectionDuty::REVIEW))->toBe([])
        ->and($position->remainingMinor)->toBe(0);

    // The credit of the unpaid invoice is applied to it, as on the delivery's first pass.
    if (defined(Settlement::class . '::APPLIED')) {
        expect(array_map(fn ($s) => [$s->kind, $s->amountMinor], ($this->ours)()[0]->settlements))->toBe([[Settlement::APPLIED, 12100]])
            ->and($position->duties(CorrectionDuty::SETTLE))->toBe([]);
    }
});

it('works as before on an aFina without the correction ledger', function () {
    $this->s['corrections'] = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock'], null);
    ($this->paid)();
    $this->fake->advance(3600);
    $issued = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());

    $receipt = $this->s['corrections']->issue($this->s['connection'], fakturoidOrder(), $issued, (array) $this->s['client']->get("invoices/{$issued->id}.json")->data,
        'refund-fact-1', [['name' => 'Refund', 'quantity' => '-1', 'unit_price' => '21.00', 'vat_rate' => '21']], Corrections::GROSS, '2026-12-08', 'refunds.reason', 2100,
        $this->s['client']);

    expect($receipt)->toHaveKey('correction_id')
        ->and($receipt)->not->toHaveKey('ledger_correction_id')
        ->and(DB::table('afina_document_corrections')->count())->toBe(0);
});

it('records a correction issued before the ledger from its credit note when it is met again', function () {
    $without = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock']);
    ($this->paid)();
    $this->fake->advance(3600);
    $issued = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());
    $issue = fn (Corrections $c) => $c->issue($this->s['connection'], fakturoidOrder(), $issued, (array) $this->s['client']->get("invoices/{$issued->id}.json")->data,
        'refund-fact-1', [['name' => 'Refund', 'quantity' => '-1', 'unit_price' => '21.00', 'vat_rate' => '21']], Corrections::GROSS, '2026-12-08', 'refunds.reason', 2100,
        $this->s['client']);

    $before = $issue($without);
    $writes = count($this->fake->writes());
    $after = $issue($this->s['corrections']);

    expect($before)->not->toHaveKey('ledger_correction_id')
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(array_map(fn (CorrectionRecord $r) => [$r->id, $r->status, $r->netMinor, $r->documentId], ($this->ours)()))->toBe([
            [$after['ledger_correction_id'], CorrectionRecord::ISSUED, -2100, $before['document_id']],
        ]);
});

it('skips the ledger while aFina\'s migrations have not made its tables', function () {
    \Illuminate\Support\Facades\Schema::drop('afina_document_correction_settlements');
    \Illuminate\Support\Facades\Schema::drop('afina_document_correction_lines');
    \Illuminate\Support\Facades\Schema::drop('afina_document_corrections');
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)();

    expect(LedgerCorrections::make()->installed())->toBeFalse()
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->not->toHaveKey('ledger_correction_id')
        ->and(($this->corrections)())->toHaveCount(1);
});

it('issues nothing when the ledger\'s tables are there but asking them fails', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    // Any failure but a missing table: here the database is busy when the ledger is asked.
    DB::connection()->beforeExecuting(function (string $query) {
        if (str_contains($query, 'afina_document_corrections')) {
            throw new \Illuminate\Database\QueryException('sqlite', $query, [], new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
        }
    });
    $this->fake->clearJournal();

    $outcome = ($this->refund)();

    expect(fn () => LedgerCorrections::make()->installed())->toThrow(\Illuminate\Database\QueryException::class)
        ->and($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($this->fake->calls('POST', 'accounts/*/invoices.json'))->toBe([]);
});

it('reads a missing table from the SQLSTATE of MySQL, SQL Server and PostgreSQL', function (string $state) {
    DB::connection()->beforeExecuting(function (string $query) use ($state) {
        if (str_contains($query, 'afina_document_corrections')) {
            // PDO keeps the SQLSTATE as the exception's (string) code.
            $pdo = new class ("SQLSTATE[{$state}]: table not found", $state) extends \PDOException {
                public function __construct(string $message, string $state)
                {
                    parent::__construct($message);
                    $this->code = $state;
                }
            };

            throw new \Illuminate\Database\QueryException('mysql', $query, [], $pdo);
        }
    });

    expect(LedgerCorrections::make()->installed())->toBeFalse();
})->with(['42S02', '42P01']);

it('records a credit note that differs from a second reservation under the next key, and finds it there again', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::refused('lines', 'is invalid'), 'POST', 'accounts/*/invoices.json');
    ($this->refund)();
    $this->fake->switch('correction_ignores_price_mode');
    $invoice = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());

    $issue = function () use ($invoice) {
        try {
            return $this->s['corrections']->issue($this->s['connection'], fakturoidOrder(), $invoice, (array) $this->s['client']->get('invoices/' . $invoice->id . '.json')->data,
                'refund-fact-1', [['name' => 'Refund', 'quantity' => '-1', 'unit_price' => '21.00', 'vat_rate' => '21']], Corrections::GROSS, '2026-12-08', 'refunds.reason', 2100,
                $this->s['client']);
        } catch (ReviewRequired $e) {
            return $e->code;
        }
    };
    $issue();

    $records = ($this->ours)();
    $again = LedgerCorrections::make()->record(($this->original)(), ($this->key)(), 'CZK', [], $records[2]->documentId, null, 'refund');
    $retried = $issue();

    expect(array_map(fn (CorrectionRecord $r) => [$r->key, $r->status], $records))->toBe([
        [($this->key)(), CorrectionRecord::ABANDONED], [($this->key)() . '/2', CorrectionRecord::ABANDONED], [($this->key)() . '/3', CorrectionRecord::ISSUED],
    ])
        ->and($again)->toBe(['id' => $records[2]->id, 'status' => CorrectionRecord::ISSUED])
        ->and($retried)->toMatchArray(['ledger_correction_id' => $records[2]->id])->not->toHaveKey('ledger_error')
        ->and(($this->ours)())->toHaveCount(3)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('splits gross prices at their rate and taxes net prices, per rate', function () {
    expect(Corrections::ledgerRates([['quantity' => '-1', 'unit_price' => '24.20', 'vat_rate' => '21']], Corrections::GROSS, 'CZK'))->toBe(['21' => [-2000, -420]])
        ->and(Corrections::ledgerRates([
            ['quantity' => '-2', 'unit_price' => '50.00', 'vat_rate' => '21'],
            ['quantity' => '-1', 'unit_price' => '100.00', 'vat_rate' => '12'],
            ['quantity' => '-1', 'unit_price' => '0.04', 'vat_rate' => '0'],
        ], 'without_vat', 'CZK'))->toBe(['21' => [-10000, -2100], '12' => [-10000, -1200], '0' => [-4, 0]]);
});

it('multiplies a unit price finer than the currency by its quantity before rounding to minor units', function () {
    expect(Corrections::ledgerRates([
        ['quantity' => '-3', 'unit_price' => '0.333', 'vat_rate' => '0'],
        ['quantity' => '-1000', 'unit_price' => '0.0042', 'vat_rate' => '21'],
    ], 'without_vat', 'CZK'))->toBe(['0' => [-100, 0], '21' => [-420, -88]]);
});

// ACC-12fk-x: a reservation reissued as the credit note Fakturoid issued.

/** The refund's correction reserved with 21.00 while its credit note comes to 25.41, and another correction under the next key. */
function fakturoidReissueCase(object $t): object
{
    ($t->paid)();
    $t->fake->advance(3600);
    $t->fake->switch('correction_ignores_price_mode');
    $t->issued = $t->s['orderRefs']->invoice($t->s['connection'], fakturoidOrder());
    $t->issue = fn (?LedgerCorrections $ledger = null, int $expected = 2100, string $ref = 'refund-fact-1') => (new Corrections($t->s['issuer'], $t->s['issueIntents'], $t->s['orderRefs'], $t->s['recorder'], $t->s['queries'],
        $t->s['registry'], $t->s['runner'], $t->s['reviews'], $t->s['settings'], $t->s['clock'], $ledger))->issue($t->s['connection'], fakturoidOrder(), $t->issued,
            (array) $t->s['client']->get("invoices/{$t->issued->id}.json")->data, $ref, [['name' => 'Refund', 'quantity' => '-1', 'unit_price' => '21.00', 'vat_rate' => '21']],
            Corrections::GROSS, '2026-12-08', 'refunds.reason', $expected, $t->s['client']);
    $t->reserveAs = fn (string $key, int $base, int $vat) => (new CorrectionLedger())->reserve(new Correction(($t->original)(), LedgerCorrections::SOURCE, $key, 'CZK',
        [new CorrectionLine('21', $base, $vat)], reasonCode: 'refund'));
    $t->states = fn () => array_map(fn (CorrectionRecord $r) => [$r->key, $r->status, $r->documentId !== null], ($t->ours)());

    return $t;
}

dataset('reissue', [
    'reissue()' => fn () => method_exists(CorrectionLedger::class, 'reissue') ? true : test()->markTestSkipped('this aFina has no reissue() (0.1.85)'),
    'an aFina without it' => fn () => false,
]);

it('reissues the reservation as the credit note, and a repeat finds it', function (bool $reissues) {
    fakturoidReissueCase($this);
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);

    $receipt = ($this->issue)($ledger);
    $again = ($this->issue)($ledger);
    $records = ($this->ours)();

    expect(($this->states)())->toBe([[($this->key)(), CorrectionRecord::ABANDONED, false], [($this->key)() . '/2', CorrectionRecord::ISSUED, true]])
        ->and($receipt['ledger_correction_id'])->toBe($records[1]->id)
        ->and($again['ledger_correction_id'])->toBe($records[1]->id)
        ->and($records[0]->reissuedAs ?? null)->toBe($reissues ? $records[1]->id : null)
        ->and(($this->corrections)())->toHaveCount(1);
})->with('reissue');

it('keeps the reservation when the credit note cannot be recorded, and records it on the next delivery', function (bool $reissues) {
    fakturoidReissueCase($this);
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);
    DB::unprepared("CREATE TRIGGER acc12_stop BEFORE INSERT ON afina_document_corrections WHEN NEW.status = 'issued' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => ($this->issue)($ledger))->toThrow(Exception::class, 'stopped')
        ->and(($this->states)())->toBe([[($this->key)(), CorrectionRecord::PENDING, false]]);

    DB::unprepared('DROP TRIGGER acc12_stop');

    expect(($this->issue)($ledger))->toHaveKey('ledger_correction_id')
        ->and(($this->states)())->toBe([[($this->key)(), CorrectionRecord::ABANDONED, false], [($this->key)() . '/2', CorrectionRecord::ISSUED, true]])
        ->and(($this->corrections)())->toHaveCount(1);
})->with('reissue');

it('keeps the reservation and asks a person when the next key holds another correction', function (bool $reissues) {
    fakturoidReissueCase($this);
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);
    ($this->reserveAs)(($this->key)() . '/2', -100, -21);

    // The total is the expected one, so only the ledger's refusal raises the review.
    $receipt = ($this->issue)($ledger, 2541);
    ($this->issue)($ledger, 2541);
    $reviews = $this->s['reviews']->open($this->s['connection']->id());

    expect($receipt)->toMatchArray(['ledger_error' => LedgerCorrections::TARGET_TAKEN, 'review' => ReviewRequired::CORRECTION_TOTAL_MISMATCH])
        ->and(($this->states)())->toBe([[($this->key)() . '/2', CorrectionRecord::PENDING, false], [($this->key)(), CorrectionRecord::PENDING, false]])
        ->and($reviews)->toHaveCount(1)
        ->and($reviews[0]->details)->toMatchArray(['ledger_error' => LedgerCorrections::TARGET_TAKEN, 'expected_minor' => -2541, 'total_minor' => -2541]);

    // Once a person closed it, a repeat asks about the total no more, only about the reservation that still stands.
    $this->s['reviews']->resolve($reviews[0]->id, 'manager:7', 'checked');
    expect(($this->issue)($ledger, 2541))->not->toHaveKey('review')
        ->and(array_map(static fn ($r) => $r->code, $this->s['reviews']->open($this->s['connection']->id())))->toBe([ReviewRequired::CORRECTION_NOT_RECORDED])
        ->and(($this->ours)()[1]->status)->toBe(CorrectionRecord::PENDING);
})->with('reissue');

it('keeps the reservation and asks a person when the ledger refuses the reissued credit note', function (bool $reissues) {
    fakturoidReissueCase($this);
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);
    // 25.40 of the invoice is left beside this one: the reserved 21.00 fits, the credit note's 25.41 does not.
    ($this->reserveAs)(($this->key)('refund-fact-2'), -7901, -1659);

    // The total is the expected one, so only the ledger's refusal raises the review.
    $receipt = ($this->issue)($ledger, 2541);
    ($this->issue)($ledger, 2541);
    $reviews = $this->s['reviews']->open($this->s['connection']->id());

    expect($receipt)->toMatchArray(['ledger_error' => 'exceeds_correctable', 'review' => ReviewRequired::CORRECTION_TOTAL_MISMATCH])
        ->and(($this->states)())->toBe([[($this->key)('refund-fact-2'), CorrectionRecord::PENDING, false], [($this->key)(), CorrectionRecord::PENDING, false]])
        ->and($reviews)->toHaveCount(1)
        ->and($reviews[0]->details)->toMatchArray(['ledger_error' => 'exceeds_correctable', 'expected_minor' => -2541, 'total_minor' => -2541]);
})->with('reissue');

it('asks a person about a next key held by another correction also when the total was accepted before, but not after a dismissal', function (bool $dismissed) {
    fakturoidReissueCase($this);
    $review = $this->s['reviews']->find(($this->issue)()['review_id']);
    $this->s['reviews']->{$dismissed ? 'dismiss' : 'resolve'}($review->id, 'manager:7', 'total checked');
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries());
    ($this->reserveAs)(($this->key)(), -1736, -364);
    ($this->reserveAs)(($this->key)() . '/2', -100, -21);

    $receipt = ($this->issue)($ledger);

    if ($dismissed) {
        // Final: no refund payment is recorded, whatever the ledger says.
        expect($receipt)->toMatchArray(['ledger_error' => LedgerCorrections::TARGET_TAKEN, 'review_dismissed' => $review->id])->not->toHaveKey('review');

        return;
    }

    expect($receipt)->toMatchArray(['ledger_error' => LedgerCorrections::TARGET_TAKEN, 'review' => ReviewRequired::CORRECTION_TOTAL_MISMATCH])
        ->and($receipt['review_id'])->not->toBe($review->id);

    // Accepted with the conflict on it, it is not asked again.
    $this->s['reviews']->resolve($receipt['review_id'], 'manager:7', 'conflict checked');
    expect(($this->issue)($ledger))->not->toHaveKey('review');
})->with(['accepted' => false, 'dismissed' => true]);

it('asks a person when a cancel correction met again cannot be reissued, and keeps its reservation', function (string $other, string $error) {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], \Elcreator\aFinaFakturoid\Export\InvoiceExporter::MANUAL);
    $this->fake->advance(3600);
    $key = Corrections::operationKey($this->s['connection'], fakturoidOrder(), Corrections::CANCEL);
    $without = new Corrections($this->s['issuer'], $this->s['issueIntents'], $this->s['orderRefs'], $this->s['recorder'], $this->s['queries'],
        $this->s['registry'], $this->s['runner'], $this->s['reviews'], $this->s['settings'], $this->s['clock']);
    $issued = $this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder());
    $invoice = (array) $this->s['client']->get("invoices/{$issued->id}.json")->data;

    // Another correction holds 1.21: under the next key, or elsewhere, where the whole credit note no longer fits.
    foreach ([$key => [-9000, -1890], $key . $other => [-100, -21]] as $k => [$base, $vat]) {
        (new CorrectionLedger())->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, $k, 'CZK', [new CorrectionLine('21', $base, $vat)], reasonCode: 'cancel'));
    }

    $correction = $without->issue($this->s['connection'], fakturoidOrder(), $issued, $invoice, Corrections::CANCEL, Corrections::cancelLines($invoice),
        (string) $invoice['vat_price_mode'], '2026-12-08', 'orders.cancel_reason', 12100, $this->s['client']);
    $receipt = $this->s['corrections']->recordCancelInLedger($this->s['connection'], fakturoidOrder(), $issued,
        $this->s['orderRefs']->correction($this->s['connection'], fakturoidOrder()), $correction, $invoice);

    expect($receipt)->toMatchArray(['ledger_error' => $error, 'review' => ReviewRequired::CORRECTION_TOTAL_MISMATCH])
        ->and(array_map(fn (CorrectionRecord $r) => $r->status, ($this->ours)()))->toBe([CorrectionRecord::PENDING, CorrectionRecord::PENDING]);

    // Accepted and refused again: a person releases what is held for the cancellation, and the order's next event asks nothing.
    $again = fn () => $this->s['corrections']->recordCancelInLedger($this->s['connection'], fakturoidOrder(), $issued,
        $this->s['orderRefs']->correction($this->s['connection'], fakturoidOrder()), $correction, $invoice);
    $this->s['reviews']->resolve($receipt['review_id'], 'manager:7', 'accepted');
    $item = $again()['ledger_review_id'];
    (new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']))->decide($item, 'no_correction_due', 'manager:7', 'not counted');

    expect($again())->toHaveKey('ledger_released')->not->toHaveKey('ledger_error')
        ->and((new CorrectionQueries())->position(($this->original)())->corrections[0]->status)->toBe(CorrectionRecord::ABANDONED)
        ->and($this->s['reviews']->open($this->s['connection']->id()))->toBe([]);
})->with([
    'the next key is taken' => ['/2', LedgerCorrections::TARGET_TAKEN],
    'more than is left' => ['/other', 'exceeds_correctable'],
]);

it('reads the same credit note under the next key as done and keeps the reservation', function (bool $reissues) {
    fakturoidReissueCase($this);
    $document = ($this->issue)()['document_id'];
    $done = (new CorrectionLedger())->record(new Correction(($this->original)(), LedgerCorrections::SOURCE, ($this->key)() . '/2', 'CZK', [], documentId: $document, issuedOn: '2026-12-08', reasonCode: 'refund'));
    ($this->reserveAs)(($this->key)(), -1736, -364);

    $receipt = ($this->issue)(new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues));

    expect($receipt)->toMatchArray(['ledger_correction_id' => $done->id])->not->toHaveKey('ledger_error')
        ->and(($this->states)())->toBe([[($this->key)() . '/2', CorrectionRecord::ISSUED, true], [($this->key)(), CorrectionRecord::PENDING, false]]);
})->with('reissue');

it('finds the corrections under the next keys of an operation key close to the length limit', function (bool $reissues) {
    fakturoidReissueCase($this);
    $document = ($this->issue)()['document_id'];
    $key = str_pad('afinafakturoid/long/', 191, 'k');
    $next = InvoiceIssuer::key($key . '/2');
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);
    $adopt = fn () => $ledger->adopt(($this->original)(), $key, 'CZK', $document, '2026-12-08', 'by hand', 'manager:7');
    ($this->reserveAs)($key, -1736, -364);

    $adopted = $adopt();

    // A stale repeat still names the first key.
    expect($adopt())->toBe($adopted)
        ->and(($this->states)())->toBe([[$key, CorrectionRecord::ABANDONED, false], [$next, CorrectionRecord::ISSUED, true]])
        ->and($ledger->documented(($this->original)(), $key, CorrectionAdoptions::NOT_DUE)?->id)->toBe($adopted['id'])
        ->and($ledger->prior(($this->original)(), $key))->toBe([])
        ->and($ledger->taken(($this->original)(), $key))->toBe(['taken' => [], 'unknown' => false]);
})->with('reissue');

it('adopts a reservation held under a next key and finds it by the operation\'s own key', function (bool $reissues) {
    fakturoidReissueCase($this);
    $document = ($this->issue)()['document_id'];
    $key = str_pad('afinafakturoid/long/', 191, 'k');
    $next = InvoiceIssuer::key($key . '/2');
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), reissues: $reissues);
    $ledger->abandon(($this->reserveAs)($key, -1736, -364)->id, LedgerCorrections::ISSUER_REFUSED);
    ($this->reserveAs)($next, -1736, -364);

    expect($ledger->pending(($this->original)(), $key)?->key)->toBe($next);

    $adopted = $ledger->adopt(($this->original)(), $next, 'CZK', $document, '2026-12-08', 'by hand', 'manager:7', base: $key);

    expect($ledger->documented(($this->original)(), $key, CorrectionAdoptions::NOT_DUE)?->id)->toBe($adopted['id'])
        ->and(($this->ours)()[2]->key)->toBe(InvoiceIssuer::key($key . '/3'));
})->with('reissue');

// A credit note of 25.41 stands for a reservation of 21.00, 25.40 is left of the invoice, and a person accepted the total.
function fakturoidRefusedAgain(object $t): object
{
    fakturoidReissueCase($t);
    $t->ledger = LedgerCorrections::make();
    ($t->reserveAs)(($t->key)('refund-fact-2'), -7901, -1659);
    $t->s['reviews']->resolve(($t->issue)($t->ledger)['review_id'], 'manager:7', 'total accepted');
    $t->receipt = ($t->issue)($t->ledger);
    $t->actions = new ReviewActions($t->s['reviews'], $t->s['refundLog'], $t->s['allocations'], $t->s['adoptions']);
    $t->item = $t->s['reviews']->find($t->receipt['ledger_review_id']);
    // What stood in the way is gone.
    $t->free = fn () => $t->ledger->abandon(array_values(array_filter(($t->ours)(), fn (CorrectionRecord $r) => $r->key === ($t->key)('refund-fact-2')))[0]->id, 'test');
    $t->own = static fn (array $states) => array_values(array_filter($states, fn (array $s) => str_starts_with($s[0], ($t->key)())));
    $t->record = fn (string $actor = 'manager:7') => $t->actions->decideWithInputs($t->item->id, ReviewActions::RECORD_EXTERNAL, $actor, 'checked', [ReviewActions::INPUT_DOCUMENT => (string) $t->receipt['correction_id']]);

    return $t;
}

it('offers to record or release a reservation the ledger refuses again after the total was accepted, to people only', function () {
    fakturoidRefusedAgain($this);

    expect($this->receipt)->toMatchArray(['ledger_error' => 'exceeds_correctable'])->not->toHaveKey('review')
        ->and($this->item->code)->toBe(ReviewRequired::CORRECTION_NOT_RECORDED)
        ->and($this->item->details)->toMatchArray(['correction_id' => $this->receipt['correction_id'], 'ledger_error' => 'exceeds_correctable'])
        ->and($this->actions->decisions($this->item))->toBe(['record_external', 'no_correction_due'])
        ->and(fn () => ($this->record)('mcp:5'))->toThrow(ReviewException::class)
        ->and(fn () => $this->actions->decide($this->item->id, 'no_correction_due', 'mcp:5', 'why'))->toThrow(ReviewException::class)
        ->and(fn () => $this->actions->decide($this->item->id, 'no_correction_due', 'manager:7', ' '))->toThrow(ReviewException::class)
        ->and(fn () => $this->actions->resolve($this->item->id, 'manager:7', 'done'))->toThrow(ReviewException::class)
        ->and(fn () => $this->actions->dismiss($this->item->id, 'manager:7', 'done'))->toThrow(ReviewException::class)
        ->and(($this->own)(($this->states)()))->toBe([[($this->key)(), CorrectionRecord::PENDING, false]]);
});

it('leaves the item of the order alone when another correction of it is asked for: an invoice takes one', function (string $ref, bool $multiple) {
    fakturoidRefusedAgain($this);
    ($this->free)();
    $this->fake->switch('correction_multiple', $multiple);
    $before = $this->s['reviews']->find($this->item->id);

    expect(fn () => ($this->issue)($this->ledger, 2100, $ref))->toThrow(\Elcreator\aFinaFakturoid\Exceptions\ReviewRequired::class, 'one invoice takes one correction')
        ->and($this->s['reviews']->find($this->item->id))->toEqual($before)
        ->and($before->isOpen())->toBeTrue()
        ->and($this->ledger->reserved(($this->original)(), ($this->key)()))->toHaveCount(1)
        ->and(($this->corrections)())->toHaveCount(1);
})->with(['another refund' => 'refund-fact-3', 'the cancellation' => Corrections::CANCEL])->with([false, true]);

it('keeps the item open with the reason when the ledger refuses the outcome too, and records the credit note once it can', function () {
    fakturoidRefusedAgain($this);
    $writes = count($this->fake->writes('accounts/*/invoices*'));

    expect(fn () => ($this->record)())->toThrow(ReviewException::class, 'exceeds_correctable')
        ->and($this->s['reviews']->find($this->item->id)->isOpen())->toBeTrue();

    ($this->free)();
    $closed = ($this->record)();
    $issued = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED));
    $again = ($this->issue)($this->ledger);

    expect($closed->status)->toBe('resolved')
        ->and($issued)->toHaveCount(1)
        ->and([$issued[0]->route, $issued[0]->netMinor, $issued[0]->documentId])->toBe([Correction::EXTERNAL, -2541, $this->receipt['document_id']])
        // The next delivery goes on with it and records nothing more.
        ->and($again)->toMatchArray(['ledger_correction_id' => $issued[0]->id])->not->toHaveKey('ledger_error')
        ->and(count(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED)))->toBe(1)
        ->and($this->s['reviews']->open($this->s['connection']->id()))->toBe([])
        ->and(count($this->fake->writes('accounts/*/invoices*')))->toBe($writes);
});

it('releases the reservation while the credit note stays in Fakturoid, and a later delivery does not count it', function () {
    fakturoidRefusedAgain($this);
    $writes = count($this->fake->writes('accounts/*/invoices*'));
    $closed = $this->actions->decide($this->item->id, 'no_correction_due', 'manager:7', 'counted by hand');
    ($this->free)();
    $again = ($this->issue)($this->ledger);

    expect($closed->status)->toBe('dismissed')
        ->and(($this->own)(($this->states)()))->toBe([[($this->key)(), CorrectionRecord::ABANDONED, false]])
        ->and($again)->toHaveKey('ledger_released')->not->toHaveKeys(['ledger_error', 'ledger_correction_id', 'review'])
        ->and($this->s['reviews']->open($this->s['connection']->id()))->toBe([])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(count($this->fake->writes('accounts/*/invoices*')))->toBe($writes);
});

it('settles once when a delivery records the credit note while a person decides', function (string $action) {
    fakturoidRefusedAgain($this);
    $stale = $this->s['adoptions']->blocked($this->item);
    ($this->free)();
    $delivered = ($this->issue)($this->ledger);
    $act = fn () => $action === 'record' ? $this->s['adoptions']->adopt($this->item, $stale, (string) $this->receipt['correction_id'], 'manager:7', 'checked', true)
        : $this->s['adoptions']->abandon($this->item, $stale, 'manager:7', 'not counted');

    expect($act)->toThrow(ReviewException::class, 'not_pending')
        ->and(array_column(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED), 'id'))->toBe([$delivered['ledger_correction_id']])
        // The delivery closed the item: nothing is left to decide.
        ->and($this->s['reviews']->find($this->item->id)->status)->toBe('resolved');
})->with(['record', 'release']);

it('closes the item when a stop came between the outcome and the close', function (string $action) {
    fakturoidRefusedAgain($this);
    ($this->free)();
    DB::unprepared("CREATE TRIGGER acc15_stop BEFORE UPDATE ON fakturoid_reviews WHEN NEW.status != 'open' BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    $act = fn () => $action === 'record' ? ($this->record)() : $this->actions->decide($this->item->id, 'no_correction_due', 'manager:7', 'counted by hand');

    expect($act)->toThrow(Exception::class, 'stopped');
    DB::unprepared('DROP TRIGGER acc15_stop');

    expect($act()->isOpen())->toBeFalse()
        ->and(count(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED)))->toBe($action === 'record' ? 1 : 0);
})->with(['record', 'release']);

it('settles one refund sent back by hand once, at the adoption or by its payment', function () {
    fakturoidRefusedAgain($this);
    ($this->free)();
    ($this->record)();
    $id = ($this->issue)($this->ledger)['ledger_correction_id'];
    $first = $this->ledger->settle($id, true, 'fakturoid-adopted-5', 2100, 'CZK', '2026-12-08', 'by hand');

    expect($this->ledger->settle($id, true, 'fakturoid-payment-9', 2100, 'CZK', '2026-12-08', 'its payment'))->toBe($first)
        ->and($this->ledger->due($id))->toBe(441);
});

it('pays the refund back without waiting for the item, and settles the recorded credit note against the refund once', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');
    $uuid = '0192a4f0-2222-7000-8000-000000000001';
    ($this->financeRefund)($uuid, 2100);
    $held = (new CorrectionLedger())->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, 'other', 'CZK', [new CorrectionLine('21', -7901, -1659)], reasonCode: 'refund'));
    $deliver = fn () => ($this->refund)(['amount' => 2100, 'refundId' => $uuid]);
    $waits = $deliver();
    $this->s['reviews']->resolve($this->s['reviews']->open($this->s['connection']->id())[0]->id, 'manager:7', 'total accepted');
    $paid = $deliver();
    $item = $this->s['reviews']->open($this->s['connection']->id())[0];
    LedgerCorrections::make()->abandon($held->id, 'test');
    (new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']))
        ->decideWithInputs($item->id, 'record_external', 'manager:7', 'checked', ['document' => (string) $item->details['correction_id']]);
    $deliver();
    $issued = array_values(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED));

    expect($waits->receipt['refund_payment_id'] ?? null)->toBeNull()
        ->and($paid->receipt)->toHaveKey('refund_payment_id')
        ->and($item->code)->toBe(ReviewRequired::CORRECTION_NOT_RECORDED)
        ->and($issued)->toHaveCount(1)
        ->and(array_map(static fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $issued[0]->settlements))->toBe([['refund', $uuid, 2100]])
        ->and(($this->corrections)()[0]['payments'])->toHaveCount(1)
        ->and($this->s['reviews']->open($this->s['connection']->id()))->toBe([]);
});

it('cannot record a credit note whose next key is taken, and releases every reservation of the refund', function () {
    fakturoidReissueCase($this);
    $ledger = LedgerCorrections::make();
    ($this->reserveAs)(($this->key)() . '/2', -100, -21);
    $this->s['reviews']->resolve(($this->issue)($ledger)['review_id'], 'manager:7', 'total accepted');
    $receipt = ($this->issue)($ledger);
    $actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']);

    expect(fn () => $actions->decideWithInputs($receipt['ledger_review_id'], 'record_external', 'manager:7', 'checked', ['document' => (string) $receipt['correction_id']]))
        ->toThrow(ReviewException::class, LedgerCorrections::TARGET_TAKEN)
        ->and($this->s['reviews']->find($receipt['ledger_review_id'])->isOpen())->toBeTrue()
        ->and(array_column(($this->states)(), 1))->toBe([CorrectionRecord::PENDING, CorrectionRecord::PENDING]);

    $actions->decide($receipt['ledger_review_id'], 'no_correction_due', 'manager:7', 'not counted');

    expect(array_column(($this->states)(), 1))->toBe([CorrectionRecord::ABANDONED, CorrectionRecord::ABANDONED])
        ->and(($this->issue)($ledger))->toHaveKey('ledger_released')
        ->and($this->s['reviews']->open($this->s['connection']->id()))->toBe([]);
});

it('offers the outcomes also for a refund id longer than the operation key takes', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');
    (new CorrectionLedger())->reserve(new Correction(($this->original)(), LedgerCorrections::SOURCE, 'other', 'CZK', [new CorrectionLine('21', -7901, -1659)], reasonCode: 'refund'));
    $deliver = fn () => ($this->refund)(['amount' => 2100, 'factId' => str_repeat('0192a4f0-7c1e-7d3a-9b1e-00000000f001:', 5)]);
    $deliver();
    $this->s['reviews']->resolve($this->s['reviews']->open($this->s['connection']->id())[0]->id, 'manager:7', 'total accepted');
    $deliver();
    [$item] = $this->s['reviews']->open($this->s['connection']->id());
    $actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']);

    expect($item->code)->toBe(ReviewRequired::CORRECTION_NOT_RECORDED)
        ->and($actions->decisions($item))->toBe(['record_external', 'no_correction_due']);
});

it('releases in the console only once the person confirms that the document stays', function () {
    fakturoidRefusedAgain($this);
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), ['--decide' => (string) $this->item->id, '--action' => 'no_correction_due', '--reason' => 'not counted'] + $input,
        $this->s['reviews'], $this->actions);
    [$refused, $out] = $run([]);
    $open = $this->s['reviews']->find($this->item->id)->isOpen();
    [$done] = $run(['--input' => ['document_stays=yes']]);

    expect([$refused, $open, $done])->toBe([1, true, 0])
        ->and($out)->toContain('stays in Fakturoid')->toContain('document_stays=yes')
        ->and($this->s['reviews']->find($this->item->id)->status)->toBe('dismissed');
});

it('counts nothing when a person releases the reservation right after the delivery looked for an outcome', function () {
    fakturoidRefusedAgain($this);
    ($this->free)();
    $key = ($this->key)();
    $document = $this->receipt['document_id'];
    $live = $this->ledger->keyNow(($this->original)(), $key);
    $this->actions->decide($this->item->id, 'no_correction_due', 'manager:7', 'not counted');

    expect(fn () => $this->ledger->record(($this->original)(), $key, 'CZK', ['21' => [-2100, -441]], $document, '2026-12-08', 'refund', live: $live))
        ->toThrow(\Elcreator\aFina\Documents\Corrections\CorrectionException::class)
        ->and(array_filter(($this->ours)(), static fn (CorrectionRecord $r) => $r->status === CorrectionRecord::ISSUED))->toBe([]);
});

it('tells a release that the delivery was first', function () {
    fakturoidRefusedAgain($this);
    $held = $this->ledger->reserved(($this->original)(), ($this->key)())[0];
    ($this->free)();
    ($this->issue)($this->ledger);

    expect(fn () => $this->ledger->release($held->id, CorrectionAdoptions::NOT_DUE))->toThrow(\Elcreator\aFina\Documents\Corrections\CorrectionException::class);
});
