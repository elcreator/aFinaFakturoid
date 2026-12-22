<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], string $slug = FakeFakturoid::ACCOUNT): void {
        $this->s = fakturoidExport($this->fake, $package, $slug);
        $this->slug = $slug;
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured($o));
    $this->invoices = fn () => array_values(array_filter($this->fake->records('invoices', $this->slug), static fn (array $i) => $i['document_type'] === 'invoice'));
    $this->document = fn (string $id) => $this->s['queries']->find($id);
});

// ---- MVP (spec §28.2-1) --------------------------------------------------------------------------------------

it('issues one invoice and posts one payment dated by the capture, and a redelivery sends nothing again', function () {
    ($this->order)();

    $first = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000001', 'capturedAt' => '2026-12-07T23:30:00.000Z']);
    $writes = count($this->fake->calls('POST'));
    $again = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000001', 'capturedAt' => '2026-12-07T23:30:00.000Z']);
    $invoice = ($this->invoices)()[0];

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt)->toMatchArray(['invoice_id' => $invoice['id'], 'number' => $invoice['number'], 'pdf' => 'stored'])
        ->and($first->receipt['payment_id'])->toBe($invoice['payments'][0]['id'])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($invoice['custom_id'])->toBe('evo:default:shop:order:1001')
        ->and($invoice['status'])->toBe('paid')
        // 23:30 UTC on the 7th is the 8th in Prague.
        ->and($invoice['payments'])->toHaveCount(1)
        ->and($invoice['payments'][0])->toMatchArray(['paid_on' => '2026-12-08', 'amount' => 121.0])
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($again->receipt['payment_id'])->toBe($first->receipt['payment_id'])
        ->and(count($this->fake->calls('POST')))->toBe($writes)
        ->and(DB::table(PaymentIntents::TABLE)->get()->map(fn ($r) => [$r->status, (int) $r->payment_id])->all())->toBe([['posted', $invoice['payments'][0]['id']]]);
});

it('records the invoice in K44 from what Fakturoid issued, with its PDF as the original and links to the order and the payment', function () {
    ($this->order)();

    $receipt = ($this->deliver)(['entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa'])->receipt;
    $document = ($this->document)($receipt['document_id']);
    $invoice = ($this->invoices)()[0];
    $original = $document->original();

    expect([$document->provider, $document->kind, $document->externalId, $document->number, $document->format, $document->jurisdiction, $document->issuerId])
        ->toBe(['fakturoid', 'invoice', (string) $invoice['id'], $invoice['number'], 'pdf', 'CZ', 'fakturoid:demo-shop'])
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and($document->dates->toArray())->toMatchArray(['time_zone' => 'Europe/Prague', 'issue' => '2026-12-08', 'supply' => '2026-12-08'])
        ->and([$document->totals->total->amount_minor, $document->totals->taxBase->amount_minor, $document->totals->vat->amount_minor])->toBe([12100, 10000, 2100])
        ->and($document->totals->exchangeRate)->toBeNull()
        ->and($document->recipient)->toBeNull()
        ->and(array_map(fn (DocumentLink $l) => [$l->type, $l->id], $document->links))->toEqualCanonicalizing([['order', '1001'], ['payment', '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa']])
        ->and($original->role)->toBe(DocumentFile::ORIGINAL)
        ->and($original->mime)->toBe('application/pdf')
        ->and($original->sha256)->toBe(hash('sha256', "%PDF-1.4\n% FakeFakturoid invoice {$invoice['number']}\n%%EOF\n"))
        ->and($this->fake->calls('GET', "accounts/demo-shop/invoices/{$invoice['id']}/download.pdf"))->toHaveCount(1);
});

it('keeps the PDF as issued: it is fetched before the payment is posted', function () {
    $this->fake->switch('pdf_marks_paid');
    ($this->order)();

    $receipt = ($this->deliver)()->receipt;
    $invoice = ($this->invoices)()[0];

    expect($invoice['status'])->toBe('paid')
        ->and(($this->document)($receipt['document_id'])->original()->sha256)->toBe(hash('sha256', "%PDF-1.4\n% FakeFakturoid invoice {$invoice['number']}\n%%EOF\n"));
});

it('reports the drift of Fakturoid\'s total from the order total when it rounds VAT per rate summary', function () {
    $this->fake->switch('vat_per_rate_summary');
    // Three lines of 0.07 at 21 %: 0.01 VAT each per line (the shop), 0.04 on the summary (Fakturoid).
    $lines = array_map(fn (int $i) => fakturoidLine(['lineKey' => "l{$i}", 'sku' => "SKU-{$i}", 'unit' => 7]), [1, 2, 3]);
    ($this->order)(['lines' => $lines, 'total' => 24]);

    $outcome = ($this->deliver)(['amount' => 24]);
    $invoice = ($this->invoices)()[0];

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoice['total'])->toBe(0.25)
        ->and($outcome->receipt['drift_minor'])->toBe(1)
        ->and(($this->document)($outcome->receipt['document_id'])->totals->total->amount_minor)->toBe(25);
});

// ---- Adoption and in-doubt creates (spec §18) ------------------------------------------------------------------

it('adopts an invoice that already carries the order\'s custom_id instead of creating another', function () {
    $order = ($this->order)();
    $subject = fakturoidSubject($this->fake);
    $existing = $this->fake->handle('POST', 'https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices.json', fakturoidFakeHeaders($this->fake),
        (string) json_encode(fakturoidInvoiceBody($subject, ['custom_id' => 'evo:default:shop:order:1001'])))->data();

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toMatchArray(['invoice_id' => $existing['id'], 'adopted' => true])
        ->and($outcome->receipt)->not->toHaveKey('drift_minor')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'accounts/demo-shop/invoices.json'))->toHaveCount(1)
        ->and(($this->document)($outcome->receipt['document_id'])->externalId)->toBe((string) $existing['id']);
});

