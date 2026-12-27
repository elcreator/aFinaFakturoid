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

it('captures a held duplicate payment decided as real_payment, and never one decided as duplicate', function (string $action, int $captured) {
    ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de')];
    ($this->bank)(121.00);
    ($this->sync)();
    $row = ($this->rows)()[0];
    $source = new \Elcreator\aFinaFakturoid\Review\FakturoidReviewSource(fn () => $this->s['reviews'],
        fn () => new \Elcreator\aFinaFakturoid\Review\ReviewActions($this->s['reviews'], new \Elcreator\aFinaFakturoid\Refunds\RefundLog()));
    $offered = array_column($source->find((string) $row->hold_review_id)->toArray()['actions'], 'key');
    $source->resolveWith((string) $row->hold_review_id, $action, 'manager:3', 'checked the bank statement');
    ($this->sync)();
    ($this->sync)();

    expect($offered)->toBe(['real_payment', 'duplicate'])
        ->and(($this->captures)())->toHaveCount($captured)
        ->and(($this->rows)()[0]->capture_status)->toBe($captured === 1 ? 'captured' : 'not_captured');
})->with([['real_payment', 1], ['duplicate', 0]]);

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

it('lets the poller\'s index queue a fresh read for a changed or removed payment, without marking the proforma synced', function (string $case, string $code) {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);
    fakturoidTravel($this->fake, 600);
    $case === 'changed'
        ? $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00])
        : $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    $receipt = $this->s['poller']->run($this->s['connection']);
    $before = ($this->reviews)($code);
    fakturoidWork($this->s);

    expect($receipt['queued'])->toContain($this->proformaId)
        ->and($receipt['synced'])->not->toContain($this->proformaId)
        ->and($before)->toBe([])
        ->and(($this->reviews)($code))->toHaveCount(1);
})->with([['changed', ReviewRequired::PAYMENT_CHANGED], ['removed', ReviewRequired::PAYMENT_REMOVED]]);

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
    $overridden = new \Elcreator\aFinaFakturoid\Support\Settings(fakturoidPackage(['advance' => ['document_deadlines' => ['cz' => ['days' => 10]]]]));
    $none = new \Elcreator\aFinaFakturoid\Support\Settings(fakturoidPackage(['advance' => ['document_deadlines' => ['CZ' => null]]]));

    expect(Advances::dueOn($connection, $settings, '2026-12-20'))->toBe('2027-01-04')
        ->and(Advances::dueOn($connection, $overridden, '2026-02-25'))->toBe('2026-03-07')
        ->and(Advances::dueOn($connection, $none, '2026-02-25'))->toBeNull()
        ->and(Advances::dueOn($connection, $settings, '2026-02-30'))->toBeNull()
        ->and(Advances::statusFor(false, 'tax_document', null, false, null))->toBe(Advances::NOT_REQUIRED)
        ->and(Advances::statusFor(true, 'tax_document', 9, false, null))->toBe(Advances::DOCUMENTED)
        ->and(Advances::statusFor(true, 'final_on_payment', null, true, null))->toBe(Advances::DOCUMENTED)
        ->and(Advances::statusFor(true, 'tax_document', null, true, Advances::OVERDUE))->toBe(Advances::OVERDUE);
});

it('applies each country\'s deadline: CZ 15 days, SK 15 days or the month end whichever is later, none elsewhere', function () {
    $due = static fn (string $country, string $paidOn, array $overrides = []) => Advances::deadline(Advances::rule($country, $overrides, $paidOn), $paidOn);

    expect($due('CZ', '2026-03-10'))->toBe('2026-03-25')
        ->and($due('CZ', '2026-03-25'))->toBe('2026-04-09')
        ->and($due('SK', '2026-03-05'))->toBe('2026-03-31')
        ->and($due('SK', '2026-03-25'))->toBe('2026-04-09')
        ->and($due('SK', '2026-02-10'))->toBe('2026-02-28')
        ->and($due('DE', '2026-03-05'))->toBeNull()
        ->and($due('', '2026-03-05'))->toBeNull()
        ->and($due('DE', '2026-03-05', ['DE' => ['days' => 10]]))->toBe('2026-03-15')
        ->and($due('SK', '2026-03-05', ['SK' => ['days' => 15]]))->toBe('2026-03-20')
        ->and($due('SK', '2026-03-05', ['SK' => null]))->toBeNull()
        ->and($due('CZ', '2026-03-05', ['CZ' => ['days' => -1]]))->toBeNull();
});

