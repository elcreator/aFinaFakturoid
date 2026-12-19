<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\PaymentInstallment;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\Money;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Proforma\VariableSymbol;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    ProformaTrigger::$supportOverride = null;
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], string $slug = FakeFakturoid::ACCOUNT): void {
        // Invoices issued by hand here are dated by their issue; another account than the default takes every order.
        $package += ['invoice' => ['taxable_date' => 'issue_date']] + ($slug === FakeFakturoid::ACCOUNT ? [] : ['routing' => ['rules' => [['match' => [], 'connection' => $slug]]]]);
        $this->s = fakturoidExport($this->fake, $package, $slug);
        $this->slug = $slug;
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    $this->issue = fn (array $o = [], string $trigger = ProformaExporter::MANUAL) => $this->s['proformas']->issue($this->s['connection'], ($this->order)($o), $this->s['client'], $trigger, 'console');
    $this->proformas = fn () => array_values(array_filter($this->fake->records('invoices', $this->slug), static fn (array $i) => $i['document_type'] === 'proforma'));
    $this->pay = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured($o));
    $this->posts = fn () => count($this->fake->calls('POST', "accounts/{$this->slug}/invoices.json"));
    $this->reviews = fn (?string $code = null) => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
        static fn ($r) => $code === null || $r->code === $code));
    // What DocumentSync records when Fakturoid reports the document settled.
    $this->settle = function (int $id, string $status): void {
        $target = (new \Elcreator\aFinaFakturoid\Inbound\InboundTargets($this->s['references']))->find($this->s['connection'], $id);
        $this->s['states']->track($target);
        $this->s['states']->save($target, ['status' => $status]);
    };
    $this->orderEvent = fn (string $type = 'OrderCreated', string $id = '1001') => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), $type, 1,
        'shop', 'order', $id, null, '2026-12-08T09:00:00.000Z', '2026-12-08T09:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']);
});

afterEach(function () {
    ProformaTrigger::$supportOverride = null;
});

// ---- Issuing (spec §11.2, §11.7) --------------------------------------------------------------------------------

it('issues one proforma with its payment terms, records it in K44 as an advance invoice, watches it, and sends nothing on a second run', function () {
    $receipt = ($this->issue)();
    $writes = ($this->posts)();
    $again = ($this->issue)();
    $proforma = ($this->proformas)()[0];
    $document = $this->s['queries']->find($receipt['document_id']);
    $reference = $this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder());

    expect(($this->proformas)())->toHaveCount(1)
        ->and($proforma)->toMatchArray([
            'custom_id' => 'evo:default:shop:order:1001:proforma',
            'taxable_fulfillment_due' => null,
            'due' => 7,
            'payment_method' => 'bank',
            'proforma_followup_document' => 'tax_document',
        ])
        ->and($receipt)->toMatchArray(['proforma_id' => $proforma['id'], 'number' => $proforma['number'], 'variable_symbol' => $proforma['variable_symbol'],
            'scenario' => 'tax_document', 'pdf' => 'stored'])
        ->and($again)->toMatchArray(['proforma_id' => $proforma['id'], 'document_id' => $receipt['document_id']])
        ->and($writes)->toBe(1)
        ->and(($this->posts)())->toBe(1)
        ->and([$document->kind, $document->number, $document->series, $document->dates->supply])->toBe([LegalDocument::ADVANCE_INVOICE, $proforma['number'], 'proforma:', null])
        ->and($document->identifiers)->toBe(['payment_reference' => $proforma['variable_symbol']])
        ->and($reference->metadata['proforma'])->toMatchArray(['variable_symbol' => $proforma['variable_symbol'], 'scenario' => 'tax_document',
            'scenario_source' => 'vat_status', 'followup' => 'tax_document', 'variable_symbol_mode' => 'fakturoid'])
        ->and($reference->metadata['proforma'])->not->toHaveKey('requested_variable_symbol')
        // Watched for a payment on every pass, so a crash before the first one loses nothing.
        ->and($this->s['opened']->getArrayCopy())->toBe([[$this->s['connection']->id(), $proforma['id']], [$this->s['connection']->id(), $proforma['id']]])
        ->and(DB::table(IssueIntents::TABLE)->get()->map(fn ($r) => [$r->document_type, $r->status, (int) $r->document_id, $r->trigger, $r->actor])->all())
        ->toBe([['proforma', 'issued', $proforma['id'], 'manual', 'console']]);
});

it('keeps the K44 proforma apart from an invoice of the same number', function () {
    $proforma = ($this->issue)();
    // Another order is invoiced; the K44 legal number of a proforma lives in its own series.
    $invoice = $this->s['exporter']->export($this->s['connection'], ($this->order)(['localId' => '1002']), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());

    expect($this->s['queries']->find($proforma['document_id'])->series)->toBe('proforma:')
        ->and($this->s['queries']->find($invoice['document_id'])->kind)->toBe(LegalDocument::INVOICE);
});

it('reads an issued proforma back by its id when the process stopped before the reference, never sending it again', function () {
    $first = ($this->issue)();
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', OrderReferences::ROLE_PROFORMA)->delete();

    $again = ($this->issue)();

    expect(($this->posts)())->toBe(1)
        ->and($again['proforma_id'])->toBe($first['proforma_id'])
        ->and($again['document_id'])->toBe($first['document_id'])
        ->and($this->s['orderRefs']->issuedProforma($this->s['connection'], fakturoidOrder())?->id)->toBe($first['proforma_id']);
});

it('finds the proforma a lost answer created by custom_id once the send window passed, without a second one', function () {
    $order = ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $lost = fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));
    fakturoidTravel($this->fake, 30);
    $early = fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));
    fakturoidTravel($this->fake, 400);
    $receipt = $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL);

    expect($lost)->toBeInstanceOf(InDoubt::class)
        ->and($early)->toBeInstanceOf(InDoubt::class)
        ->and(($this->posts)())->toBe(1)
        ->and(($this->proformas)())->toHaveCount(1)
        ->and($receipt['proforma_id'])->toBe(($this->proformas)()[0]['id'])
        ->and(($this->reviews)())->toBe([]);
});

it('raises PROFORMA_ORDER_CHANGED and waits when the order changed while a send was in doubt, and keeps the proforma Fakturoid has', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    // The buyer added an item meanwhile.
    fakturoidTravel($this->fake, 30);
    $changed = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];

    $early = fakturoidCatch(fn () => ($this->issue)($changed));
    $review = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0] ?? null;
    fakturoidTravel($this->fake, 400);
    $receipt = ($this->issue)($changed);

    expect($early)->toBeInstanceOf(InDoubt::class)
        ->and($review?->details)->toMatchArray(['fields' => ['total_minor', 'payload']])
        ->and($review?->details)->not->toHaveKey('proforma_id')
        ->and(($this->posts)())->toBe(1)
        ->and(($this->proformas)())->toHaveCount(1)
        ->and($receipt['reviews'])->toBe([ReviewRequired::PROFORMA_ORDER_CHANGED])
        ->and($this->s['queries']->find($receipt['document_id'])->totals->total->amount_minor)->toBe(12100);
});

it('recovers a proforma in doubt with the terms it was sent with, even after the advance scenario changed', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    ($this->setUp)(['advance' => ['scenario' => 'deposit']]);
    fakturoidTravel($this->fake, 400);

    $receipt = ($this->issue)();

    expect($receipt['scenario'])->toBe('tax_document')
        ->and(($this->proformas)())->toHaveCount(1)
        ->and(fakturoidCatch(fn () => ($this->issue)(['localId' => '1002']))->errorCode)->toBe(OrderRefused::ADVANCE_SCENARIO_INVALID);
});

it('reviews an adopted proforma of another total than the order, beyond the rounding tolerance', function () {
    $order = ($this->order)();
    // A proforma with the order's custom_id made outside this package (no intent was ever sent).
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));
    $this->fake->merchant()->edit(($this->proformas)()[0]['id'], ['total' => 150.0]);
    fakturoidTravel($this->fake, 400);

    $receipt = $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL);

    expect($receipt['reviews'])->toBe([ReviewRequired::PROFORMA_ORDER_CHANGED])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details)->toMatchArray(['fields' => ['proforma_total']]);
});