it('creates nothing and raises IN_DOUBT_AMBIGUOUS when two invoices carry the custom_id', function () {
    ($this->order)();
    $subject = fakturoidSubject($this->fake);

    foreach ([1, 2] as $i) {
        $this->fake->handle('POST', 'https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices.json', fakturoidFakeHeaders($this->fake),
            (string) json_encode(fakturoidInvoiceBody($subject, ['custom_id' => 'evo:default:shop:order:1001'])));
    }

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['review'])->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->invoices)())->toHaveCount(2)
        ->and($this->s['reviews']->find($outcome->receipt['review_id'])->details['invoice_ids'])->toHaveCount(2)
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('pins the route before the create call: a lost create leaves the order pinned here', function () {
    $order = ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $lost = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($this->s['router']->route($order))->toMatchObject(['connectionId' => $this->s['connection']->id(), 'pinned' => true]);
});

it('issues nothing when another connection takes the pin between routing and issuing, and raises a review', function () {
    $order = ($this->order)();
    $other = '0192a4f0-7c1e-7d3a-9b1e-0000000000ee';
    $taken = false;
    // Another connection's delivery pins the order right after this one routed it.
    DB::listen(function ($query) use (&$taken, $order, $other) {
        if (!$taken && str_contains($query->sql, 'afina_external_refs') && in_array('order_route', $query->bindings, true)) {
            $taken = true;
            $this->s['router']->pin($order, new \Elcreator\aFinaFakturoid\Routing\RouteDecision($other, 'rule'));
        }
    });

    $outcome = ($this->deliver)();

    expect($outcome->receipt['review'] ?? null)->toBe('ROUTE_PIN_CONFLICT')
        ->and(($this->invoices)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/demo-shop/invoices.json'))->toBe([])
        ->and($this->s['router']->route($order)->connectionId)->toBe($other);
});

it('leaves an order pinned to another connection to that connection, issuing nothing', function () {
    $order = ($this->order)();
    $this->s['router']->pin($order, new \Elcreator\aFinaFakturoid\Routing\RouteDecision('0192a4f0-7c1e-7d3a-9b1e-0000000000ee', 'rule'));

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toMatchArray(['skipped' => 'other_connection'])
        ->and(($this->invoices)())->toBe([]);
});

it('pins the route of an order whose invoice exists but whose pin was never written', function () {
    $order = ($this->order)();
    ($this->deliver)();
    $pin = fn () => DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('entity_type', 'order_route');
    // The process stopped between issue() and pin().
    $pin()->delete();
    $unpinned = $this->s['router']->route($order)->pinned;

    $again = ($this->deliver)();

    expect($unpinned)->toBeFalse()
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->s['router']->route($order))->toMatchObject(['connectionId' => $this->s['connection']->id(), 'pinned' => true])
        ->and($pin()->count())->toBe(1);
});

it('raises a review instead of moving the pin when the order is pinned to another connection than its invoice', function () {
    ($this->order)();
    ($this->deliver)();
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('entity_type', 'order_route')->update(['external_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000ee']);

    $outcome = ($this->deliver)(['factId' => 'fact-again']);

    expect($outcome->receipt['review'] ?? null)->toBe('ROUTE_PIN_CONFLICT')
        ->and(DB::table('afina_external_refs')->where('entity_type', 'order_route')->value('external_id'))->toBe('0192a4f0-7c1e-7d3a-9b1e-0000000000ee');
});

it('finds the invoice a lost answer created by custom_id, without a second invoice', function () {
    ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $lost = ($this->deliver)();
    fakturoidTravel($this->fake, 30);
    $early = ($this->deliver)();
    fakturoidTravel($this->fake, 400);
    $next = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($lost->error)->toStartWith('IN_DOUBT')
        ->and($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($early->receipt)->toBeNull()
        ->and($next->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($next->receipt['invoice_id'])->toBe(($this->invoices)()[0]['id'])
        ->and(($this->invoices)()[0]['payments'])->toHaveCount(1);
});

it('sends nothing again while a create may be in flight, and creates once it is proven absent', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $this->fake->inject(Fault::serverError(500), 'POST', 'accounts/*/invoices.json');

    $failed = fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));
    $early = fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));
    $postsEarly = count($this->fake->calls('POST', 'accounts/demo-shop/invoices.json'));
    fakturoidTravel($this->fake, 30 + 120 + 1);
    $receipt = $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());

    expect($failed)->toBeInstanceOf(InDoubt::class)
        ->and($early)->toBeInstanceOf(InDoubt::class)
        ->and($postsEarly)->toBe(1)
        ->and($this->fake->calls('POST', 'accounts/demo-shop/invoices.json'))->toHaveCount(2)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($receipt['invoice_id'])->toBe(($this->invoices)()[0]['id']);
});

it('hashes an operation key longer than 191 bytes and keeps its readable start', function () {
    $key = InvoiceIssuer::key('afinafakturoid/conn/invoice.create/order-' . str_repeat('x', 300));

    expect(strlen($key))->toBe(191)
        ->and($key)->toStartWith('afinafakturoid/conn/invoice.create/order-xxx')
        ->and($key)->toMatch('~/h-[0-9a-f]{32}$~')
        ->and(InvoiceIssuer::key('afinafakturoid/conn/invoice.create/order-shop-1'))->toBe('afinafakturoid/conn/invoice.create/order-shop-1');
});

it('raises SUBJECT_REFERENCE_STALE when Fakturoid refuses the referenced contact', function () {
    ($this->order)();
    ($this->deliver)(['orderId' => '1001']);
    ($this->order)(['localId' => '1002']);
    $subjectId = ($this->invoices)()[0]['subject_id'];
    unset($this->fake->state()->accounts['demo-shop']['subjects'][(string) $subjectId]);

    $outcome = ($this->deliver)(['orderId' => '1002', 'factId' => 'fact-1002']);

    expect($outcome->receipt['review'] ?? null)->toBe('SUBJECT_REFERENCE_STALE')
        ->and(($this->invoices)())->toHaveCount(1);
});

// ---- Loop rules (spec §4.2) ------------------------------------------------------------------------------------