it('dates the Slovak regimes by the day of receipt: month end until 2026, plain 15 days from 2027, 10 days from 2030-07-01', function () {
    $due = static fn (string $country, string $paidOn, array $overrides = []) => Advances::deadline(Advances::rule($country, $overrides, $paidOn), $paidOn);

    expect($due('SK', '2026-12-05'))->toBe('2026-12-31')
        ->and($due('SK', '2026-12-31'))->toBe('2027-01-15')
        ->and($due('SK', '2027-01-01'))->toBe('2027-01-16')
        ->and($due('SK', '2027-01-05'))->toBe('2027-01-20')
        ->and($due('SK', '2030-06-30'))->toBe('2030-07-15')
        ->and($due('SK', '2030-07-01'))->toBe('2030-07-11')
        ->and($due('CZ', '2030-07-01'))->toBe('2030-07-16')
        // The site's override wins over every regime.
        ->and($due('SK', '2031-01-05', ['SK' => ['days' => 15, 'or_month_end' => true]]))->toBe('2031-01-31');
});

it('accepts only real calendar dates written as Y-m-d', function (mixed $value, bool $valid) {
    expect(\Elcreator\aFinaFakturoid\Support\Dates::valid($value))->toBe($valid)
        ->and(\Elcreator\aFinaFakturoid\Support\Dates::orNull($value))->toBe($valid ? $value : null);
})->with([
    ['2026-02-28', true], ['2024-02-29', true], ['2026-12-31', true],
    ['2026-02-30', false], ['2026-02-29', false], ['2026-13-01', false], ['2026-00-10', false], ['2026-2-3', false],
    ['2026-02-28T10:00:00', false], [' 2026-02-28', false], ['', false], [null, false], [20260228, false],
]);

it('never captures or dates a payment whose paid_on is not a real day: a person reviews it', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-02-30']);
    ($this->sync)();

    expect(($this->captures)())->toBe([])
        ->and(($this->rows)())->toBe([])
        ->and(array_map(static fn ($r) => $r->details['payment_ids'] ?? null, ($this->reviews)('IN_DOUBT_AMBIGUOUS')))->toBe([[$paymentId]]);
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
    ($this->issue)(['customer' => fakturoidCustomer(['companyId' => '12345678'])]);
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

it('raises no deadline alert for a consumer buyer by default, still issuing the tax document; all buyers when set', function (string $alerts, int $raised) {
    ($this->setUp)(['advance' => ['deadline_alerts' => $alerts]]);
    $this->fake->switch('pairing_partial_amounts');
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::refused('document', 'Tax document cannot be created'),
        'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json', 100);
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    fakturoidFreeze($this->fake, '2026-12-20T10:00:00Z');
    $due = $deadlines->run();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $overdue = $deadlines->run();
    $row = ($this->rows)()[0];

    expect($due['due'] + $overdue['overdue'])->toBe($raised)
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toHaveCount(intdiv($raised, 2))
        ->and($row)->toMatchArray(['business_buyer' => 0, 'due_on' => '2026-12-23', 'status' => $raised === 0 ? 'awaiting_document' : 'overdue'])
        ->and(count($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json')))->toBeGreaterThan(0)
        ->and($due['taxdocs'])->toBe(1);
})->with([['business', 0], ['all', 2]]);

it('never issues a tax document after its deadline, even from a job queued in time, until the operator allows it once', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)(['customer' => fakturoidCustomer(['companyId' => '12345678'])]);
    // The job's first attempt is turned away before anything is written, so it is still queued after the deadline.
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::rateLimited(), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    $paymentId = ($this->bank)(21.00, '2026-12-08');
    ($this->sync)();
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $posts = fn () => count($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json'));
    $queued = DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::TYPE)->whereIn('status', ['queued', 'retry'])->count();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $this->fake->clearJournal();
    fakturoidWork($this->s, 10);
    $pass = $deadlines->run();
    fakturoidWork($this->s, 10);
    $late = ['posts' => $posts(), 'row' => ($this->rows)()[0], 'overdue' => ($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE)];
    $command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\AdvancesCommand(), $input, $deadlines, $this->s['refundDeadlines']);
    $refused = $command(['--issue-late' => (string) $paymentId]);
    $allowed = $command(['--issue-late' => (string) $paymentId, '--reason' => 'accountant approved the late document']);
    fakturoidWork($this->s, 10);
    $again = $command(['--issue-late' => (string) $paymentId, '--reason' => 'twice']);
    fakturoidWork($this->s, 10);
    $deadlines->run();
    fakturoidWork($this->s, 10);

    expect($queued)->toBeGreaterThan(0)
        ->and($late['posts'])->toBe(0)
        ->and($pass['taxdocs'])->toBe(0)
        ->and($late['row'])->toMatchArray(['status' => 'overdue', 'alerted' => 'overdue', 'tax_document_id' => null])
        ->and($late['overdue'])->toHaveCount(1)
        ->and($late['overdue'][0]->details['action'])->toContain('--issue-late=' . $paymentId)
        ->and($refused[0])->toBe(1)
        ->and($allowed[0])->toBe(0)
        ->and($again[0])->toBe(1)
        ->and($posts())->toBe(1)
        ->and(($this->rows)()[0]->status)->toBe('documented')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toBe([]);
});