it('gives the claim back when the create is refused, so the next attempt sends the current order', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->inject(Fault::accountBlocked(), 'POST', 'accounts/*/invoices.json');
    $refused = fakturoidCatch(fn () => ($this->issue)());
    $intent = DB::table(IssueIntents::TABLE)->first();

    $receipt = ($this->issue)(['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]]);

    expect($refused)->not->toBeInstanceOf(InDoubt::class)
        ->and([$intent->sent_at, $intent->first_sent_at, $intent->total_minor])->toBe([null, null, null])
        ->and(($this->reviews)())->toBe([])
        ->and($this->s['queries']->find($receipt['document_id'])->totals->total->amount_minor)->toBe(24200);
});

// ---- Variable symbol (spec §11.6) -------------------------------------------------------------------------------

it('takes the variable symbol from the order when asked, digits only and at most 10, else leaves it to Fakturoid', function (array $order, ?string $symbol) {
    expect(VariableSymbol::decide(VariableSymbol::ORDER, fakturoidOrder($order)))->toBe($symbol)
        ->and(VariableSymbol::decide(VariableSymbol::FAKTUROID, fakturoidOrder($order)))->toBeNull();
})->with([
    'digit reference' => [['reference' => '20261234'], '20261234'],
    'leading zeros dropped' => [['reference' => '000123'], '123'],
    'reference with letters, digit id' => [['reference' => 'DEMO-1001', 'localId' => '1001'], '1001'],
    'eleven digits' => [['reference' => '12345678901', 'localId' => 'A-1'], null],
    'no digits anywhere' => [['reference' => 'ABC', 'localId' => 'X-7'], null],
    'only zeros' => [['reference' => '000', 'localId' => 'X-7'], null],
]);

it('refuses an order-mode proforma with VS_CHECK_UNAVAILABLE and sends nothing until the search is verified', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order']]);

    ($this->order)(['reference' => '20261001']);
    $refused = fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'console'));
    $review = ($this->reviews)(ReviewRequired::VS_CHECK_UNAVAILABLE)[0] ?? null;
    $fallback = ($this->issue)(['localId' => 'A-1002', 'reference' => 'DEMO-X']);

    expect($refused)->toBeInstanceOf(ReviewRequired::class)
        ->and($refused->errorCode)->toBe(ReviewRequired::VS_CHECK_UNAVAILABLE)
        ->and($review?->details)->toMatchArray(['variable_symbol' => '20261001'])
        ->and($this->fake->calls('GET', 'accounts/*/invoices/search.json'))->toBe([])
        ->and(DB::table(IssueIntents::TABLE)->where('order_local_id', '1001')->value('sent_at'))->toBeNull()
        // An order without a digit symbol falls back to Fakturoid's, which needs no check.
        ->and($fallback['variable_symbol'])->not->toBeNull()
        ->and(($this->proformas)())->toHaveCount(1);
});

it('misses a symbol used outside the package when the search does not index it, once vs_search_verified is set: a known risk', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->switch('search_omits_variable_symbol');
    // Created by hand in Fakturoid, unpaid, with the symbol the order will ask for.
    $this->s['client']->post('invoices.json', ['variable_symbol' => '777'] + fakturoidInvoiceBody(fakturoidSubject($this->fake)));

    $receipt = ($this->issue)(['reference' => '777']);

    expect($receipt['variable_symbol'])->toBe('777')
        ->and(($this->reviews)(ReviewRequired::VS_COLLISION))->toBe([]);
});

it('sends the order\'s variable symbol and stores it with the order', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->switch('variable_symbol_strict');

    $receipt = ($this->issue)(['reference' => '20261001']);
    $reference = $this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder());

    expect(($this->proformas)()[0]['variable_symbol'])->toBe('20261001')
        ->and($receipt['variable_symbol'])->toBe('20261001')
        ->and($reference->metadata['proforma'])->toMatchArray(['variable_symbol' => '20261001', 'requested_variable_symbol' => '20261001', 'variable_symbol_mode' => 'order'])
        ->and($this->s['queries']->find($receipt['document_id'])->identifiers)->toBe(['payment_reference' => '20261001']);
});

it('raises VS_COLLISION and issues nothing when an unpaid Fakturoid document carries the symbol, and never changes it', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    // Another order's proforma, open in Fakturoid, has the symbol.
    $other = ($this->issue)(['localId' => '2002', 'reference' => '777']);
    $paidOrCancelled = ($this->issue)(['localId' => '2003', 'reference' => '888']);
    $this->fake->merchant()->cancel($paidOrCancelled['proforma_id']);
    ($this->settle)($paidOrCancelled['proforma_id'], 'cancelled');
    $posts = ($this->posts)();

    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'reference' => '777']));
    $collision = fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'console'));
    $review = ($this->reviews)(ReviewRequired::VS_COLLISION)[0] ?? null;
    $this->s['orders']->put(fakturoidOrder(['localId' => '1004', 'total' => 12100, 'reference' => '888']));
    $free = $this->s['proformaActions']->issue('1004', 'Symbol of a cancelled proforma', 'console');

    expect($collision)->toBeInstanceOf(ReviewRequired::class)
        ->and($collision->errorCode)->toBe(ReviewRequired::VS_COLLISION)
        ->and($review?->details)->toMatchArray(['variable_symbol' => '777', 'document_ids' => [$other['proforma_id']]])
        ->and(($this->posts)())->toBe($posts + 1)
        ->and($free['variable_symbol'])->toBe('888')
        ->and(DB::table(IssueIntents::TABLE)->where('order_local_id', '1001')->value('sent_at'))->toBeNull();
});

it('finds a collision among its own proformas still in flight when Fakturoid\'s search does not show the symbol', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->switch('search_omits_variable_symbol');
    // Its symbol comes from the local id, so the search finds it by nothing else either.
    ($this->issue)(['localId' => '777', 'reference' => 'X-ONE']);

    $collision = fakturoidCatch(fn () => ($this->issue)(['localId' => '1001', 'reference' => '777']));

    expect($collision)->toBeInstanceOf(ReviewRequired::class)
        ->and($collision->errorCode)->toBe(ReviewRequired::VS_COLLISION)
        ->and($collision->details)->toMatchArray(['held' => 1, 'document_ids' => []])
        ->and(($this->proformas)())->toHaveCount(1);
});

it('frees the symbol of a proforma the poller saw paid', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->switch('search_omits_variable_symbol');
    $first = ($this->issue)(['localId' => '777', 'reference' => 'X-ONE']);
    $this->fake->merchant()->pay($first['proforma_id']);
    ($this->settle)($first['proforma_id'], 'paid');

    $second = ($this->issue)(['localId' => '1001', 'reference' => '777']);

    expect($second['variable_symbol'])->toBe('777');
});

it('keeps the proforma when Fakturoid answers another symbol than the one sent, and raises VS_MISMATCH', function () {
    ($this->setUp)(['proforma' => ['variable_symbol' => 'order', 'vs_search_verified' => true]]);
    $this->fake->switch('variable_symbol_rewritten');

    $receipt = ($this->issue)(['reference' => '777']);
    $proforma = ($this->proformas)()[0];
    $reference = $this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder());

    expect($receipt['reviews'])->toBe([ReviewRequired::VS_MISMATCH])
        ->and($receipt['variable_symbol'])->toBe($proforma['variable_symbol'])
        ->and($reference->metadata['proforma'])->toMatchArray(['variable_symbol' => $proforma['variable_symbol'], 'requested_variable_symbol' => '777'])
        ->and(($this->reviews)(ReviewRequired::VS_MISMATCH)[0]->details)->toMatchArray(['sent' => '777', 'issued' => $proforma['variable_symbol']]);
});