it('acknowledges its own events and Fakturoid captures without a call to Fakturoid', function () {
    ($this->order)();
    $calls = count($this->fake->calls());

    $own = ($this->deliver)(['source' => 'afinafakturoid']);
    $fakturoid = ($this->deliver)(['provider' => 'fakturoid']);

    expect($own->receipt)->toBe(['skipped' => 'own_event'])
        ->and($fakturoid->receipt)->toBe(['skipped' => 'fakturoid_capture'])
        ->and($this->fake->calls())->toHaveCount($calls)
        ->and(($this->invoices)())->toBe([]);
});

it('issues no invoice for an order with a proforma: the capture goes on the proforma, and parks with LEGAL_DOCUMENT_MISSING when Fakturoid no longer has it', function () {
    $order = ($this->order)();
    $this->s['references']->attach(new \Elcreator\aFina\References\ReferenceBinding($this->s['orderRefs']->query($this->s['connection'], $order, 'proforma'), '9001'));

    $outcome = ($this->deliver)();
    $direct = fakturoidCatch(fn () => $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now()));

    // The reference names no K44 document and Fakturoid knows no proforma 9001.
    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_REVIEW'])
        ->and($this->s['reviews']->open($this->s['connection']->id(), 'LEGAL_DOCUMENT_MISSING'))->toHaveCount(1)
        ->and(DB::table('afina_documents')->count())->toBe(0)
        ->and($direct->errorCode)->toBe('PROFORMA_OPEN')
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toBe([])
        ->and(($this->invoices)())->toBe([]);
});

// ---- Triggers and coverage (spec §10.1, §12.1) -----------------------------------------------------------------

