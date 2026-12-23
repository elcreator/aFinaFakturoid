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
use Elcreator\aFinaFakturoid\Refunds\Corrections;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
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