it('raises DOCUMENT_CHANGED_AFTER_ISSUE when the symbol of an issued proforma is changed in Fakturoid', function () {
    $s = fakturoidInbound($this->fake, [], FakeFakturoid::ACCOUNT);
    $receipt = $s['proformas']->issue($s['connection'], $s['orders']->put(fakturoidOrder(['total' => 12100])), $s['client'], ProformaExporter::MANUAL);
    $this->fake->merchant()->edit($receipt['proforma_id'], ['variable_symbol' => '999']);

    $id = $s['inboundQueue']->enqueue($s['connection'], $receipt['proforma_id']);
    fakturoidWork($s);
    $result = json_decode((string) DB::table('afina_jobs')->where('id', $id->value)->value('result'), true);
    $review = array_values(array_filter($s['reviews']->open($s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE))[0];

    expect($result['reviews'])->toBe([ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE])
        ->and($review->details['fields'])->toBe(['variable_symbol']);
});

// ---- Advance scenario (spec §11.3) ------------------------------------------------------------------------------

it('sends the follow-up document of the advance scenario, from the setting or the VAT status', function (string $slug, array $package, string $scenario, string $followup, string $source) {
    ($this->setUp)($package, $slug);
    $currency = $slug === FakeFakturoid::SK_ACCOUNT ? 'EUR' : 'CZK';

    $receipt = ($this->issue)(['total' => 10000, 'currency' => $currency, 'lines' => [fakturoidLine(['currency' => $currency, 'pricesIncludeTax' => true])]]);

    expect(($this->proformas)()[0]['proforma_followup_document'])->toBe($followup)
        ->and($receipt['scenario'])->toBe($scenario)
        ->and($this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder())->metadata['proforma'])->toMatchArray(['scenario_source' => $source]);
})->with([
    'CZ VAT payer' => [FakeFakturoid::ACCOUNT, [], 'tax_document', 'tax_document', 'vat_status'],
    'not a VAT payer' => [FakeFakturoid::FREE_ACCOUNT, [], 'final_on_payment', 'final_invoice_paid', 'vat_status'],
    'SK identified person' => [FakeFakturoid::SK_ACCOUNT, [], 'final_on_payment', 'final_invoice_paid', 'vat_status'],
    'set by the accountant' => [FakeFakturoid::ACCOUNT, ['advance' => ['scenario' => 'final_on_payment']], 'final_on_payment', 'final_invoice_paid', 'setting'],
    'manual' => [FakeFakturoid::ACCOUNT, ['advance' => ['scenario' => 'manual']], 'manual', 'none', 'setting'],
]);

it('refuses a proforma while no advance scenario applies: a VAT payer outside Czechia, or an unknown value', function (array $package, string $code) {
    $this->fake->updateAccount(FakeFakturoid::SK_ACCOUNT, ['vat_mode' => 'vat_payer']);
    ($this->setUp)($package, FakeFakturoid::SK_ACCOUNT);

    $refused = fakturoidCatch(fn () => ($this->issue)(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])]]));

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe($code)
        ->and($refused->remedy())->not->toBeNull()
        ->and(($this->posts)())->toBe(0)
        ->and(DB::table(IssueIntents::TABLE)->count())->toBe(0);
})->with([
    'SK VAT payer, unset' => [[], OrderRefused::ADVANCE_SCENARIO_UNSET],
    'unknown value' => [['advance' => ['scenario' => 'deposit']], OrderRefused::ADVANCE_SCENARIO_INVALID],
]);

it('stores the scenario with the config revision and a hash of what it depends on, so a later change leaves the proforma as issued', function () {
    $receipt = ($this->issue)();
    $terms = $this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder())->metadata['proforma'];

    expect($terms['config_revision'])->toBe($this->s['connection']->configRevision())
        ->and($terms['settings_hash'])->toStartWith('sha256:')
        ->and(AdvanceScenario::effective($this->s['connection'], 'manual'))->toBe('manual')
        ->and(AdvanceScenario::invalid('deposit'))->toBeTrue()
        ->and(AdvanceScenario::invalid(null))->toBeFalse()
        ->and($receipt['scenario'])->toBe('tax_document');
});

it('refuses a deposit proforma rather than one for the whole amount', function () {
    ($this->setUp)(['proforma' => ['deposit_from_schedule' => true]]);
    $schedule = [new PaymentInstallment('d1', 'deposit', new Money(3000, 'CZK'), '2026-12-10'), new PaymentInstallment('b1', 'balance', new Money(9100, 'CZK'), '2026-12-20')];
    $order = ($this->order)(['paymentSchedule' => $schedule]);

    $refused = fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe(OrderRefused::PROFORMA_DEPOSIT_UNSUPPORTED)
        ->and(($this->posts)())->toBe(0);
});

// ---- Rule 4: a proforma or an invoice, not both ------------------------------------------------------------------

it('issues no proforma next to an invoice, and no invoice next to a proforma that may exist', function () {
    $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());

    $manual = fakturoidCatch(fn () => ($this->issue)());
    $automatic = ($this->issue)([], ProformaExporter::ON_ORDER);

    // A proforma in doubt (sent, answer lost) stops the invoice of order 1002 too.
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)(['localId' => '1002']));
    $invoice = fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], ($this->order)(['localId' => '1002']), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));

    expect($manual)->toBeInstanceOf(OrderRefused::class)
        ->and($manual->errorCode)->toBe(OrderRefused::ORDER_INVOICED)
        ->and($automatic)->toBe(['skipped' => 'invoiced'])
        ->and(($this->proformas)())->toHaveCount(1)
        ->and($invoice)->toBeInstanceOf(ReviewRequired::class)
        ->and($invoice->errorCode)->toBe(ReviewRequired::PROFORMA_OPEN);
});

it('refuses the proforma under the order lock when an invoice was sent between the check and the create', function () {
    $order = ($this->order)();
    // The invoice's intent is claimed by another worker right after this one looked.
    $this->fake->route('GET', '/accounts/{slug}/invoices.json', function ($request) use ($order) {
        static $once = false;

        if (!$once && ($request->query['document_type'] ?? null) === 'proforma') {
            $once = true;
            $intent = $this->s['issueIntents']->open($this->s['connection'], $order, 'invoice', 'other-key', 'evo:default:shop:order:1001');
            DB::table(IssueIntents::TABLE)->where('id', $intent->id)->update(['sent_at' => '2026-12-08 10:00:00']);
        }

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, []);
    });

    $refused = fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe(OrderRefused::ORDER_INVOICED)
        ->and(($this->posts)())->toBe(0);
});

it('refuses the proforma when an invoice created before the intents (FK05) left no intent row, found in Fakturoid, and sends nothing', function () {
    $order = ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));
    // As FK05 left it: the create in doubt, no intent row.
    DB::table(IssueIntents::TABLE)->delete();
    $posts = ($this->posts)();

    $manual = fakturoidCatch(fn () => ($this->issue)());
    $console = fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'console'));

    expect([$manual?->errorCode, $console?->errorCode])->toBe([OrderRefused::ORDER_INVOICED, OrderRefused::ORDER_INVOICED])
        ->and(($this->posts)())->toBe($posts)
        ->and(($this->proformas)())->toBe([])
        ->and(DB::table(IssueIntents::TABLE)->whereNotNull('sent_at')->count())->toBe(0);
});

it('issues the proforma when an invoice create from before the intents never reached Fakturoid, and then refuses that invoice', function () {
    $order = ($this->order)();
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));
    DB::table(IssueIntents::TABLE)->delete();

    $proforma = ($this->issue)();
    fakturoidTravel($this->fake, 400);
    $invoice = fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));

    expect($proforma['proforma_id'])->toBeInt()
        ->and($invoice?->errorCode)->toBe(ReviewRequired::PROFORMA_OPEN)
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))->toBe([]);
});

it('finds the order\'s own proforma among many of other shops, and calls many of other shops ambiguous, never none', function () {
    ($this->issue)(['source' => 'shop-a']);
    $row = (array) DB::table(IssueIntents::TABLE)->first();
    unset($row['id']);
    DB::table(IssueIntents::TABLE)->delete();

    foreach (range(1, 12) as $n) {
        DB::table(IssueIntents::TABLE)->insert(['order_source' => "shop-{$n}", 'operation_key' => "key-{$n}", 'custom_id' => "evo:default:shop-{$n}:order:1001:proforma"] + $row);
    }

    $none = fakturoidCatch(fn () => $this->s['proformas']->findRecoverable('1001', 'shop', $this->s['connection']->id()));
    DB::table(IssueIntents::TABLE)->insert(['order_source' => 'shop', 'operation_key' => 'key-own', 'custom_id' => 'evo:default:shop:order:1001:proforma'] + $row);
    $own = $this->s['proformas']->findRecoverable('1001', 'shop', $this->s['connection']->id());

    expect($none)->toBeInstanceOf(ReviewRequired::class)
        ->and($none->errorCode)->toBe(ReviewRequired::PROFORMA_AMBIGUOUS)
        ->and($own?->orderSource)->toBe('shop')
        ->and($own?->operationKey)->toBe('key-own');
});

// ---- Routing ----------------------------------------------------------------------------------------------------

it('leaves an order pinned to another connection to it, and pins the order before the create', function () {
    $order = ($this->order)();
    $this->s['router']->pin($order, new \Elcreator\aFinaFakturoid\Routing\RouteDecision('0192a4f0-7c1e-7d3a-9b1e-0000000000ee', 'rule'));
    $skipped = $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL);
    DB::table('afina_external_refs')->where('entity_type', 'order_route')->delete();

    ($this->issue)();

    expect($skipped)->toMatchArray(['skipped' => 'other_connection'])
        ->and($this->s['router']->route($order))->toMatchObject(['connectionId' => $this->s['connection']->id(), 'pinned' => true]);
});