it('parks a deposit until the final payment issues the invoice, then posts both captures', function () {
    ($this->order)();
    $deposit = ($this->deliver)(['ledgerKind' => 'deposit', 'amount' => 2100, 'factId' => 'fact-deposit', 'capturedAt' => '2026-12-05T10:00:00.000Z',
        'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000d1']);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(2100, '0192a4f0-7c1e-7d3a-9b1e-0000000000d1'), fakturoidFinancePayment(10000, '0192a4f0-7c1e-7d3a-9b1e-0000000000f1')];
    $final = ($this->deliver)(['amount' => 10000, 'factId' => 'fact-final', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000f1']);
    $woken = ($this->deliver)(['ledgerKind' => 'deposit', 'amount' => 2100, 'factId' => 'fact-deposit', 'capturedAt' => '2026-12-05T10:00:00.000Z',
        'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000d1']);
    $invoice = ($this->invoices)()[0];

    expect([$deposit->kind, $deposit->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(array_map(fn ($w) => $w->toArray(), $deposit->wakeOn))->toContain(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($final->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($woken->receipt['invoice_id'])->toBe($invoice['id'])
        ->and(array_map(fn ($p) => [$p['paid_on'], $p['amount']], $invoice['payments']))->toBe([['2026-12-08', 100.0], ['2026-12-05', 21.0]])
        ->and($invoice['status'])->toBe('paid')
        ->and($invoice['taxable_fulfillment_due'])->toBe('2026-12-08');
});

it('parks a partial final payment until the captures cover the order', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(5000, '0192a4f0-7c1e-7d3a-9b1e-0000000000a1')];
    $partial = ($this->deliver)(['amount' => 5000, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000a1']);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(5000, '0192a4f0-7c1e-7d3a-9b1e-0000000000a1'), fakturoidFinancePayment(7100, '0192a4f0-7c1e-7d3a-9b1e-0000000000a2')];
    $rest = ($this->deliver)(['amount' => 7100, 'factId' => 'fact-rest', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000a2']);

    expect([$partial->kind, $partial->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($rest->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1);
});

it('without Finance takes no final capture at its word: only its own amount counts', function () {
    ($this->order)();

    $partial = ($this->deliver)(['amount' => 5000, 'factId' => 'fact-part']);
    $full = ($this->deliver)(['amount' => 12100, 'factId' => 'fact-full']);

    expect([$partial->kind, $partial->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($full->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1);
});

it('reviews two invoices with the custom_id after a lost create once the send window has passed', function () {
    ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $lost = ($this->deliver)();
    // Another send landed too: a second invoice carries the custom_id.
    $first = ($this->invoices)()[0];
    $this->fake->state()->accounts[$this->slug]['invoices'][(string) ($first['id'] + 1000)] = ['id' => $first['id'] + 1000] + $first;
    $early = ($this->deliver)();
    fakturoidTravel($this->fake, 400);
    $after = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($after->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->invoices)())->toHaveCount(2);
});

it('parks a payment of several orders on the waiting one while another fails permanently, and issues the waiting one after its wake', function () {
    ($this->order)(['localId' => '1002', 'total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]]);
    $event = ['amount' => 24200, 'factId' => 'fact-two', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000b1',
        'allocations' => [['shop', '1002', 12100], ['shop', '1003', 12100]]];

    $first = ($this->deliver)($event);
    $review = $this->s['reviews']->findOpen($this->s['connection']->id(), 'ORDER_NOT_FOUND', 'order:shop:1003');
    // The rest of order 1002 is paid: Finance now covers it, and the parked event is woken.
    $this->s['financeHolder']['finance'] = [
        fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000b1', orderId: '1002'),
        fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000b2', orderId: '1002'),
    ];
    $woken = ($this->deliver)($event);

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(array_map(fn ($w) => $w->toArray(), $first->wakeOn))->toContain(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1002'])
        ->and($review)->not->toBeNull()
        ->and($woken->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['custom_id'])->toEndWith(':1002')
        ->and(($this->invoices)()[0]['payments'])->toHaveCount(1);
});

it('issues the ready order of a payment of several orders and parks the event on the one that waits', function () {
    ($this->order)(['localId' => '1001']);
    ($this->order)(['localId' => '1002', 'total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]]);
    $event = ['amount' => 24200, 'factId' => 'fact-two', 'allocations' => [['shop', '1002', 12100], ['shop', '1001', 12100]]];

    $first = ($this->deliver)($event);
    $writes = count($this->fake->calls('POST'));
    $again = ($this->deliver)($event);

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(array_map(fn ($w) => $w->toArray(), $first->wakeOn))->toContain(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1002'])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['custom_id'])->toBe('evo:default:shop:order:1001')
        ->and(($this->invoices)()[0]['payments'])->toHaveCount(1)
        ->and($again->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(count($this->fake->calls('POST')))->toBe($writes);
});

it('counts no Fakturoid capture and no other currency towards the order total', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'x1', 'fakturoid'), fakturoidFinancePayment(12100, 'x2', 'card', 'EUR'), fakturoidFinancePayment(100, 'x3')];

    $outcome = ($this->deliver)(['amount' => 100, 'entityId' => 'x3']);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT']);
});

it('posts a capture of a connection with another trigger only once the invoice exists', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    $order = ($this->order)();

    $parked = ($this->deliver)();
    $receipt = $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $posted = ($this->deliver)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($receipt)->not->toHaveKey('payment_id')
        ->and($posted->receipt['invoice_id'])->toBe($receipt['invoice_id'])
        ->and(($this->invoices)()[0]['payments'])->toHaveCount(1);
});

it('issues on a supply status under on_status, and skips other statuses and other triggers', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'taxable_date' => 'trigger_date']]);
    $event = fn (int $status) => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, 'shop', 'order', '1001', null,
        '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'live']);
    $this->s['orders']->put(fakturoidOrder(['status' => 2, 'total' => 12100]));
    $skipped = $this->s['delivery']->order($this->s['connection']->id(), $event(2));
    $this->s['orders']->put(fakturoidOrder(['status' => 4, 'total' => 12100]));
    $issued = $this->s['delivery']->order($this->s['connection']->id(), $event(4));
    $own = $this->s['delivery']->order($this->s['connection']->id(), new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1,
        'afinafakturoid', 'order', '1001', null, '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, []));

    expect($skipped->receipt)->toBe(['skipped' => 'status'])
        ->and($issued->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['taxable_fulfillment_due'])->toBe('2026-12-08')
        ->and($own->receipt)->toBe(['skipped' => 'own_event']);

    ($this->setUp)(['invoice' => ['trigger' => 'on_payment']]);

    expect($this->s['delivery']->order($this->s['connection']->id(), $event(4))->receipt)->toBe(['skipped' => 'trigger']);
});

// ---- Refusals --------------------------------------------------------------------------------------------------

it('refuses deleted, cancelled, missing and other-environment orders permanently, with a remedy', function (array $order, array $package, string $code) {
    ($this->setUp)($package);

    if ($order !== []) {
        $this->s['orders']->put(fakturoidOrder($order + ['total' => 12100]));
    }

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->code)->toBe(strtolower($code))
        ->and($outcome->remedy)->toBe('aFinaFakturoid::global.remedy_' . strtolower($code))
        ->and(($this->invoices)())->toBe([]);
})->with([
    'deleted' => [['deleted' => true], [], 'ORDER_DELETED'],
    'cancelled' => [['status' => 5], ['orders' => ['cancelled_statuses' => ['5']]], 'ORDER_CANCELLED'],
    'missing' => [[], [], 'ORDER_NOT_FOUND'],
    'test order' => [['environment' => 'test'], [], 'ORDER_ENVIRONMENT_MISMATCH'],
]);

it('refuses without an order port, and without the payment fields the allowlist provides', function () {
    $noPort = new \Elcreator\aFinaFakturoid\Orders\OrderReader(static fn () => null, $this->s['settings']);
    $missing = fakturoidCatch(fn () => $noPort->read($this->s['connection'], '1001'));
    $event = fakturoidCaptured();
    $narrow = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, array_diff_key($event->payload, ['provider' => 1]));

    $outcome = $this->s['delivery']->payment($this->s['connection']->id(), $narrow);

    expect($missing->errorCode)->toBe('ORDER_SOURCE_MISSING')
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, 'minimisation_policy_missing']);
});

it('refuses a capture in another currency than the order at once instead of waiting for coverage', function () {
    ($this->order)();

    $outcome = ($this->deliver)(['currency' => 'EUR', 'amount' => 484]);

    expect([$outcome->kind, $outcome->code])->toBe([\Elcreator\aFina\Delivery\DeliveryOutcome::PERMANENT, 'currency_mismatch'])
        ->and(($this->invoices)())->toBe([]);
});

it('refuses a view whose minimisation policy stripped allocations, and acknowledges an explicit empty list', function () {
    ($this->order)();
    $event = fakturoidCaptured();
    $bare = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, array_diff_key($event->payload, ['allocations' => 1]));

    $stripped = $this->s['delivery']->payment($this->s['connection']->id(), $bare);
    $empty = $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['allocations' => []]));

    expect([$stripped->kind, $stripped->code])->toBe([DeliveryOutcome::PERMANENT, 'minimisation_policy_missing'])
        ->and($stripped->error)->toContain('allocations')
        ->and($empty->receipt)->toBe(['skipped' => 'no_order'])
        ->and(($this->invoices)())->toBe([]);
});

it('posts nothing on an existing invoice while the Finance read is incomplete, and parks with the manual way out', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->s['financeHolder']['finance'] = null;

    $outcome = ($this->deliver)(['amount' => 12100]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($outcome->error)->toContain('sum is not known')
        ->and($outcome->error)->toContain('fakturoid:invoice')
        ->and(($this->invoices)()[0]['payments'])->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('parks with a clear reason when the order has more Finance payments than are read', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = null;

    $outcome = ($this->deliver)(['amount' => 12100]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($outcome->error)->toContain('sum is not known')
        ->and(($this->invoices)())->toBe([]);
});

// ---- Refunds before posting ----------------------------------------------------------------------------------

it('posts a parked capture net of its refund, so the payments match what was paid', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $a = ['amount' => 12100, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1'];
    $b = ['amount' => 6050, 'factId' => 'fact-b', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c2'];

    $parked = ($this->deliver)($a);
    $this->s['financeHolder']['finance'] = [
        fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000c1', refunded: 6050),
        fakturoidFinancePayment(6050, '0192a4f0-7c1e-7d3a-9b1e-0000000000c2'),
    ];
    ($this->deliver)($b);
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $postA = ($this->deliver)($a);
    $postB = ($this->deliver)($b);

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and([$postA->kind, $postB->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(array_map(fn ($p) => (string) $p['amount'], ($this->invoices)()[0]['payments']))->toBe(['60.5', '60.5'])
        ->and(DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('amount_minor')->map(fn ($v) => (int) $v)->all())->toBe([6050, 6050]);
});

it('posts nothing for a parked capture refunded in full, and says so in the receipt', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $a = ['amount' => 12100, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1'];

    ($this->deliver)($a);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000c1', refunded: 12100)];
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $outcome = ($this->deliver)($a);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['payment_skipped'] ?? null)->toBe('refunded')
        ->and(($this->invoices)()[0]['payments'])->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('recovers a lost write of a refunded capture by the net amount it sent', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $a = ['amount' => 12100, 'factId' => 'fact-a', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000c1'];
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000c1', refunded: 6050)];
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    $lost = ($this->deliver)($a);
    fakturoidTravel($this->fake, 400);
    $found = ($this->deliver)($a);
    $payments = ($this->invoices)()[0]['payments'];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($payments)->toHaveCount(1)
        ->and((string) $payments[0]['amount'])->toBe('60.5')
        ->and($found->receipt)->toMatchArray(['payment_id' => $payments[0]['id'], 'payment_adopted' => true]);
});

it('shares what is left of one Finance payment between its captures, in the order they are posted', function (int $refunded, array $expected) {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $payment = '0192a4f0-7c1e-7d3a-9b1e-0000000000d1';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $payment, refunded: $refunded)];
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $a = ['amount' => 6050, 'factId' => 'fact-a', 'entityId' => $payment];
    $b = ['amount' => 6050, 'factId' => 'fact-b', 'entityId' => $payment];

    $first = [($this->deliver)($a)->receipt, ($this->deliver)($b)->receipt];
    $writes = count($this->fake->calls('POST'));
    $again = [($this->deliver)($a)->receipt, ($this->deliver)($b)->receipt];

    expect(array_map(fn ($p) => (string) $p['amount'], ($this->invoices)()[0]['payments']))->toBe($expected)
        ->and(array_map(fn ($r) => $r['payment_skipped'] ?? 'posted', $first))->toBe(count($expected) === 2 ? ['posted', 'posted'] : ['posted', 'refunded'])
        ->and(array_map(fn ($r) => $r['payment_skipped'] ?? $r['payment_id'], $again))->toBe(array_map(fn ($r) => $r['payment_skipped'] ?? $r['payment_id'], $first))
        ->and(count($this->fake->calls('POST')))->toBe($writes);
})->with([
    'refund 30.00: 60.50 then 30.50' => [3000, ['60.5', '30.5']],
    'refund 70.00: 51.00 then nothing' => [7000, ['51']],
]);

it('adopts the payment a lost write landed even after the capture was refunded in full', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $payment = '0192a4f0-7c1e-7d3a-9b1e-0000000000d1';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $payment)];
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    $a = ['amount' => 12100, 'factId' => 'fact-a', 'entityId' => $payment];

    ($this->deliver)($a);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $payment, refunded: 12100)];
    fakturoidTravel($this->fake, 400);
    $found = ($this->deliver)($a);
    $payments = ($this->invoices)()[0]['payments'];

    expect($payments)->toHaveCount(1)
        ->and($found->receipt)->toMatchArray(['payment_id' => $payments[0]['id'], 'payment_adopted' => true])
        ->and(DB::table(PaymentIntents::TABLE)->pluck('status')->all())->toBe(['posted']);
});

it('voids the intent of a lost write proven absent once its capture is refunded in full, and never sends it', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $payment = '0192a4f0-7c1e-7d3a-9b1e-0000000000d1';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $payment)];
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    $a = ['amount' => 12100, 'factId' => 'fact-a', 'entityId' => $payment];

    ($this->deliver)($a);
    // The write did not land after all.
    $invoiceId = (string) ($this->invoices)()[0]['id'];
    $this->fake->state()->accounts[$this->slug]['invoices'][$invoiceId]['payments'] = [];
    $writes = count($this->fake->calls('POST'));
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $payment, refunded: 12100)];
    fakturoidTravel($this->fake, 400);
    $voided = ($this->deliver)($a);
    $again = ($this->deliver)($a);

    expect($voided->receipt['payment_skipped'] ?? null)->toBe('refunded')
        ->and($again->receipt['payment_skipped'] ?? null)->toBe('refunded')
        ->and(count($this->fake->calls('POST')))->toBe($writes)
        ->and(($this->invoices)()[0]['payments'])->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->pluck('status')->all())->toBe(['void']);
});