it('sends nothing when the deadline passes between the job\'s start and the POST', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)(['customer' => fakturoidCustomer(['companyId' => '12345678'])]);
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::rateLimited(), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00, '2026-12-08');
    ($this->sync)();
    // The retry starts before the deadline; the read of the proforma right before the POST happens after it.
    fakturoidFreeze($this->fake, '2026-12-23T21:00:00Z');
    $this->fake->route('GET', '/accounts/{slug}/invoices/{id}.json', function (\Elcreator\aFinaFakturoid\Testing\FakeRequest $r) {
        fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, $this->fake->record('invoices', (int) $r->params['id']));
    });
    $this->fake->clearJournal();
    $started = DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::TYPE)->whereIn('status', ['queued', 'retry'])->count();
    fakturoidWork($this->s, 10);

    expect($started)->toBe(1)
        ->and($this->fake->calls('GET', 'accounts/*/invoices/' . $this->proformaId . '.json'))->not->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json'))->toBe([])
        ->and(($this->rows)()[0])->toMatchArray(['status' => 'overdue', 'tax_document_id' => null])
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toHaveCount(1);
});

it('closes the deadline alert of a payment once its tax document is recorded, also one Fakturoid issued itself', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)(['customer' => fakturoidCustomer(['companyId' => '12345678'])]);
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::refused('document', 'Tax document cannot be created'),
        'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    $paymentId = ($this->bank)(21.00, '2026-12-08');
    ($this->sync)();
    fakturoidWork($this->s);
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $deadlines->run();
    $raised = ($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE);
    // Issued in Fakturoid by a person, not by the package.
    $this->s['client']->post("invoices/{$this->proformaId}/payments/{$paymentId}/create_tax_document.json");
    ($this->sync)();

    expect($raised)->toHaveCount(1)
        ->and(($this->rows)()[0]->status)->toBe('documented')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toBe([])
        ->and($this->s['reviews']->find($raised[0]->id)?->status)->toBe('resolved');
});

it('issues a late tax document by itself where no deadline applies: a consumer buyer with alerts for businesses only', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::rateLimited(), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00, '2026-12-08');
    ($this->sync)();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    fakturoidWork($this->s, 10);

    expect(($this->rows)()[0]->status)->toBe('documented')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::OVERDUE))->toBe([]);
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

// ---- Final invoice (spec §11.4, A.36) ---------------------------------------------------------------------------

it('issues the final invoice on supply once every payment has its tax document, and records it as the order\'s invoice', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    ($this->order)(['status' => 4]);
    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));
    $taxDocument = (int) ($this->rows)()[0]->tax_document_id;
    $again = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());

    expect($outcome->kind)->toBe('succeeded')
        ->and($finals)->toHaveCount(1)
        ->and($finals[0])->toMatchArray(['related_id' => $this->proformaId, 'custom_id' => 'evo:default:shop:order:1001:final', 'taxable_fulfillment_due' => '2026-12-09',
            'status' => 'paid'])
        ->and(array_column($finals[0]['paid_advances'], 'id'))->toBe([$taxDocument])
        ->and($outcome->receipt['final'])->toMatchArray(['final_invoice_id' => $finals[0]['id'], 'tax_document_ids' => [$taxDocument]])
        ->and($this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder())?->id)->toBe($finals[0]['id'])
        ->and($again->receipt['final']['skipped'] ?? null)->toBe('invoiced')
        ->and(count($this->fake->calls('POST', 'accounts/*/invoices.json')))->toBe(2);
});