it('raises ROUTE_PIN_CONFLICT and issues nothing when another connection takes the pin between routing and issuing', function () {
    $order = ($this->order)();
    $other = '0192a4f0-7c1e-7d3a-9b1e-0000000000ee';
    $taken = false;
    DB::listen(function ($query) use (&$taken, $order, $other) {
        if (!$taken && str_contains($query->sql, 'afina_external_refs') && in_array('order_route', $query->bindings, true)) {
            $taken = true;
            $this->s['router']->pin($order, new \Elcreator\aFinaFakturoid\Routing\RouteDecision($other, 'rule'));
        }
    });

    $conflict = fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));

    expect($conflict)->toBeInstanceOf(ReviewRequired::class)
        ->and($conflict->errorCode)->toBe(ReviewRequired::ROUTE_PIN_CONFLICT)
        ->and(($this->posts)())->toBe(0);
});

// ---- Triggers (spec §11.2) --------------------------------------------------------------------------------------

it('issues a proforma on_order for a bank transfer, from OrderCreated or a later OrderUpdated, and skips other methods', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('card', PaymentMethod::CARD)]);
    $card = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    // The method came with an update of an order made before K45.
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $updated = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $again = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($card->receipt)->toBe(['skipped' => 'payment_method'])
        ->and($updated->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($updated->receipt['proforma_id'])->toBe(($this->proformas)()[0]['id'])
        ->and($again->receipt['proforma_id'])->toBe($updated->receipt['proforma_id'])
        ->and(($this->posts)())->toBe(1)
        ->and(DB::table(IssueIntents::TABLE)->value('trigger'))->toBe('on_order');
});

it('matches proforma.methods as a list of codes or a map of codes to bank_transfer', function (mixed $methods, PaymentMethod $method, bool $qualifies) {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order', 'methods' => $methods]]);

    expect(ProformaTrigger::qualifies($this->s['connection'], $this->s['settings'], fakturoidOrder(['paymentMethod' => $method])))->toBe($qualifies);
})->with([
    'no list, bank transfer' => [[], new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER), true],
    'no list, card' => [[], new PaymentMethod('card', PaymentMethod::CARD), false],
    'listed code' => [['invoice_pay'], new PaymentMethod('invoice_pay', PaymentMethod::OTHER), true],
    'unlisted bank transfer' => [['invoice_pay'], new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER), false],
    'map to bank_transfer' => [['qr' => 'bank_transfer', 'card' => 'card'], new PaymentMethod('qr', PaymentMethod::OTHER), true],
    'map to something else' => [['qr' => 'bank_transfer', 'card' => 'card'], new PaymentMethod('card', PaymentMethod::CARD), false],
]);

it('skips a paid order on_order, and one whose payments cannot all be read', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'pay-1')];
    $paid = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    $this->s['financeHolder']['finance'] = null;
    $unknown = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());

    expect($paid->receipt)->toBe(['skipped' => 'paid'])
        ->and($unknown->receipt)->toBe(['skipped' => 'payments_unknown'])
        ->and(($this->posts)())->toBe(0);
});

it('leaves a paid bank-transfer order to the on_status invoice when both triggers are on', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order'], 'invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'taxable_date' => 'issue_date']]);
    ($this->order)(['status' => 4, 'paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'pay-1')];

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $invoices = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['invoice_id'])->toBe($invoices[0]['id'])
        ->and(($this->proformas)())->toBe([]);
});

it('recovers a lost proforma by the custom_id of its first attempt after the site name changed', function () {
    $order = ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL));
    ($this->setUp)(['site' => 'renamed']);
    fakturoidTravel($this->fake, 400);

    $receipt = $this->s['proformas']->issue($this->s['connection'], $order, $this->s['client'], ProformaExporter::MANUAL);

    expect(($this->proformas)())->toHaveCount(1)
        ->and(($this->proformas)()[0]['custom_id'])->toBe('evo:default:shop:order:1001:proforma')
        ->and($receipt['proforma_id'])->toBe(($this->proformas)()[0]['id'])
        ->and(($this->posts)())->toBe(1);
});

it('records the K44 document on the next pass when the process stopped between the reference and K44', function () {
    $order = ($this->order)();
    $proforma = ($this->issue)();
    // As if the process stopped right after the reference: it names no K44 document yet.
    $metadata = $this->s['orderRefs']->proforma($this->s['connection'], $order)->metadata;
    unset($metadata['document_id']);
    DB::table('afina_external_refs')->where('role', OrderReferences::ROLE_PROFORMA)->update(['metadata' => json_encode($metadata)]);
    $missing = $this->s['orderRefs']->documentId($this->s['connection'], $order, OrderReferences::ROLE_PROFORMA);

    $again = ($this->issue)();

    expect($missing)->toBeNull()
        ->and($again['document_id'])->toBe($proforma['document_id'])
        ->and(($this->posts)())->toBe(1)
        ->and(DB::table('afina_documents')->count())->toBe(1);
});

it('finishes a proforma issued before its reference even after proforma.trigger was turned off', function () {
    $first = ($this->issue)();
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', OrderReferences::ROLE_PROFORMA)->delete();
    ($this->setUp)(['proforma' => ['trigger' => 'off']]);

    $again = ($this->issue)();

    expect($again['proforma_id'])->toBe($first['proforma_id'])
        ->and(($this->posts)())->toBe(1);
});

it('raises no review for an invoice recorded before the variable symbol was kept', function () {
    $s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']], FakeFakturoid::ACCOUNT);
    $order = $s['orders']->put(fakturoidOrder(['total' => 12100]));
    $receipt = $s['exporter']->export($s['connection'], $order, $s['client'], InvoiceExporter::MANUAL, null, $this->fake->now());
    // What 0.1.8 stored: the issued invoice without its variable symbol, and a content hash of the older formula.
    $ref = DB::table('afina_external_refs')->where('role', OrderReferences::ROLE_INVOICE)->where('local_type', 'order')->first();
    $metadata = json_decode((string) $ref->metadata, true);
    unset($metadata['invoice']['variable_symbol']);
    DB::table('afina_external_refs')->where('id', $ref->id)->update(['metadata' => json_encode($metadata)]);
    DB::table('fakturoid_documents')->where('invoice_id', $receipt['invoice_id'])->update(['content_hash' => 'sha256:older-formula']);

    $id = $s['inboundQueue']->enqueue($s['connection'], $receipt['invoice_id']);
    fakturoidWork($s);
    $result = json_decode((string) DB::table('afina_jobs')->where('id', $id->value)->value('result'), true);

    expect($result['reviews'])->toBe([])
        ->and($s['reviews']->open($s['connection']->id()))->toBe([]);
});

it('keeps proformas manual without the payment method on the kernel\'s snapshot', function () {
    ProformaTrigger::$supportOverride = false;
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());

    expect($outcome->receipt)->toBe(['skipped' => 'trigger'])
        ->and(ProformaTrigger::effective('on_order'))->toBe('manual')
        ->and(($this->posts)())->toBe(0);
});

it('refuses even a manual proforma while proforma.trigger is off', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'off']]);

    $refused = fakturoidCatch(fn () => ($this->issue)());

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe(OrderRefused::PROFORMA_DISABLED)
        ->and(($this->posts)())->toBe(0);
});

// ---- By hand: ProformaActions and fakturoid:proforma ------------------------------------------------------------

it('issues by hand with an actor, and records a review before throwing it', function () {
    ($this->order)();

    $noActor = fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', '  '));
    $receipt = $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'manager:7');

    expect($noActor)->toBeInstanceOf(\InvalidArgumentException::class)
        ->and($receipt)->toMatchArray(['proforma_id' => ($this->proformas)()[0]['id'], 'connection_id' => $this->s['connection']->id()])
        ->and(DB::table(IssueIntents::TABLE)->value('actor'))->toBe('manager:7');
});

it('issues a proforma by hand with fakturoid:proforma, and refuses without a reason', function () {
    ($this->order)();
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ProformaCommand(), $input, $this->s['proformaActions']);

    [$refused, $why] = $run(['order' => '1001']);
    [$code, $out] = $run(['order' => '1001', '--reason' => 'Customer asked for a payment request']);
    $proforma = ($this->proformas)()[0];

    expect([$refused, $why])->toBe([1, 'Give the reason the proforma is issued by hand: --reason="…".'])
        ->and($code)->toBe(0)
        ->and($out)->toStartWith("Issued Fakturoid proforma {$proforma['number']} (id {$proforma['id']}), variable symbol {$proforma['variable_symbol']}, advance scenario tax_document, kept in aFina as document ");
});