it('counts captures net of refunds: a refunded earlier capture and a small new one do not cover the order', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [
        fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-0000000000a1', refunded: 8100),
        fakturoidFinancePayment(4000, '0192a4f0-7c1e-7d3a-9b1e-0000000000a2'),
    ];

    $outcome = ($this->deliver)(['amount' => 4000, 'factId' => 'fact-small', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000a2']);
    $this->s['financeHolder']['finance'][] = fakturoidFinancePayment(4100, '0192a4f0-7c1e-7d3a-9b1e-0000000000a3');
    $rest = ($this->deliver)(['amount' => 4100, 'factId' => 'fact-rest', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000a3']);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($rest->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1);
});

it('acknowledges allocations of another order source without reading the order', function () {
    ($this->setUp)(['orders' => ['commerce_source' => 'shop']]);
    ($this->order)();

    $outcome = ($this->deliver)(['orderSource' => 'b2b']);

    expect($outcome->receipt)->toBe(['skipped' => 'other_source', 'order_local_id' => '1001'])
        ->and(($this->invoices)())->toBe([]);
});

it('acknowledges an order the router sends to another connection', function () {
    ($this->order)();
    $other = fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT]);
    $this->s['router']->pin(fakturoidOrder(), new \Elcreator\aFinaFakturoid\Routing\RouteDecision($other->id(), 'test'));

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toBe(['skipped' => 'other_connection', 'connection_id' => $other->id()])
        ->and(($this->invoices)())->toBe([]);
});

it('posts one payment per order for a payment of several orders with a fact id of the longest length', function () {
    ($this->order)();
    ($this->order)(['localId' => '1002']);

    $both = ($this->deliver)(['amount' => 24200, 'factId' => str_repeat('f', 191), 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]);

    expect($both->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([1, 1])
        ->and(DB::table(PaymentIntents::TABLE)->distinct()->count('fact_ref'))->toBe(2);
});

it('meets a payment of several orders that 0.1.10 posted under its old ref again instead of posting it twice', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    $orders = [($this->order)(), ($this->order)(['localId' => '1002'])];
    $event = ['amount' => 24200, 'factId' => 'fact-old', 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]];

    foreach ($orders as $order) {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    }
    // What 0.1.10 did: one payment per order keyed `<fact>:<order>`.
    foreach (Capture::fromEvent(fakturoidCaptured($event)) as $i => $capture) {
        $this->s['poster']->post($this->s['connection'], $orders[$i], $this->s['orderRefs']->invoice($this->s['connection'], $orders[$i]), $capture->legacy(), $this->s['client']);
    }
    $writes = count($this->fake->calls('POST'));

    $again = ($this->deliver)($event);

    expect($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(count($this->fake->calls('POST')))->toBe($writes)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([1, 1])
        ->and(DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('fact_ref')->all())->toBe(['fact-old:1001', 'fact-old:1002']);
});

it('tells apart an old ref two sources shared by the invoice, and matches an unshared one on any document as 0.1.10 did', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    // Room for two payments on each invoice.
    $double = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];
    $orders = [($this->order)($double), ($this->order)(['localId' => '1002'] + $double)];

    foreach ($orders as $order) {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    }
    [$a, $b] = array_map(fn ($o) => $this->s['orderRefs']->invoice($this->s['connection'], $o), $orders);
    $post = fn (int $i, Capture $capture, $invoice) => $this->s['poster']->post($this->s['connection'], $orders[$i], $invoice, $capture, $this->s['client']);
    $payments = fn () => array_map(fn ($i) => count($i['payments']), ($this->invoices)());

    // Two sources' orders 1001 in one event: 0.1.10 posted the first under `fact-s:1001`.
    [$shop, $other] = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-s', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['other', '1001', 12100]]]));
    $old = $post(0, $shop->legacy(), $a);
    $second = $post(1, $other, $b);
    $retried = $post(0, $shop, $a);
    $shared = $payments();

    // One order 1001 in the event: its old payment is met even on another document.
    [$only] = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-u', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1003', 12100]]]));
    $first = $post(0, $only->legacy(), $a);
    $elsewhere = $post(1, $only, $b);

    expect($second['payment_id'])->not->toBe($old['payment_id'])
        ->and($retried['payment_id'])->toBe($old['payment_id'])
        ->and($shared)->toBe([1, 1])
        ->and($elsewhere['payment_id'])->toBe($first['payment_id'])
        ->and($payments())->toBe([2, 1]);
});