it('queues the email of a final invoice under invoice.email, and none for its tax document', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4], 'email' => true]]);
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    ($this->order)(['status' => 4]);
    $final = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated())->receipt['final']['final_invoice_id'];
    $emails = DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE)->pluck('payload')->all();

    expect($emails)->toHaveCount(1)->and(json_decode($emails[0], true)['invoice_id'])->toBe($final);
});

it('parks the supply on the order, issuing nothing, while a payment has no tax document', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]], 'advance' => ['scenario' => 'tax_document']]);
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::refused('document', 'Tax document cannot be created'), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);
    ($this->order)(['status' => 4]);
    $parked = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());

    expect($parked->code)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_ADVANCE_DOCUMENTS)
        ->and(json_encode($parked->wakeOn))->toContain('1001')
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toBe([]);
});

it('parks the final invoice on a review while a payment differs from what was captured, or is changed or removed', function (string $case) {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    match ($case) {
        'amount' => $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00]),
        'date' => $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-06']),
        'changed_review' => DB::table('fakturoid_advances')->update(['amount_minor' => 12000]),
        'removed_review' => $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PAYMENT_REMOVED, 'fakturoid_payment:' . $paymentId),
    };
    if ($case === 'changed_review') {
        // The recorder's review of a change, open; the row then matches Fakturoid again.
        $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $paymentId);
        DB::table('fakturoid_advances')->update(['amount_minor' => 12100]);
    }
    ($this->order)(['status' => 4]);
    $parked = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $review = ($this->reviews)($case === 'removed_review' ? ReviewRequired::PAYMENT_REMOVED : ReviewRequired::PAYMENT_CHANGED);

    expect($parked->code)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW)
        ->and($review)->toHaveCount(1)
        ->and(json_encode($parked->wakeOn))->toContain('"entityId":"' . $review[0]->id . '"')
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toBe([]);
})->with(['amount', 'date', 'changed_review', 'removed_review']);

it('issues the final invoice by hand only with a date of supply, never dated today', function () {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand(), $input, $this->s['reader'], $this->s['proformas'], $this->s['repo'],
        $this->s['clients'], $this->s['finals'], $this->s['reviews']);

    $refused = $command(['order' => '1001', '--reason' => 'shipped by hand']);
    $issued = $command(['order' => '1001', '--reason' => 'shipped by hand', '--supplied-on' => '2026-12-05']);
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));

    expect($refused[0])->toBe(1)
        ->and($issued[0])->toBe(0)
        ->and($finals)->toHaveCount(1)
        ->and($finals[0]['taxable_fulfillment_due'])->toBe('2026-12-05');
});

it('adopts a final invoice a person already issued for the tax documents, and issues no second one', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    fakturoidWork($this->s);
    $taxDocument = (int) ($this->rows)()[0]->tax_document_id;
    $subject = $this->fake->record('invoices', $this->proformaId)['subject_id'];
    $this->s['client']->post('invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'final_invoice', 'custom_id' => 'by-hand', 'tax_document_ids' => [$taxDocument],
        'related_id' => $this->proformaId]));
    ($this->order)(['status' => 4]);
    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());

    expect($outcome->receipt['final']['adopted'] ?? null)->toBeTrue()
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toHaveCount(1);
});

it('compares paid_advances on the next attempt when the read after recording the final invoice failed', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $failing = new \ArrayObject(['on' => true]);
    $this->fake->route('GET', '/accounts/{slug}/invoices/{id}.json', function (\Elcreator\aFinaFakturoid\Testing\FakeRequest $r) use ($failing) {
        $invoice = $this->fake->record('invoices', (int) $r->params['id']);

        return $failing['on'] && ($invoice['document_type'] ?? null) === 'final_invoice'
            ? \Elcreator\aFinaFakturoid\Testing\FakeResponse::error(503, 'unavailable', 'Try again later.')
            : \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, $invoice);
    });
    ($this->order)(['status' => 4]);
    $first = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $order = fakturoidOrder(['total' => 12100]);
    $recorded = $this->s['orderRefs']->invoice($this->s['connection'], $order);
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));
    $this->fake->merchant()->edit((int) $finals[0]['id'], ['paid_advances' => []]);
    $failing['on'] = false;
    $second = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $third = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());

    expect($recorded?->id)->toBe((int) $finals[0]['id'])
        ->and($first->receipt['final']['review'] ?? null)->toBeNull()
        ->and($second->receipt['final']['rechecked'] ?? null)->toBeTrue()
        ->and($second->receipt['final']['review'] ?? null)->toBe(\Elcreator\aFinaFakturoid\Advances\FinalInvoices::ADVANCES_MISMATCH)
        ->and($third->receipt['final']['skipped'] ?? null)->toBe('invoiced')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\FinalInvoices::ADVANCES_MISMATCH))->toHaveCount(1)
        ->and($finals)->toHaveCount(1);
});