it('prints the code and remedy of a refusal from fakturoid:proforma', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'off']]);
    ($this->order)();

    [$code, $out] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ProformaCommand(), ['order' => '1001', '--reason' => 'test'], $this->s['proformaActions']);

    expect($code)->toBe(1)
        ->and($out)->toContain('PROFORMA_DISABLED')
        ->and($out)->toContain('Set proforma.trigger to manual or on_order');
});

it('bounds the custom_id of a proforma for a long order id, and keeps it apart from the invoice\'s', function () {
    $long = fakturoidOrder(['localId' => str_repeat('9', 300)]);
    $custom = \Elcreator\aFinaFakturoid\Support\CustomIds::proforma('default', $long);

    expect(strlen($custom))->toBeLessThanOrEqual(\Elcreator\aFinaFakturoid\Support\CustomIds::MAX)
        ->and($custom)->not->toBe(\Elcreator\aFinaFakturoid\Support\CustomIds::order('default', $long))
        ->and(\Elcreator\aFinaFakturoid\Support\CustomIds::proforma('default', fakturoidOrder()))->toBe('evo:default:shop:order:1001:proforma');
});

// ---- A proforma that may exist comes first ----------------------------------------------------------------------

it('adopts, records and watches a proforma in doubt on_order though the order was paid elsewhere meanwhile', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $lost = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'pay-1')];
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $proforma = ($this->proformas)()[0];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['proforma_id' => $proforma['id'], 'reviews' => [ReviewRequired::PROFORMA_ORDER_CHANGED]])
        ->and($this->s['queries']->find($outcome->receipt['document_id'])->kind)->toBe(LegalDocument::ADVANCE_INVOICE)
        ->and($this->s['opened']->getArrayCopy())->toBe([[$this->s['connection']->id(), $proforma['id']]])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details)->toMatchArray(['fields' => ['paid'], 'proforma_id' => $proforma['id']])
        ->and(($this->posts)())->toBe(1);
});

it('adopts and records a proforma in doubt of an order cancelled or deleted meanwhile, by hand and from an order event', function (string $entry, array $now, string $held) {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]], 'proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'console'));
    ($this->order)($now + ['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    fakturoidTravel($this->fake, 400);

    $receipt = $entry === 'manual'
        ? $this->s['proformaActions']->issue('1001', 'Recover the proforma', 'console')
        : $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'))->receipt;

    expect($receipt['proforma_id'])->toBe(($this->proformas)()[0]['id'])
        ->and($receipt['reviews'])->toBe([ReviewRequired::PROFORMA_ORDER_CHANGED])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details['fields'])->toBe([$held])
        ->and($this->s['orderRefs']->issuedProforma($this->s['connection'], fakturoidOrder())?->id)->toBe($receipt['proforma_id'])
        ->and(($this->posts)())->toBe(1);
})->with([
    'cancelled, by hand' => ['manual', ['status' => 9], 'order_cancelled'],
    'cancelled, order event' => ['order event', ['status' => 9], 'order_cancelled'],
    'deleted, by hand' => ['manual', ['deleted' => true], 'order_deleted'],
    'deleted, order event' => ['order event', ['deleted' => true], 'order_deleted'],
]);

it('adopts, records with the stored PDF role and watches a proforma in doubt of an order the shop no longer knows, and holds it', function (string $entry) {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked for a payment request', 'console'));
    unset($this->s['orders']->orders['1001']);
    fakturoidTravel($this->fake, 400);

    $receipt = $entry === 'manual'
        ? $this->s['proformaActions']->issue('1001', 'Recover the proforma', 'console')
        : $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'))->receipt;
    $id = ($this->proformas)()[0]['id'];

    expect($receipt)->toMatchArray(['proforma_id' => $id, 'order_gone' => true, 'reviews' => [ReviewRequired::PROFORMA_ORDER_CHANGED], 'held' => ['order_not_found']])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details)->toMatchArray(['fields' => ['order_not_found'], 'proforma_id' => $id])
        ->and($this->s['orderRefs']->issuedProforma($this->s['connection'], fakturoidOrder())?->id)->toBe($id)
        ->and($this->s['opened']->getArrayCopy())->toBe([[$this->s['connection']->id(), $id]])
        ->and($this->s['queries']->find($receipt['document_id'])?->kind)->toBe(LegalDocument::ADVANCE_INVOICE)
        ->and(($this->posts)())->toBe(1);
})->with(['manual', 'order event']);

it('still refuses an order the shop does not know when no proforma of it may exist', function () {
    $refused = fakturoidCatch(fn () => $this->s['proformaActions']->issue('4040', 'No such order', 'console'));

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe(OrderRefused::ORDER_NOT_FOUND);
});

it('looks a proforma in doubt up on its pinned connection after the routing rules moved the order, and sends nothing on the new one', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    $order = ['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)];
    ($this->order)($order);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $lost = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    $first = $this->s['connection']->id();
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']], 'free-shop');
    ($this->order)($order);
    fakturoidTravel($this->fake, 400);

    $moved = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $pinned = $this->s['delivery']->order($first, ($this->orderEvent)('OrderUpdated'));
    $proforma = $this->fake->records('invoices', FakeFakturoid::ACCOUNT)[0];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($moved->receipt)->toMatchArray(['skipped' => 'other_connection', 'connection_id' => $first])
        ->and($pinned->receipt)->toMatchArray(['proforma_id' => $proforma['id']])
        ->and($this->fake->records('invoices', 'free-shop'))->toBe([])
        ->and(count($this->fake->calls('POST', 'accounts/free-shop/invoices.json')))->toBe(0)
        ->and(count($this->fake->calls('POST', 'accounts/' . FakeFakturoid::ACCOUNT . '/invoices.json')))->toBe(1);
});

it('looks a proforma in doubt up though orders.commerce_source no longer names its shop', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    ($this->setUp)(['orders' => ['commerce_source' => 'other-shop'], 'proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($outcome->receipt)->toMatchArray(['proforma_id' => ($this->proformas)()[0]['id']])
        ->and(($this->posts)())->toBe(1);
});

it('adopts, watches and holds a proforma in doubt when the shop names the order id under another source, and sends nothing', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    ($this->order)(['source' => 'other-shop', 'paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $proforma = ($this->proformas)()[0];

    expect($outcome->receipt)->toMatchArray(['proforma_id' => $proforma['id'], 'held' => ['order_source_changed'], 'reviews' => [ReviewRequired::PROFORMA_ORDER_CHANGED]])
        ->and($this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder())?->externalId)->toBe((string) $proforma['id'])
        ->and($this->s['opened']->getArrayCopy())->toContain([$this->s['connection']->id(), $proforma['id']])
        ->and(($this->posts)())->toBe(1);
});

it('adopts and holds a proforma in doubt issued by hand after the order moved to another source, and sends no second one', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    ($this->order)(['source' => 'other-shop']);
    fakturoidTravel($this->fake, 400);

    $receipt = $this->s['proformaActions']->issue('1001', 'Customer asked again', 'console');
    $proforma = ($this->proformas)()[0];

    expect($receipt)->toMatchArray(['proforma_id' => $proforma['id'], 'held' => ['order_source_changed'], 'connection_id' => $this->s['connection']->id()])
        ->and($this->s['orderRefs']->proforma($this->s['connection'], fakturoidOrder())?->externalId)->toBe((string) $proforma['id'])
        ->and(($this->proformas)())->toHaveCount(1)
        ->and(($this->posts)())->toBe(1);
});

it('holds a referenced proforma when the order moved to another source, from the console, an order event and a capture, and issues nothing more', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    $first = ($this->issue)();
    ($this->order)(['source' => 'other-shop', 'paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $event = new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, 'other-shop', 'order', '1001', null,
        '2026-12-08T09:00:00.000Z', '2026-12-08T09:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']);

    $console = $this->s['proformaActions']->issue('1001', 'Customer asked again', 'console');
    $direct = $this->s['proformas']->issue($this->s['connection'], ($this->order)(['source' => 'other-shop']), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $fromEvent = $this->s['delivery']->order($this->s['connection']->id(), $event);
    $parked = ($this->pay)(['amount' => 12100, 'orderSource' => 'other-shop']);

    expect($console)->toMatchArray(['proforma_id' => $first['proforma_id'], 'held' => ['order_source_changed']])
        ->and($direct)->toMatchArray(['proforma_id' => $first['proforma_id'], 'held' => ['order_source_changed']])
        ->and($fromEvent->receipt)->toMatchArray(['proforma_id' => $first['proforma_id'], 'held' => ['order_source_changed']])
        ->and([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, WaitingFor::AWAITING_REVIEW])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED))->toHaveCount(1)
        ->and(($this->posts)())->toBe(1)
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toBe([])
        ->and(($this->proformas)())->toHaveCount(1);
});