it('never takes another order\'s new ref for an order\'s old one when a local id holds a colon', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    // Room for two payments on each invoice.
    $double = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];
    $orders = [($this->order)($double), ($this->order)(['localId' => 'shop:1001'] + $double)];

    foreach ($orders as $order) {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    }
    $post = fn (int $i, Capture $capture) => $this->s['poster']->post($this->s['connection'], $orders[$i], $this->s['orderRefs']->invoice($this->s['connection'], $orders[$i]), $capture, $this->s['client']);
    $event = fn (string $fact) => Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', 'shop:1001', 12100]]]));

    // Order 1001's new ref first: order shop:1001 must not take it for its 0.1.10 ref.
    [$a, $b] = $event('fact-c');
    $newFirst = [$post(0, $a), $post(1, $b)];
    // Order shop:1001's 0.1.10 payment first: order 1001's new ref must not take it for its own.
    [$a, $b] = $event('fact-d');
    $oldFirst = [$post(1, $b->legacy()), $post(0, $a)];

    expect($newFirst[1]['payment_id'])->not->toBe($newFirst[0]['payment_id'])
        ->and($oldFirst[1]['payment_id'])->not->toBe($oldFirst[0]['payment_id'])
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([2, 2]);
});

it('never takes a single-order fact whose id looks like a split ref for an order of a split capture, either way', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    // Room for two payments on each invoice.
    $double = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];
    $orders = [($this->order)($double), ($this->order)(['localId' => '1002'] + $double)];

    foreach ($orders as $order) {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    }
    $post = fn (int $i, Capture $capture) => $this->s['poster']->post($this->s['connection'], $orders[$i], $this->s['orderRefs']->invoice($this->s['connection'], $orders[$i]), $capture, $this->s['client']);
    $single = fn (string $fact) => Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'amount' => 12100, 'allocations' => [['shop', '1002', 12100]]]))[0];
    $split = fn (string $fact) => Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1003', 12100]]]))[0];

    // A fact `x/shop/1001` of one order, then fact `x` split over order 1001 and another.
    $singleFirst = [$post(1, $single('x/shop/1001')), $post(0, $split('x'))];
    $splitFirst = [$post(0, $split('y')), $post(1, $single('y/shop/1001'))];

    expect($singleFirst[1]['payment_id'])->not->toBeNull()->not->toBe($singleFirst[0]['payment_id'])
        ->and($splitFirst[1]['payment_id'])->not->toBeNull()->not->toBe($splitFirst[0]['payment_id'])
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([2, 2]);
});