it('restores a removed payment that comes back, closing its removal and letting the final invoice go on; changed values are PAYMENT_CHANGED', function (string $case) {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    ($this->order)(['status' => 4]);
    $parked = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $removed = ($this->reviews)(ReviewRequired::PAYMENT_REMOVED);
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $case === 'same' ? $saved
        : array_map(static fn (array $p) => ['amount' => '120.0'] + $p, $saved)]);
    ($this->sync)();
    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $finals = array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice');

    expect($parked->code)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW)
        ->and($removed)->toHaveCount(1)
        ->and($this->s['reviews']->find($removed[0]->id)?->status)->toBe('resolved')
        ->and(($this->rows)()[0]->capture_status)->toBe('captured')
        ->and(($this->captures)())->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toHaveCount($case === 'same' ? 0 : 1)
        ->and($finals)->toHaveCount($case === 'same' ? 1 : 0)
        ->and($outcome->code)->toBe($case === 'same' ? '' : \Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW);
})->with(['same', 'changed']);

it('closes the removal of a restored payment only after the pass has captured its other payments, so it never wakes before it publishes', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $paymentId = ($this->bank)(21.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    $removed = ($this->reviews)(ReviewRequired::PAYMENT_REMOVED);
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);
    ($this->bank)(100.00, '2026-12-08');
    // The counters a publish (stream) and a non-event wake (wake_signals) lock, in the order the capture pass takes them.
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        $inPass = array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $f) => ($f['class'] ?? null) === CaptureRecorder::class && $f['function'] === 'record') !== [];

        if ($inPass && str_contains($query->sql, 'afina_sequences') && str_starts_with(strtolower(ltrim($query->sql)), 'update')) {
            $locks[] = $query->bindings[count($query->bindings) - 1] ?? null;
        }
    });

    ($this->sync)();

    expect($this->s['reviews']->find($removed[0]->id)?->status)->toBe('resolved')
        ->and(($this->captures)())->toHaveCount(2)
        ->and($locks)->toContain('stream')->toContain('wake_signals')
        ->and(array_search('wake_signals', $locks, true))->toBeGreaterThan(max(array_keys($locks, 'stream', true)));
});

it('closes every review of a pass before its first wake signal, so a concurrent close of one of them cannot deadlock against it', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $first = ($this->bank)(50.00, '2026-12-07');
    $second = ($this->bank)(71.00, '2026-12-08');
    ($this->sync)();
    fakturoidWork($this->s);
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->removePayment($this->proformaId, $first);
    $this->fake->merchant()->removePayment($this->proformaId, $second);
    ($this->sync)();
    $removed = ($this->reviews)(ReviewRequired::PAYMENT_REMOVED);
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);
    // Review row closes and wake-signal counter locks, in the order the capture pass takes them.
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        $sql = strtolower(ltrim($query->sql));

        if (str_starts_with($sql, 'update') && str_contains($sql, 'fakturoid_reviews')) {
            $locks[] = 'review';
        } elseif (str_starts_with($sql, 'update') && str_contains($sql, 'afina_sequences') && in_array('wake_signals', $query->bindings, true)) {
            $locks[] = 'signal';
        }
    });

    ($this->sync)();

    expect($removed)->toHaveCount(2)
        ->and(array_map(fn ($r) => $this->s['reviews']->find($r->id)?->status, $removed))->toBe(['resolved', 'resolved'])
        ->and(array_keys($locks, 'review', true))->toHaveCount(2)
        ->and(max(array_keys($locks, 'review', true)))->toBeLessThan(array_search('signal', $locks, true));
});