it('refuses with PROFORMA_AMBIGUOUS when proformas of the order id may exist under two other sources, and issues nothing', function () {
    ($this->issue)(['source' => 'shop-a']);
    // A second intent for the same id under another source, as a second shop would have left it.
    $row = (array) DB::table(IssueIntents::TABLE)->first();
    unset($row['id']);
    DB::table(IssueIntents::TABLE)->insert(['order_source' => 'shop-b', 'operation_key' => 'other-key', 'custom_id' => 'evo:default:shop-b:order:1001:proforma'] + $row);
    $posts = ($this->posts)();
    ($this->order)();

    $manual = fakturoidCatch(fn () => $this->s['proformaActions']->issue('1001', 'Customer asked again', 'console'));
    $event = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($manual)->toBeInstanceOf(ReviewRequired::class)
        ->and($manual->errorCode)->toBe(ReviewRequired::PROFORMA_AMBIGUOUS)
        ->and($event->receipt)->toMatchArray(['review' => ReviewRequired::PROFORMA_AMBIGUOUS])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_AMBIGUOUS))->toHaveCount(1)
        ->and(($this->posts)())->toBe($posts)
        ->and(($this->proformas)())->toHaveCount(1);
});

it('adopts and records a proforma in doubt whose order can no longer be built, with the error code only', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);

    // The lines no longer add up to the total: the build refuses (TOTAL_MISMATCH).
    $receipt = ($this->issue)(['total' => 99900]);
    $review = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0];

    expect($receipt['proforma_id'])->toBe(($this->proformas)()[0]['id'])
        ->and($review->details)->toMatchArray(['fields' => ['unbuildable'], 'code' => 'TOTAL_MISMATCH'])
        ->and(($this->reviews)(ReviewRequired::TOTAL_MISMATCH))->toBe([])
        ->and(($this->posts)())->toBe(1);
});

it('raises PROFORMA_ORDER_CHANGED when a line changes in doubt though the total stays the same', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 30);
    $renamed = ['lines' => [fakturoidLine(['name' => 'Water filter, large'])]];

    $early = fakturoidCatch(fn () => ($this->issue)($renamed));
    $review = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0] ?? null;

    expect($early)->toBeInstanceOf(InDoubt::class)
        ->and($review?->details)->toMatchArray(['fields' => ['payload']])
        ->and(($this->posts)())->toBe(1);
});

it('accepts a resolved change and raises a new review for a later, different one', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 30);
    $first = ['lines' => [fakturoidLine(['name' => 'Water filter, large'])]];
    fakturoidCatch(fn () => ($this->issue)($first));
    $review = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0];
    $this->s['reviews']->resolve($review->id, 'manager:7', 'Checked: same goods');

    $accepted = fakturoidCatch(fn () => ($this->issue)($first));
    $openAfterAccepted = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED);
    $second = fakturoidCatch(fn () => ($this->issue)(['lines' => [fakturoidLine(['name' => 'Water filter, small'])]]));
    $open = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED);

    expect([$accepted, $second])->each->toBeInstanceOf(InDoubt::class)
        ->and($openAfterAccepted)->toBe([])
        ->and($open)->toHaveCount(1)
        ->and($open[0]->id)->not->toBe($review->id)
        ->and($open[0]->details['fingerprint'])->not->toBe($review->details['fingerprint']);
});

it('forgets a held intent Fakturoid proves absent, and then treats the order as new', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    // The create never arrives, but its answer is lost: in doubt with nothing in Fakturoid.
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices.json');
    $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'pay-1')];
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($outcome->receipt)->toBe(['skipped' => 'paid'])
        ->and(($this->proformas)())->toBe([])
        ->and(DB::table(IssueIntents::TABLE)->value('sent_at'))->toBeNull()
        ->and(($this->reviews)())->toBe([]);
});

// ---- Payments on a proforma (spec §12.2) -------------------------------------------------------------------------

it('posts a capture as a payment on the order\'s proforma with the scenario\'s follow-up document, and issues no invoice', function () {
    $receipt = ($this->issue)();

    $outcome = ($this->pay)(['amount' => 12100]);
    $post = $this->fake->calls('POST', "accounts/{$this->slug}/invoices/{$receipt['proforma_id']}/payments.json")[0] ?? null;

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['proforma_id' => $receipt['proforma_id'], 'document_id' => $receipt['document_id'], 'order_local_id' => '1001'])
        ->and($outcome->receipt['payment_id'])->toBeInt()
        ->and((float) ($post?->body['amount'] ?? 0))->toBe(121.0)
        ->and($post?->body['proforma_followup_document'] ?? null)->toBe('tax_document')
        ->and($this->fake->record('invoices', $receipt['proforma_id'])['status'])->toBe('paid')
        ->and(($this->posts)())->toBe(1);
});

it('posts partial captures as partial payments on the proforma and never issues an invoice for them', function () {
    $receipt = ($this->issue)();

    $a = ($this->pay)(['amount' => 5000, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1']);
    $b = ($this->pay)(['amount' => 3000, 'factId' => 'fact-b', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c2']);
    $proforma = $this->fake->record('invoices', $receipt['proforma_id']);

    expect([$a->kind, $b->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(array_map(static fn (array $p) => (float) $p['amount'], $proforma['payments']))->toBe([50.0, 30.0])
        ->and($proforma['status'])->toBe('open')
        ->and(($this->posts)())->toBe(1);
});

it('posts a capture refunded in part before it is posted at what is left of it', function () {
    $receipt = ($this->issue)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000c1', refunded: 2100)];

    $outcome = ($this->pay)(['amount' => 12100, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (array $p) => (float) $p['amount'], $this->fake->record('invoices', $receipt['proforma_id'])['payments']))->toBe([100.0])
        ->and(($this->posts)())->toBe(1);
});

it('recovers a proforma in doubt from the capture itself before posting on it, and never sends it again', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);

    $outcome = ($this->pay)(['amount' => 12100]);
    $proforma = ($this->proformas)()[0];

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['proforma_id'])->toBe($proforma['id'])
        ->and($this->fake->record('invoices', $proforma['id'])['payments'])->toHaveCount(1)
        ->and(($this->posts)())->toBe(1);
});

it('leaves the capture to the invoice when the proforma of the order is proven absent', function () {
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);

    $outcome = ($this->pay)(['amount' => 12100]);
    $invoices = array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toHaveKey('invoice_id')
        ->and($invoices)->toHaveCount(1)
        ->and(($this->proformas)())->toBe([]);
});

it('parks the capture of a held proforma on its review and posts it once the review is closed', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);
    $held = ($this->issue)(['lines' => [fakturoidLine(['name' => 'Water filter, large'])]]);
    $review = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0];

    $parked = ($this->pay)(['amount' => 12100]);
    $this->s['reviews']->resolve($review->id, 'manager:7', 'Checked: same goods');
    $posted = ($this->pay)(['amount' => 12100]);

    expect($held['held'])->toBe(['payload'])
        ->and([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, WaitingFor::AWAITING_REVIEW])
        ->and($posted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED))->toBe([]);
});

it('parks the capture and raises LEGAL_DOCUMENT_MISSING when the K44 document of the proforma is gone', function () {
    $receipt = ($this->issue)();
    // The reference names a K44 document that is no longer there.
    $missing = '0192a4f0-7c1e-7d3a-9b1e-0000000000dd';
    $row = DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', OrderReferences::ROLE_PROFORMA)->first();
    DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(['document_id' => $missing] + json_decode($row->metadata, true))]);

    $outcome = ($this->pay)(['amount' => 12100]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, WaitingFor::AWAITING_REVIEW])
        ->and(($this->reviews)(ReviewRequired::LEGAL_DOCUMENT_MISSING)[0]->details)->toMatchArray(['proforma_id' => $receipt['proforma_id'], 'document_id' => $missing])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toBe([]);
});