it('never takes a single-order fact `<fact>:<order>` for the 0.1.10 payment of an order of split fact `<fact>`', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    // Room for two payments on each invoice.
    $double = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];
    $orders = [($this->order)($double), ($this->order)(['localId' => '1002'] + $double)];

    foreach ($orders as $order) {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    }
    $post = fn (int $i, Capture $capture) => $this->s['poster']->post($this->s['connection'], $orders[$i], $this->s['orderRefs']->invoice($this->s['connection'], $orders[$i]), $capture, $this->s['client']);
    $single = fn (string $fact) => Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'amount' => 12100, 'allocations' => [['shop', '1002', 12100]]]))[0];
    $split = Capture::fromEvent(fakturoidCaptured(['factId' => 'y', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1003', 12100]]]))[0];

    // Split `y` posted under its new ref, then a fact `y:1001` of order 1002: a retry of the split meets its own payment.
    $first = $post(0, $split);
    $other = $post(1, $single('y:1001'));
    $retried = $post(0, $split);

    // A fact `x:1001` of order 1002 first: split `x` neither takes its payment as paid nor posts beside it.
    $post(1, $single('x:1001'));
    $writes = count($this->fake->calls('POST'));
    $refused = null;

    try {
        $post(0, Capture::fromEvent(fakturoidCaptured(['factId' => 'x', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1003', 12100]]]))[0]);
    } catch (ReviewRequired $e) {
        $refused = $e->errorCode;
    }

    expect($retried['payment_id'])->toBe($first['payment_id'])->not->toBe($other['payment_id'])
        ->and($refused)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and(count($this->fake->calls('POST')))->toBe($writes)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([1, 2]);
});

// Two orders with room for two payments each, invoiced by hand; posting goes straight to the poster.
function fakturoidTwoInvoices(object $t): \Closure
{
    ($t->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'trigger_date']]);
    $double = ['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]];
    $orders = [($t->order)($double), ($t->order)(['localId' => '1002'] + $double)];

    foreach ($orders as $order) {
        $t->s['exporter']->export($t->s['connection'], $order, $t->s['client'], InvoiceExporter::MANUAL, null, $t->s['clock']->now());
    }

    return fn (int $i, Capture $capture) => $t->s['poster']->post($t->s['connection'], $orders[$i], $t->s['orderRefs']->invoice($t->s['connection'], $orders[$i]), $capture, $t->s['client']);
}

/** Order 1001's capture of a payment of orders 1001 and 1003 (`$source` afina: a Finance payment). */
function fakturoidSplitCapture(string $fact, ?string $event = null, string $source = 'afina'): Capture
{
    return Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'eventId' => $event, 'source' => $source, 'amount' => 24200,
        'allocations' => [['shop', '1001', 12100], ['shop', '1003', 12100]]]))[0];
}

function fakturoidSingleCapture(string $fact, string $order, ?string $event = null, string $source = 'afina'): Capture
{
    return Capture::fromEvent(fakturoidCaptured(['factId' => $fact, 'eventId' => $event, 'source' => $source, 'amount' => 12100, 'allocations' => [['shop', $order, 12100]]]))[0];
}

function fakturoidReviewOf(\Closure $call): ?string
{
    try {
        $call();
    } catch (ReviewRequired $e) {
        return $e->errorCode;
    }

    return null;
}

it('meets a split payment 0.1.10 posted again when its fact comes back under another event, and reviews one nothing proves', function () {
    $post = fakturoidTwoInvoices($this);
    $uuid = fn () => \Illuminate\Support\Str::uuid()->toString();

    // A Finance payment: the 0.1.10 intent on the invoice names the same Finance payment, whatever the event.
    $old = $post(0, fakturoidSplitCapture('fin', $uuid())->legacy());
    $writes = count($this->fake->calls('POST'));
    $again = $post(0, fakturoidSplitCapture('fin', $uuid()));
    // A gateway's payment: only the event that wrote the ref proves it.
    $post(0, fakturoidSplitCapture('gw', $uuid(), 'gateway')->legacy());
    $gateway = count($this->fake->calls('POST'));
    $refused = fakturoidReviewOf(fn () => $post(0, fakturoidSplitCapture('gw', $uuid(), 'gateway')));

    expect($again['payment_id'])->toBe($old['payment_id'])
        ->and($gateway)->toBe($writes + 1)
        ->and($refused)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and(count($this->fake->calls('POST')))->toBe($gateway)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([2, 0]);
});

it('reviews an intent under the old ref of an order of a split fact that it cannot prove its own, never sending beside it', function () {
    $post = fakturoidTwoInvoices($this);

    // A single-order fact `x:1001` of order 1001 in flight on the same invoice: the same intent key as split `x`'s 0.1.10 one.
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    expect(fn () => $post(0, fakturoidSingleCapture('x:1001', '1001')))->toThrow(InDoubt::class);
    $writes = count($this->fake->calls('POST'));
    $foreign = fakturoidReviewOf(fn () => $post(0, fakturoidSplitCapture('x')));

    // Split `z`'s own 0.1.10 intent in flight, as 0.1.10 left it: no event, and here no Finance payment either.
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    $event = \Illuminate\Support\Str::uuid()->toString();
    expect(fn () => $post(0, fakturoidSplitCapture('z', $event, 'gateway')->legacy()))->toThrow(InDoubt::class);
    DB::table(PaymentIntents::TABLE)->where('fact_ref', 'z:1001')->update(['event_id' => null]);
    $sent = count($this->fake->calls('POST'));
    $unproven = fakturoidReviewOf(fn () => $post(0, fakturoidSplitCapture('z', $event, 'gateway')));

    expect($foreign)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and($sent)->toBe($writes + 1)
        ->and($unproven)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and(count($this->fake->calls('POST')))->toBe($sent)
        ->and(DB::table(PaymentIntents::TABLE)->where('fact_ref', 'like', '%/%')->count())->toBe(0);
});

it('never lets a single-order fact `<fact>:<order>` take the payment 0.1.10 posted for that order of split `<fact>`', function () {
    $post = fakturoidTwoInvoices($this);
    $uuid = fn () => \Illuminate\Support\Str::uuid()->toString();

    $split = $post(0, fakturoidSplitCapture('x', $uuid())->legacy());
    $writes = count($this->fake->calls('POST'));
    $taken = fakturoidReviewOf(fn () => $post(0, fakturoidSingleCapture('x:1001', '1001')));

    // A single-order fact of that shape meets its own payment again: by its event, or by its Finance payment.
    $event = $uuid();
    $own = $post(1, fakturoidSingleCapture('y:1002', '1002', $event));
    $sameEvent = $post(1, fakturoidSingleCapture('y:1002', '1002', $event));
    $otherEvent = $post(1, fakturoidSingleCapture('y:1002', '1002', $uuid()));
    // A gateway's has neither under another event: a person decides.
    $post(1, fakturoidSingleCapture('g:1002', '1002', $uuid(), 'gateway'));
    $gateway = fakturoidReviewOf(fn () => $post(1, fakturoidSingleCapture('g:1002', '1002', $uuid(), 'gateway')));

    expect($taken)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and($sameEvent['payment_id'])->toBe($own['payment_id'])
        ->and($otherEvent['payment_id'])->toBe($own['payment_id'])
        ->and($gateway)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)
        ->and(count($this->fake->calls('POST')))->toBe($writes + 2)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([1, 2])
        ->and($split['payment_id'])->not->toBe($own['payment_id']);
});

