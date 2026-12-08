<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFinaFakturoid\Advances\CaptureRecorder;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    ProformaTrigger::$supportOverride = null;
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = fakturoidInbound($this->fake, $package + ['invoice' => ['taxable_date' => 'issue_date']]);
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    $this->issue = function (array $o = []): array {
        $receipt = $this->s['proformas']->issue($this->s['connection'], ($this->order)($o), $this->s['client'], ProformaExporter::MANUAL, 'console');
        $this->proformaId = $receipt['proforma_id'];
        $this->symbol = $receipt['variable_symbol'];

        return $receipt;
    };
    // The proforma read afresh, as a webhook or the poller queues it.
    $this->sync = function (): void {
        $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
        fakturoidWork($this->s);
    };
    $this->bank = fn (float $amount, ?string $paidOn = null) => $this->fake->merchant()->bankTransfer($this->symbol, $amount, $paidOn);
    $this->rows = fn () => DB::table('fakturoid_advances')->orderBy('payment_id')->get()->all();
    $this->captures = fn () => DB::table('afina_payments')->where('provider', CaptureRecorder::SOURCE)->get()->all();
    $this->reviews = fn (?string $code = null) => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
        static fn ($r) => $code === null || $r->code === $code));
});

afterEach(function () {
    ProformaTrigger::$supportOverride = null;
});

// ---- Capture of bank payments (spec §12.3) -----------------------------------------------------------------------

it('captures a paired bank transfer into Finance once, with its reference, row and ledger kind, and nothing on a repeat', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    ($this->sync)();
    $captures = ($this->captures)();
    $row = ($this->rows)()[0];
    $reference = $this->s['references']->find(CaptureRecorder::captureQuery($this->s['connection'],
        $this->s['targets']->find($this->s['connection'], $this->proformaId), $paymentId));

    expect($paymentId)->toBeInt()
        ->and($captures)->toHaveCount(1)
        ->and((array) $captures[0])->toMatchArray(['amount_minor' => 12100, 'currency' => 'CZK', 'order_local_id' => '1001'])
        ->and($row)->toMatchArray(['origin' => 'bank', 'payment_id' => $paymentId, 'amount_minor' => 12100, 'capture_status' => 'captured', 'ledger_kind' => 'final',
            'received_on' => '2026-12-07', 'capture_ref' => $captures[0]->uuid])
        ->and($reference?->externalId)->toBe((string) $paymentId)
        ->and($reference?->metadata['finance_payment_id'])->toBe($captures[0]->uuid)
        ->and(($this->reviews)())->toBe([]);
});

it('accumulates partial bank payments exactly: deposit first, final when the total is reached', function () {
    ($this->setUp)();
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    ($this->bank)(100.00);
    ($this->sync)();

    expect(array_map(static fn ($r) => [$r->amount_minor, $r->ledger_kind], ($this->rows)()))->toBe([[2100, 'deposit'], [10000, 'final']])
        ->and(array_sum(array_map(static fn ($c) => $c->amount_minor, ($this->captures)())))->toBe(12100);
});

it('does not capture a payment that may be the package\'s own gateway payment still in flight', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    DB::table('fakturoid_payment_intents')->insert(['connection_id' => $this->s['connection']->id(), 'environment' => 'live', 'document_id' => $this->proformaId,
        'amount_minor' => 12100, 'currency' => 'CZK', 'paid_on' => '2026-12-08', 'fact_ref' => 'fact:x', 'operation_key' => 'k1', 'status' => 'pending',
        'first_sent_at' => '2026-12-08 09:59:30', 'sent_at' => '2026-12-08 09:59:30']);
    ($this->sync)();

    expect(($this->captures)())->toBe([])->and(($this->rows)())->toBe([])->and($paymentId)->toBeInt();
});

it('raises PAYMENT_CHANGED once when a captured payment changes, and PAYMENT_REMOVED once when it is removed, never touching Finance', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00]);
    ($this->sync)();
    ($this->sync)();
    $changed = ($this->reviews)(ReviewRequired::PAYMENT_CHANGED);
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    ($this->sync)();

    expect($changed)->toHaveCount(1)
        ->and($changed[0]->count)->toBe(1)
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1)
        ->and(($this->rows)()[0]->capture_status)->toBe('removed')
        ->and(($this->captures)())->toHaveCount(1)
        ->and(($this->captures)()[0]->amount_minor)->toBe(12100);
});