// ---- The hold gate -------------------------------------------------------------------------------------------------

it('holds a proforma in doubt whose order changed its payment method before the retry, and only looks it up', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    ($this->order)(['paymentMethod' => new PaymentMethod('card', PaymentMethod::CARD)]);
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($outcome->receipt)->toMatchArray(['proforma_id' => ($this->proformas)()[0]['id'], 'held' => ['payment_method'], 'reviews' => [ReviewRequired::PROFORMA_ORDER_CHANGED]])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details['fields'])->toBe(['payment_method'])
        ->and(($this->posts)())->toBe(1);
});

it('applies the checks of a new order once the first attempt is proven absent: no proforma for another payment method', function () {
    ($this->setUp)(['proforma' => ['trigger' => 'on_order']]);
    ($this->order)(['paymentMethod' => new PaymentMethod('bank', PaymentMethod::BANK_TRANSFER)]);
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices.json');
    $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)());
    ($this->order)(['paymentMethod' => new PaymentMethod('card', PaymentMethod::CARD)]);
    fakturoidTravel($this->fake, 400);

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));

    expect($outcome->receipt)->toBe(['skipped' => 'payment_method'])
        ->and(DB::table(IssueIntents::TABLE)->value('sent_at'))->toBeNull()
        ->and(($this->proformas)())->toBe([])
        ->and(($this->posts)())->toBe(1);
});

it('compares the order with what was sent for a proforma issued before its reference, and holds it when it changed', function () {
    $first = ($this->issue)();
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', OrderReferences::ROLE_PROFORMA)->delete();

    $receipt = ($this->issue)(['lines' => [fakturoidLine(['name' => 'Water filter, large'])]]);

    expect($receipt)->toMatchArray(['proforma_id' => $first['proforma_id'], 'document_id' => $first['document_id'], 'held' => ['payload']])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details)->toMatchArray(['fields' => ['payload'], 'proforma_id' => $first['proforma_id']])
        ->and(($this->posts)())->toBe(1);
});

it('keeps a hold whose review is open even when the order goes back to a difference accepted before', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);
    $one = ['lines' => [fakturoidLine(['name' => 'Water filter, large'])]];
    $two = ['lines' => [fakturoidLine(['name' => 'Water filter, small'])]];
    ($this->issue)($one);
    $this->s['reviews']->resolve(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->id, 'manager:7', 'Checked: same goods');

    $accepted = ($this->issue)($one);
    ($this->issue)($two);
    $second = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0];
    $reverted = ($this->issue)($one);
    $parked = ($this->pay)(['amount' => 12100]);

    expect($accepted)->not->toHaveKey('held')
        ->and($reverted['held'])->toBe(['payload'])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->id)->toBe($second->id)
        ->and($parked->code)->toBe(WaitingFor::AWAITING_REVIEW);
});

it('lets the hold of a proforma pass once its change is decided as accept_change', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 400);
    $one = ['lines' => [fakturoidLine(['name' => 'Water filter, large'])]];
    $held = ($this->issue)($one);
    $item = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0];
    $actions = new \Elcreator\aFinaFakturoid\Review\ReviewActions($this->s['reviews'], new \Elcreator\aFinaFakturoid\Refunds\RefundLog());
    $offered = $actions->decisions($item);
    $actions->decide($item->id, 'accept_change', 'manager:7', 'Checked: same goods');

    expect($held['held'])->toBe(['payload'])
        ->and($offered)->toBe(['accept_change'])
        ->and(($this->issue)($one))->not->toHaveKey('held')
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED))->toBe([]);
});

it('records the PDF of a proforma in K44 with the role of the buyer it was issued to, not the buyer the order names later', function () {
    fakturoidBoot();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']], FakeFakturoid::SK_ACCOUNT);
    $company = fakturoidCustomer(['company' => 'Example Trade s.r.o.', 'companyId' => '31415920', 'taxId' => '2022123400', 'vatId' => 'SK2022123400', 'email' => 'buy@example.test']);
    $sk = fn (\Elcreator\aFina\Commerce\OrderCustomer $customer) => ['currency' => 'EUR', 'total' => 10000, 'lines' => [fakturoidLine(['currency' => 'EUR', 'pricesIncludeTax' => true])],
        'customer' => $customer, 'billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Bratislava', 'postcode' => '81101'])];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)($sk($company)));
    fakturoidTravel($this->fake, 400);

    // The buyer is a private person now: the PDF still is what was issued to the company.
    $receipt = ($this->issue)($sk(fakturoidCustomer()));
    $document = $this->s['queries']->find($receipt['document_id']);

    expect($document->filesOf(\Elcreator\aFina\Documents\DocumentFile::VISUAL))->toHaveCount(1)
        ->and($document->original())->toBeNull()
        ->and($receipt['held'])->toContain('buyer');
});

it('holds a referenced proforma of an order cancelled since, from an order event and from the console', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $first = ($this->issue)();
    ($this->order)(['status' => 9]);

    $event = $this->s['delivery']->order($this->s['connection']->id(), ($this->orderEvent)('OrderUpdated'));
    $console = $this->s['proformaActions']->issue('1001', 'Check the proforma', 'console');
    $parked = ($this->pay)(['amount' => 12100]);

    expect($event->receipt)->toMatchArray(['proforma_id' => $first['proforma_id'], 'held' => ['order_cancelled']])
        ->and($console)->toMatchArray(['proforma_id' => $first['proforma_id'], 'held' => ['order_cancelled']])
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED)[0]->details['fields'])->toBe(['order_cancelled'])
        ->and($parked->code)->toBe(WaitingFor::AWAITING_REVIEW)
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toBe([]);
});

it('retries the gate on an error that may pass, and neither holds the proforma nor raises a review for it', function () {
    ($this->setUp)(['items' => ['mode' => 'sku', 'require_inventory' => true]]);
    $connection = $this->s['connection'];
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', $this->slug, $connection->status(),
        ['plan' => \Elcreator\aFinaFakturoid\Account\Plans::NA_MAXIMUM] + $connection->config(), $connection->configRevision()));
    $this->s['connection'] = $this->s['repo']->find('fakturoid', $this->slug, 'live');
    $this->fake->setInventory($this->slug, [['id' => 1, 'sku' => 'FLT-100', 'name' => 'Water filter']]);
    ($this->issue)();
    $this->fake->inject(Fault::rateLimited(120), 'GET', "accounts/{$this->slug}/inventory_items.json", 5);

    $error = fakturoidCatch(fn () => ($this->issue)());
    $intent = DB::table(IssueIntents::TABLE)->first();

    expect($error)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\FakturoidException::class)
        ->and($error->retryable())->toBeTrue()
        ->and(($this->reviews)())->toBe([])
        ->and($intent->held_fingerprint)->toBeNull()
        ->and($intent->hold_review_id)->toBeNull();
});

it('compares a new buyer without looking the contact up or creating it in Fakturoid', function () {
    ($this->issue)();
    $writes = count($this->fake->writes());
    $gets = count($this->fake->calls('GET', "accounts/{$this->slug}/subjects*"));
    $buyer = ['customerId' => '77', 'customer' => fakturoidCustomer(['name' => 'Petr Other', 'email' => 'petr@example.test'])];

    $receipt = ($this->issue)($buyer);
    $parked = ($this->pay)(['amount' => 12100]);

    expect($receipt['held'])->toContain('buyer')
        ->and($parked->code)->toBe(WaitingFor::AWAITING_REVIEW)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(count($this->fake->calls('GET', "accounts/{$this->slug}/subjects*")))->toBe($gets);
});

it('records the K44 document of a referenced proforma from the capture when the process stopped before it, and posts the payment', function () {
    $order = ($this->order)();
    $proforma = ($this->issue)();
    $metadata = $this->s['orderRefs']->proforma($this->s['connection'], $order)->metadata;
    unset($metadata['document_id']);
    DB::table('afina_external_refs')->where('role', OrderReferences::ROLE_PROFORMA)->update(['metadata' => json_encode($metadata)]);

    $outcome = ($this->pay)(['amount' => 12100]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['proforma_id' => $proforma['proforma_id'], 'document_id' => $proforma['document_id']])
        ->and($this->s['orderRefs']->documentId($this->s['connection'], $order, OrderReferences::ROLE_PROFORMA))->toBe($proforma['document_id'])
        ->and(($this->reviews)(ReviewRequired::LEGAL_DOCUMENT_MISSING))->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toHaveCount(1);
});