it('posts a payment of several orders under the new ref when 0.1.10 left nothing for it', function () {
    ($this->order)();
    ($this->order)(['localId' => '1002']);

    $both = ($this->deliver)(['amount' => 24200, 'factId' => 'fact-new', 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]);

    expect($both->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('fact_ref')->all())->toBe(['fact-new/shop/1001', 'fact-new/shop/1002']);
});

it('fails a payment of two orders with one incomplete allocation permanently, without touching either order', function () {
    ($this->order)();
    ($this->order)(['localId' => '1002']);
    $event = fakturoidCaptured(['amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]);
    $payload = $event->payload;
    unset($payload['allocations'][1]['order_local_id']);
    $stripped = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, $payload);

    $outcome = $this->s['delivery']->payment($this->s['connection']->id(), $stripped);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, 'minimisation_policy_missing'])
        ->and(($this->invoices)())->toBe([]);
});

it('splits a payment of several orders into one payment each and refuses one without amounts', function () {
    ($this->order)();
    ($this->order)(['localId' => '1002']);

    $both = ($this->deliver)(['amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]);
    $refused = fakturoidCatch(fn () => Capture::fromEvent(fakturoidCaptured(['amount' => 24200, 'allocations' => [['shop', '1003', null], ['shop', '1004', null]]])));

    expect($both->receipt['orders'])->toHaveCount(2)
        ->and(($this->invoices)())->toHaveCount(2)
        ->and(array_map(fn ($i) => count($i['payments']), ($this->invoices)()))->toBe([1, 1])
        ->and($refused->errorCode)->toBe('PAYMENT_ALLOCATION_UNKNOWN');
});

// ---- Manual trigger ------------------------------------------------------------------------------------------

it('issues an invoice by hand with fakturoid:invoice, and refuses without a reason', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    ($this->order)();
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\InvoiceCommand(), $input, $this->s['invoiceActions']);

    [$refused, $why] = $run(['order' => '1001']);
    [$code, $out] = $run(['order' => '1001', '--reason' => 'Paid in cash at the counter']);
    $invoice = ($this->invoices)()[0];

    expect([$refused, $why])->toBe([1, 'Give the reason the invoice is issued by hand: --reason="…".'])
        ->and($code)->toBe(0)
        ->and($out)->toStartWith("Issued Fakturoid invoice {$invoice['number']} (id {$invoice['id']}), kept in aFina as document ")
        ->and($invoice['payments'])->toBe([]);
});

it('issues an invoice by hand without a reason and logs it as null with the actor', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    ($this->order)();
    $log = fakturoidLogger();
    $actions = new \Elcreator\aFinaFakturoid\Invoice\InvoiceActions($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['exporter'],
        $this->s['reviews'], $this->s['clock'], $log);

    $noActor = fakturoidCatch(fn () => $actions->issue('1001', null, ' '));
    $receipt = $actions->issue('1001', null, 'mcp:5');

    expect($noActor)->toBeInstanceOf(\InvalidArgumentException::class)
        ->and($receipt)->toMatchArray(['invoice_id' => ($this->invoices)()[0]['id'], 'connection_id' => $this->s['connection']->id()])
        ->and($log->records[0]['context'])->toMatchArray(['actor' => 'mcp:5', 'reason' => null]);
});

it('posts no payment aFina adopted from this Fakturoid account, and still posts one adopted from another', function (bool $here) {
    if (!class_exists(\Elcreator\aFina\Finance\External\ExternalOrigins::class)) {
        $this->markTestSkipped('this aFina has no Finance\\External');
    }

    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date']]);
    $order = ($this->order)();
    $uuid = '0192a4f0-7c1e-7d3a-9b1e-0000000000d1';
    // ACC-07: the ledger records where an adopted payment came from.
    (new \Elcreator\aFina\Finance\External\ExternalOrigins())->adopted('live', $here ? $this->s['connection']->id() : 'another-connection', '', $uuid, 'payment', '77',
        new \Elcreator\aFina\Documents\Issuers\OrderIdentity('live', FAKTUROID_TEST_SOURCE, '1001'), new \Elcreator\aFina\Events\Money(12100, 'CZK'));
    $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $outcome = ($this->deliver)(['amount' => 12100, 'factId' => 'fact-adopted', 'entityId' => $uuid]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['payment_skipped'] ?? null)->toBe($here ? 'from_connection' : null)
        ->and(($this->invoices)()[0]['payments'])->toHaveCount($here ? 0 : 1)
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe($here ? 0 : 1);
})->with(['adopted from this account' => true, 'adopted from another connection' => false]);