it('lists in skipped_closed the reviews the operator closed while the pass waited, and nothing without such a race', function (bool $race) {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $first = ($this->bank)(50.00, '2026-12-07');
    $second = ($this->bank)(71.00, '2026-12-08');
    ($this->sync)();
    fakturoidWork($this->s);
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->removePayment($this->proformaId, $first);
    $this->fake->merchant()->removePayment($this->proformaId, $second);
    ($this->sync)();
    $removed = ($this->reviews)(ReviewRequired::PAYMENT_REMOVED);
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);

    if ($race) {
        // The operator closes one review just before the pass locks them.
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done, $removed) {
            if (!$done && str_contains($sql, 'fakturoid_reviews') && str_starts_with(strtolower(ltrim($sql)), 'select') && str_contains($sql, ' in (')) {
                $done = true;
                DB::table('fakturoid_reviews')->where('id', $removed[1]->id)->update(['status' => 'dismissed']);
            }
        });
    }

    // Job ids are random UUIDs and the frozen clock gives every job the same timestamp: no row order says which is newest.
    $before = DB::table('afina_jobs')->pluck('id')->all();
    ($this->sync)();
    $results = DB::table('afina_jobs')->whereNotIn('id', $before)->pluck('result')->filter()->map(fn ($r) => (string) $r)->all();
    $skipped = array_filter($results, static fn (string $r) => str_contains($r, 'skipped_closed'));
    $statuses = array_map(fn ($r) => $this->s['reviews']->find($r->id)?->status, $removed);

    expect($statuses)->toBe($race ? ['resolved', 'dismissed'] : ['resolved', 'resolved'])
        ->and($skipped)->toHaveCount($race ? 1 : 0)
        ->and($race ? str_contains(reset($skipped), (string) $removed[1]->id) : true)->toBeTrue();
})->with([true, false]);

it('emails the final invoice of a full payment, but not when that payment is more than a week old', function (string $paidOn, int $jobs) {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment'], 'invoice' => ['taxable_date' => 'issue_date', 'email' => true]]);
    ($this->issue)();
    ($this->bank)(121.00, $paidOn);
    ($this->sync)();
    fakturoidWork($this->s, 10);

    expect(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toHaveCount(1)
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE)->count())->toBe($jobs);
})->with([['2026-12-07', 1], ['2026-12-01', 1], ['2026-11-30', 0]]);

it('emails a final invoice without waiting for a payment, but not while its advances are in review', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment'], 'invoice' => ['taxable_date' => 'issue_date', 'email' => true, 'trigger' => 'on_payment']]);
    ($this->issue)(['customer' => fakturoidCustomer(['email' => 'buyer@example.test'])]);
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s, 10);
    $payload = json_decode((string) DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE)->value('payload'), true);
    $id = $payload['invoice_id'];
    $this->fake->merchant()->edit($id, ['status' => 'open']);
    $review = $this->s['reviews']->raise($this->s['connection']->id(), 'live', \Elcreator\aFinaFakturoid\Advances\FinalInvoices::ADVANCES_MISMATCH, 'order:shop:1001', ['final_invoice_id' => $id]);
    $run = fn () => $this->s['emailJob']->execute(new \Elcreator\aFina\Jobs\JobRequest(\Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE, 1, $payload,
        new \Elcreator\aFina\Jobs\ExecutionContext('afinafakturoid', $this->s['connection']->id(), 'live'), '', '', new \Elcreator\aFina\Jobs\RetryPolicy(8, 60, 3600)), fakturoidRuntime(1));
    $held = $run();
    $this->s['reviews']->resolve($review->id, 'admin', 'checked');

    expect($payload['document_type'])->toBe('final_invoice')
        ->and($held->kind)->toBe(\Elcreator\aFina\Jobs\JobOutcome::DEFERRED)
        ->and($run()->result)->toBe(['emailed' => $id]);
});

it('keeps a final invoice parked on an open review for longer than its retries, and issues it once the review is closed', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment']]);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-06');
    $review = $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $paymentId);
    ($this->sync)();
    fakturoidWork($this->s, 10);
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock'], $this->s['issueIntents']);
    $finals = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));
    $requeued = 0;

    for ($hour = 0; $hour < 10; $hour++) {
        fakturoidTravel($this->fake, 3600);
        $requeued += $deadlines->run()['finals'];
        fakturoidWork($this->s, 10);
    }

    $waiting = $finals();
    $this->s['reviews']->resolve($review->id, 'admin', 'checked');
    $pass = $deadlines->run();
    fakturoidWork($this->s, 10);

    expect($waiting)->toBe([])
        ->and($requeued)->toBe(0)
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob::TYPE)->where('status', 'dead')->count())->toBe(0)
        ->and($pass['finals'])->toBe(1)
        ->and($finals())->toHaveCount(1)
        ->and($finals()[0]['taxable_fulfillment_due'])->toBe('2026-12-06');
});