it('raises one review for a change first seen by a capture, and posts the capture once it is closed', function () {
    ($this->issue)();
    ($this->order)(['lines' => [fakturoidLine(['name' => 'Water filter, large'])]]);

    $parked = ($this->pay)(['amount' => 12100]);
    $open = ($this->reviews)(ReviewRequired::PROFORMA_ORDER_CHANGED);
    $this->s['reviews']->resolve($open[0]->id, 'manager:7', 'Checked: same goods');
    $posted = ($this->pay)(['amount' => 12100]);

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, WaitingFor::AWAITING_REVIEW])
        ->and($open)->toHaveCount(1)
        ->and(DB::table(IssueIntents::TABLE)->value('hold_review_id'))->toBe($open[0]->id)
        ->and($posted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->reviews)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toHaveCount(1);
});

// ---- Follow-up documents (spec §11.3) ------------------------------------------------------------------------------

it('records in K44 the tax document Fakturoid issues for the payment of a tax_document proforma, once the proforma is synced', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $tax = $this->fake->record('invoices', $receipt['proforma_id'])['payments'][0]['tax_document_id'];

    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $document = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $tax);

    expect($tax)->toBeInt()
        ->and($document?->kind)->toBe(LegalDocument::TAX_INVOICE)
        ->and($document->number)->toBe($this->fake->record('invoices', $tax)['number'])
        ->and($document->files)->not->toBe([])
        ->and($this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder()))->toBeNull();
});

it('records a tax document per partial payment when Fakturoid issues them, each once', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->fake->switch('tax_document_on_partial_payment');
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 5000, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1']);
    ($this->pay)(['amount' => 3000, 'factId' => 'fact-b', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c2']);

    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    fakturoidTravel($this->fake, 120);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $taxes = array_column($this->fake->record('invoices', $receipt['proforma_id'])['payments'], 'tax_document_id');

    expect($taxes)->toHaveCount(2)
        ->and(array_map(fn (int $id) => $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $id)?->kind, $taxes))
        ->toBe([LegalDocument::TAX_INVOICE, LegalDocument::TAX_INVOICE])
        ->and(DB::table('afina_documents')->where('kind', LegalDocument::TAX_INVOICE)->count())->toBe(2);
});

it('records the paid final invoice of a final_on_payment proforma as the order\'s invoice, so no second invoice is issued', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'advance' => ['scenario' => 'final_on_payment']]);
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $final = $this->fake->record('invoices', $receipt['proforma_id'])['related_id'];

    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $again = $this->s['exporter']->export($this->s['connection'], ($this->order)(), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());

    expect($final)->toBeInt()
        ->and($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $final)?->kind)->toBe(LegalDocument::INVOICE)
        ->and($this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder())?->id)->toBe($final)
        ->and($again['invoice_id'])->toBe($final)
        ->and(($this->posts)())->toBe(1);
});

it('records the follow-up tax document from Fakturoid\'s webhook for the proforma\'s payment, with no job queued by hand', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->s['webhooks']->install($this->s['connection'], 'https://shop.example/afina/webhooks/' . $this->s['connection']->publicId());
    $receipt = ($this->issue)();
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    ($this->pay)(['amount' => 12100]);
    $tax = $this->fake->record('invoices', $receipt['proforma_id'])['payments'][0]['tax_document_id'];

    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);

    expect($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $tax)?->kind)->toBe(LegalDocument::TAX_INVOICE)
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE)->value('status'))->toBe('succeeded');
});

it('records the paid final invoice from the poller\'s run, with no job queued by hand', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'advance' => ['scenario' => 'final_on_payment']]);
    $receipt = ($this->issue)();
    $this->s['poller']->run($this->s['connection']);
    fakturoidTravel($this->fake, 600);
    ($this->pay)(['amount' => 12100]);
    $final = $this->fake->record('invoices', $receipt['proforma_id'])['related_id'];

    fakturoidTravel($this->fake, 86400);
    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);

    expect($final)->toBeInt()
        ->and($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $final)?->kind)->toBe(LegalDocument::INVOICE)
        ->and($this->s['orderRefs']->invoice($this->s['connection'], fakturoidOrder())?->id)->toBe($final);
});

it('watches the paid final invoice it recorded, so the daily reconcile finds it deleted in Fakturoid without a webhook', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'advance' => ['scenario' => 'final_on_payment']]);
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $final = $this->fake->record('invoices', $receipt['proforma_id'])['related_id'];
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $tracked = $this->s['states']->find($this->s['connection']->id(), $final);
    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);
    $this->fake->merchant()->remove($final);
    fakturoidTravel($this->fake, 86400 + 60);

    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);
    $review = ($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0] ?? null;

    expect($tracked)->toMatchArray(['role' => OrderReferences::ROLE_INVOICE])
        ->and($this->s['states']->find($this->s['connection']->id(), $final)['status'])->toBe('removed')
        ->and($review?->details)->toMatchArray(['invoice_id' => $final, 'removed' => true]);
});

it('watches each tax document it recorded, and finds one deleted in Fakturoid on the daily reconcile', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $tax = $this->fake->record('invoices', $receipt['proforma_id'])['payments'][0]['tax_document_id'];
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);
    $tracked = $this->s['states']->find($this->s['connection']->id(), $tax);
    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);
    $synced = ($this->reviews)();
    $this->fake->merchant()->remove($tax);
    fakturoidTravel($this->fake, 86400 + 60);

    $this->s['poller']->run($this->s['connection']);
    fakturoidWork($this->s);

    expect($tracked)->toMatchArray(['role' => OrderReferences::ROLE_TAX_DOCUMENT])
        ->and($synced)->toBe([])
        ->and($this->s['states']->find($this->s['connection']->id(), $tax)['status'])->toBe('removed')
        ->and(($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0]->details ?? null)->toMatchArray(['invoice_id' => $tax, 'removed' => true]);
});

it('watches a follow-up K44 holds but the poller does not, on the next proforma sync, after its job ran out of retries', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'advance' => ['scenario' => 'final_on_payment']]);
    // The job records K44, then fails before the poller is told.
    $this->s['jobs']->register(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE, new \Elcreator\aFinaFakturoid\Inbound\FollowupJob($this->s['repo'], $this->s['clients'],
        $this->s['targets'], $this->s['orderRefs'], $this->s['recorder'], static fn () => throw new \RuntimeException('The poller is not reachable.')));
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $final = $this->fake->record('invoices', $receipt['proforma_id'])['related_id'];
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s, 1);
    fakturoidWork($this->s, 1);
    $recorded = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $final);
    $unwatched = $this->s['states']->find($this->s['connection']->id(), $final);
    DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE)->update(['status' => 'failed']);
    fakturoidTravel($this->fake, 120);

    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s);

    expect($recorded?->kind)->toBe(LegalDocument::INVOICE)
        ->and($unwatched)->toBeNull()
        ->and($this->s['states']->find($this->s['connection']->id(), $final))->toMatchArray(['role' => OrderReferences::ROLE_INVOICE])
        ->and($this->s['states']->open($this->s['connection']->id(), 50))->toContain($final);
});

it('records no follow-up document while the package is disabled', function () {
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $receipt = ($this->issue)();
    ($this->pay)(['amount' => 12100]);
    $tax = $this->fake->record('invoices', $receipt['proforma_id'])['payments'][0]['tax_document_id'];
    $s = fakturoidInbound($this->fake, ['enabled' => false, 'invoice' => ['taxable_date' => 'issue_date']]);
    $target = $s['targets']->find($s['connection'], $receipt['proforma_id']);
    $calls = count($this->fake->calls());

    $s['queue']->enqueue(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::request($target, $tax));
    fakturoidWork($s);
    $job = DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE)->first();

    expect(json_decode((string) $job->result, true))->toMatchArray(['skipped' => 'disabled'])
        ->and($s['queries']->findByExternal('fakturoid', $s['connection']->id(), 'live', (string) $tax))->toBeNull()
        ->and(count($this->fake->calls()))->toBe($calls);
});

it('issues by hand without a reason and logs it as null with the actor', function () {
    ($this->order)();
    $log = fakturoidLogger();
    $actions = new \Elcreator\aFinaFakturoid\Proforma\ProformaActions($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['proformas'],
        $this->s['reviews'], $this->s['issueIntents'], $log);

    $actions->issue('1001', '  ', 'mcp:5');

    expect($log->records[0]['context'])->toMatchArray(['actor' => 'mcp:5', 'reason' => null])
        ->and(DB::table(IssueIntents::TABLE)->value('actor'))->toBe('mcp:5');
});