it('holds a bank payment beyond what the order still lacks as POSSIBLE_DUPLICATE_PAYMENT; resolved it is captured, dismissed never', function (string $close, int $captured) {
    ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de')];
    ($this->bank)(121.00);
    ($this->sync)();
    $held = ($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT);
    $row = ($this->rows)()[0];
    $this->s['reviews']->{$close}($row->hold_review_id, 'admin', 'checked the bank statement');
    ($this->sync)();
    ($this->sync)();

    expect($held)->not->toBe([])
        ->and($row->capture_status)->toBe('held')
        ->and($row->hold_reason)->toBe('duplicate')
        ->and(($this->captures)())->toHaveCount($captured)
        ->and(($this->rows)()[0]->capture_status)->toBe($captured === 1 ? 'captured' : 'not_captured');
})->with([['resolve', 1], ['dismiss', 0]]);

it('holds the capture without Finance as FINANCE_MISSING and captures once Finance is there', function () {
    ($this->issue)();
    $this->s['financeOn']['on'] = false;
    ($this->bank)(121.00);
    ($this->sync)();
    $held = ($this->reviews)(CaptureRecorder::FINANCE_MISSING);
    $this->s['financeOn']['on'] = true;
    ($this->sync)();

    expect($held)->toHaveCount(1)->and(($this->captures)())->toHaveCount(1)->and(($this->rows)()[0]->capture_status)->toBe('captured');
});

it('holds the capture of a cancelled order, and of one whose payments cannot all be read', function (string $case) {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [5]]]);
    ($this->issue)();

    if ($case === 'cancelled') {
        ($this->order)(['status' => 5]);
    } else {
        $this->s['financeHolder']['finance'] = null;
    }

    ($this->bank)(121.00);
    ($this->sync)();

    expect(($this->captures)())->toBe([])
        ->and(($this->rows)()[0]->capture_status)->toBe('held')
        ->and(($this->rows)()[0]->hold_reason)->toBe($case === 'cancelled' ? 'order_refused' : 'payments_unknown');
})->with(['cancelled', 'unreadable']);

it('never lets a captured bank payment be adopted by a gateway capture of the same amount and day: a review instead', function () {
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    $outcome = $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12100]));

    expect($outcome->receipt['review'] ?? null)->toBe(ReviewRequired::ALREADY_PAID)
        ->and($this->s['intents']->boundPayments($this->s['connection']->id(), $this->proformaId))->toBe([(int) ($this->rows)()[0]->payment_id])
        ->and(DB::table('fakturoid_payment_intents')->whereNotNull('payment_id')->count())->toBe(0);
});

it('lets the poller\'s index only queue the fresh read that captures', function () {
    ($this->issue)();
    ($this->bank)(121.00);
    $receipt = $this->s['poller']->run($this->s['connection']);
    $before = ($this->captures)();
    fakturoidWork($this->s);

    expect($before)->toBe([])->and(($this->captures)())->toHaveCount(1)->and($receipt)->toBeArray();
});

// ---- Advances (spec §11.5) --------------------------------------------------------------------------------------

it('keeps a row for the package\'s own gateway payment too, with its Finance payment and the 15-day deadline of a Czech account', function () {
    ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de')];
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12100, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000c0de']));
    ($this->sync)();
    $row = ($this->rows)()[0];

    expect($row)->toMatchArray(['origin' => 'own', 'received_on' => '2026-12-08', 'due_on' => '2026-12-23', 'scenario' => 'tax_document'])
        ->and(($this->captures)())->toBe([]);
});