it('keeps a parked final invoice waiting when queueing its retry fails', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment']]);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-06');
    $review = $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $paymentId);
    ($this->sync)();
    fakturoidWork($this->s, 10);
    $failing = new class ($this->s['queue']) implements \Elcreator\aFina\Jobs\TaskQueue {
        public bool $fail = true;

        public function __construct(private \Elcreator\aFina\Jobs\TaskQueue $inner) {}

        public function enqueue(\Elcreator\aFina\Jobs\JobRequest $request): \Elcreator\aFina\Jobs\JobId
        {
            if ($this->fail) {
                throw new \RuntimeException('queue down');
            }

            return $this->inner->enqueue($request);
        }

        public function requestCancel(\Elcreator\aFina\Jobs\JobId $id): void { $this->inner->requestCancel($id); }

        public function status(\Elcreator\aFina\Jobs\JobId $id): \Elcreator\aFina\Jobs\JobStatus { return $this->inner->status($id); }
    };
    $deadlines = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $failing, $this->s['settings'], $this->s['clock'], $this->s['issueIntents']);
    $this->s['reviews']->resolve($review->id, 'admin', 'checked');

    $thrown = null;

    try {
        $deadlines->run();
    } catch (\RuntimeException $e) {
        $thrown = $e->getMessage();
    }

    $failing->fail = false;
    $pass = $deadlines->run();
    fakturoidWork($this->s, 10);
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));

    expect($thrown)->toBe('queue down')
        ->and($pass['finals'])->toBe(1)
        ->and($finals)->toHaveCount(1)
        ->and($finals[0]['taxable_fulfillment_due'])->toBe('2026-12-06');
});

it('issues the final invoice on full payment, dated by the last payment', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment']]);
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-06');
    ($this->sync)();
    fakturoidWork($this->s, 10);
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));

    expect($finals)->toHaveCount(1)->and($finals[0]['taxable_fulfillment_due'])->toBe('2026-12-06');
});

it('lets a capture after the final invoice go to the invoice, never to the settled proforma', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'supply_statuses' => [4]]]);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    fakturoidWork($this->s);
    ($this->order)(['status' => 4]);
    $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrderUpdated());
    $proformaPayments = count($this->fake->record('invoices', $this->proformaId)['payments']);
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12100]));

    expect(count($this->fake->record('invoices', $this->proformaId)['payments']))->toBe($proformaPayments);
});

it('issues the final invoice by hand only for a real date of supply', function () {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand(), $input, $this->s['reader'], $this->s['proformas'], $this->s['repo'],
        $this->s['clients'], $this->s['finals'], $this->s['reviews']);

    $refused = $command(['order' => '1001', '--reason' => 'shipped by hand', '--supplied-on' => '2026-02-30']);

    expect($refused[0])->toBe(1)
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toBe([]);
});

it('compares paid_advances of a final invoice found after a lost answer with what was sent, and reviews a difference', function (string $case) {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $command = fn () => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand(), ['order' => '1001', '--reason' => 'shipped by hand', '--supplied-on' => '2026-12-05'],
        $this->s['reader'], $this->s['proformas'], $this->s['repo'], $this->s['clients'], $this->s['finals'], $this->s['reviews']);
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $lost = $command();
    $finals = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'));

    match ($case) {
        'differing' => $this->fake->merchant()->edit((int) $finals[0]['id'], ['paid_advances' => []]),
        'not_stored' => DB::table('fakturoid_issue_intents')->where('document_type', 'final_invoice')->update(['terms' => '{}']),
        'same' => null,
    };
    fakturoidTravel($this->fake, 600);
    $recovered = $command();
    $mismatch = ($this->reviews)(\Elcreator\aFinaFakturoid\Advances\FinalInvoices::ADVANCES_MISMATCH);

    expect($lost[0])->toBe(1)
        ->and($recovered[0])->toBe(0)
        ->and($finals)->toHaveCount(1)
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toHaveCount(1)
        ->and($mismatch)->toHaveCount($case === 'same' ? 0 : 1);
})->with(['differing', 'not_stored', 'same']);