it('computes the deadline by calendar days, and leaves it unknown outside Czechia unless set', function () {
    $connection = $this->s['connection'];
    $settings = $this->s['settings'];

    expect(Advances::dueOn($connection, $settings, '2026-12-20'))->toBe('2027-01-04')
        ->and(Advances::dueOn($connection, new \Elcreator\aFinaFakturoid\Support\Settings(fakturoidPackage(['advance' => ['document_days' => 10]])), '2026-02-25'))->toBe('2026-03-07')
        ->and(Advances::statusFor(false, 'tax_document', null, false, null))->toBe(Advances::NOT_REQUIRED)
        ->and(Advances::statusFor(true, 'tax_document', 9, false, null))->toBe(Advances::DOCUMENTED)
        ->and(Advances::statusFor(true, 'final_on_payment', null, true, null))->toBe(Advances::DOCUMENTED)
        ->and(Advances::statusFor(true, 'tax_document', null, true, Advances::OVERDUE))->toBe(Advances::OVERDUE);
});

// ---- Tax documents (spec §11.5, A.20) ---------------------------------------------------------------------------

it('issues a tax document for each partial payment, records it in K44 and documents the row', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);
    $row = ($this->rows)()[0];
    $taxDocuments = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'tax_document'));

    expect(count($this->fake->calls('POST', 'accounts/' . FakeFakturoid::ACCOUNT . "/invoices/{$this->proformaId}/payments/{$row->payment_id}/create_tax_document.json")))->toBe(1)
        ->and($taxDocuments)->toHaveCount(1)
        ->and((float) $taxDocuments[0]['total'])->toBe(21.0)
        ->and($row)->toMatchArray(['status' => 'documented', 'tax_document_id' => $taxDocuments[0]['id']])
        ->and($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $taxDocuments[0]['id']))->not->toBeNull();
});

it('takes a tax document Fakturoid issued itself, and sends no create', function () {
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    fakturoidWork($this->s);

    expect(($this->rows)()[0]->status)->toBe('documented')
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json'))->toBe([]);
});

it('finds the tax document of a create whose answer was lost, without a second one', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidTravel($this->fake, 600);
    fakturoidWork($this->s, 10);
    $taxDocuments = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'tax_document'));

    expect($taxDocuments)->toHaveCount(1)->and(($this->rows)()[0]->tax_document_id)->toBe($taxDocuments[0]['id']);
});

it('raises ADVANCE_DOCUMENT_REFUSED when Fakturoid refuses the tax document and none exists', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::refused('document', 'Tax document cannot be created'),
        'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);

    expect(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::REFUSED))->toHaveCount(1)
        ->and(($this->rows)()[0]->status)->toBe('awaiting_document');
});

it('issues no tax document while the proforma is held, nor for a scenario without them', function () {
    ($this->setUp)(['advance' => ['scenario' => 'manual']]);
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);

    expect(($this->rows)()[0])->toMatchArray(['scenario' => 'manual', 'status' => 'awaiting_document', 'capture_status' => 'captured'])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json'))->toBe([]);
});

// ---- Deadlines (spec §11.5) -------------------------------------------------------------------------------------

it('raises ADVANCE_DOCUMENT_DUE and then ADVANCE_DOCUMENT_OVERDUE once each, and marks the row overdue', function () {
    ($this->setUp)(['advance' => ['scenario' => 'manual']]);
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $early = $deadlines->run();
    fakturoidFreeze($this->fake, '2026-12-20T10:00:00Z');
    $due = $deadlines->run();
    $deadlines->run();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $overdue = $deadlines->run();
    $deadlines->run();

    expect($early['due'] + $early['overdue'])->toBe(0)
        ->and($due['due'])->toBe(1)
        ->and($overdue['overdue'])->toBe(1)
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::DUE))->toHaveCount(1)
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toHaveCount(1)
        ->and(($this->rows)()[0])->toMatchArray(['status' => 'overdue', 'alerted' => 'overdue', 'due_on' => '2026-12-23']);
});

it('reads the proforma of a held capture again every hour, so a closed review takes effect', function () {
    ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de')];
    ($this->bank)(121.00);
    ($this->sync)();
    $this->s['reviews']->resolve(($this->rows)()[0]->hold_review_id, 'admin', 'both payments are real; the buyer gets a refund of the card');
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $run = $deadlines->run();
    fakturoidWork($this->s);

    expect($run['reread'])->toBe(1)->and(($this->captures)())->toHaveCount(1);
});