it('keeps the decision to email a final invoice that was issued but not recorded', function (bool $before, bool $after, int $jobs) {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'email' => $before]]);
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    fakturoidWork($this->s);
    $command = fn () => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand(), ['order' => '1001', '--reason' => 'shipped by hand', '--supplied-on' => '2026-12-05'],
        $this->s['reader'], $this->s['proformas'], $this->s['repo'], $this->s['clients'], $this->s['finals'], $this->s['reviews']);
    $emails = fn () => DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE);
    $first = $command();
    $id = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))[0]['id'];
    // As a crash right after Fakturoid's answer leaves it: no reference, no document, no job.
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', \Elcreator\aFinaFakturoid\Export\OrderReferences::ROLE_INVOICE)->delete();
    DB::table('afina_documents')->where('external_id', (string) $id)->delete();
    $emails()->delete();
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date', 'email' => $after]]);
    ($this->order)();
    $again = $command();

    expect([$first[0], $again[0]])->toBe([0, 0])
        ->and($emails()->count())->toBe($jobs)
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'final_invoice'))->toHaveCount(1);
})->with(['on' => [true, true, 1], 'switched on only later' => [false, true, 0]]);

// ---- Review findings ----------------------------------------------------------------------------------------------

it('captures a held payment with its amount and day as they are now, so neither PAYMENT_CHANGED nor a stale deadline follows', function () {
    ($this->issue)();
    $this->s['financeOn']['on'] = false;
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    $held = ($this->rows)()[0];
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00, 'paid_on' => '2026-12-01']);
    $this->s['financeOn']['on'] = true;
    ($this->sync)();
    ($this->sync)();
    $row = ($this->rows)()[0];

    expect($held)->toMatchArray(['capture_status' => 'held', 'amount_minor' => 12100, 'due_on' => '2026-12-22'])
        ->and($row)->toMatchArray(['capture_status' => 'captured', 'amount_minor' => 12000, 'received_on' => '2026-12-01', 'due_on' => '2026-12-16'])
        ->and(($this->captures)()[0]->amount_minor)->toBe(12000)
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toBe([]);
});

it('never captures a dismissed hold, even when its cause is gone afterwards', function () {
    ($this->issue)();
    $this->s['financeOn']['on'] = false;
    ($this->bank)(121.00);
    ($this->sync)();
    $this->s['reviews']->dismiss(($this->rows)()[0]->hold_review_id, 'admin', 'refunded from the bank');
    $this->s['financeOn']['on'] = true;
    ($this->sync)();

    expect(($this->captures)())->toBe([])->and(($this->rows)()[0]->capture_status)->toBe('not_captured');
});

it('wakes deliveries parked on the order when the package\'s own payment is recorded with its tax document', function () {
    ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de')];
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12100, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000c0de']));
    $id = (string) \Illuminate\Support\Str::uuid();
    DB::table('afina_deliveries')->insert(['id' => $id, 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'consumer_id' => 'fakturoid.orders', 'status' => 'parked',
        'next_at' => '2026-12-09 10:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'updated_at' => '2026-12-08 10:00:00.000']);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => \Elcreator\aFina\Delivery\Subject::of(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1001'])->key(),
        'delivery_id' => $id]);
    ($this->sync)();

    expect(($this->rows)()[0]->status)->toBe('documented')
        ->and(substr((string) DB::table('afina_deliveries')->where('id', $id)->value('next_at'), 0, 16))->toBe('2026-12-08 10:00');
});

it('asks Fakturoid again for a refused tax document on the next pass, instead of replaying the refusal', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::refused('document', 'Tax document cannot be created'), 'POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json');
    ($this->bank)(21.00);
    ($this->sync)();
    fakturoidWork($this->s);
    $refused = ($this->reviews)(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::REFUSED);
    $this->s['reviews']->resolve($refused[0]->id, 'admin', 'Fakturoid fixed');
    (new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']))->run();
    fakturoidWork($this->s, 10);

    expect($refused)->toHaveCount(1)
        ->and(count($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json')))->toBe(2)
        ->and(($this->rows)()[0]->status)->toBe('documented')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::REFUSED))->toBe([]);
});
