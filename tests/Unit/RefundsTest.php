<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Refunds\Refund;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], bool $vatPayer = true, string $slug = FakeFakturoid::ACCOUNT, ?\Elcreator\aFina\Delivery\Parking $parking = null): void {
        if (!$vatPayer) {
            $this->fake->updateAccount($slug, ['vat_mode' => 'non_vat_payer']);
        }

        // An invoice issued by hand is dated by its issue (its payment date is not known).
        $this->s = fakturoidInbound($this->fake, array_replace_recursive(['invoice' => ['taxable_date' => 'issue_date']], $package), $slug, $parking);

        if (!$vatPayer || $slug !== FakeFakturoid::ACCOUNT) {
            $this->s['snapshots']->refresh($this->s['connection'], $this->s['client']);
            $this->s['connection'] = $this->s['repo']->get($this->s['connection']->id());
        }
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    // A paid invoice: the capture issues it and posts its payment.
    $this->paid = function (array $o = []) {
        $order = ($this->order)($o);

        return $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c1', 'amount' => $order->total->amount_minor]));
    };
    // An unpaid invoice, issued by hand.
    $this->unpaid = fn (array $o = []) => $this->s['exporter']->export($this->s['connection'], ($this->order)($o), $this->s['client'], InvoiceExporter::MANUAL);
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded($o));
    $this->corrections = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'correction'));
    $this->invoice = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0];
    $this->reviews = fn (?string $code = null) => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
        static fn ($r) => $code === null || $r->code === $code));
    // A proforma paid by a bank transfer Fakturoid paired, read afresh: the capture and its follow-up documents.
    $this->bankPaid = function () {
        $receipt = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
        $this->fake->merchant()->bankTransfer($receipt['variable_symbol'], 121.00, '2026-12-08');
        $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
        fakturoidWork($this->s);

        return $receipt;
    };
    $this->command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\RefundCommand(), $input, $this->s['reader'], $this->s['connections'],
        $this->s['orderRefs'], $this->s['clients'], $this->s['refunds'], $this->s['reviews'], $this->s['settings']);
    // The event that cancels the order; called again, the same event delivered once more.
    $this->cancelling = null;
    $this->cancelled = function () {
        $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));
        $this->cancelling ??= fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9);

        return $this->s['delivery']->order($this->s['connection']->id(), $this->cancelling);
    };
    // An edit of the cancelled order, now.
    $this->edited = function (?int $before = 9) {
        $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

        return $this->s['delivery']->order($this->s['connection']->id(),
            fakturoidStatusChange(fakturoidOrder1001Updated(\Elcreator\aFina\Events\Timestamp::format(\Carbon\Carbon::now())), $before, 9));
    };
});

// ---- Refunds of a VAT payer (spec §13.1) ----------------------------------------------------------------------

it('corrects a paid invoice by one line at its rate, dated by the refund, links it in K44 and pays it back, once', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $first = ($this->refund)(['eventId' => '0192a4f0-0000-7000-8000-0000000000a1', 'amount' => 2420]);
    $writes = count($this->fake->writes());
    $again = ($this->refund)(['eventId' => '0192a4f0-0000-7000-8000-0000000000a1', 'amount' => 2420]);
    $correction = ($this->corrections)()[0];
    $document = $this->s['queries']->find($first->receipt['document_id']);
    $invoiceDocument = $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt)->toMatchArray(['correction_id' => $correction['id'], 'refund_payment_id' => $correction['payments'][0]['id']])
        ->and($correction)->toMatchArray(['correction_id' => ($this->invoice)()['id'], 'taxable_fulfillment_due' => '2026-12-08', 'vat_price_mode' => 'from_total_with_vat',
            'note' => 'Refund of a payment', 'total' => -24.2, 'status' => 'paid'])
        ->and($correction['lines'])->toHaveCount(1)
        ->and($correction['lines'][0])->toMatchArray(['name' => 'Refund', 'quantity' => -1.0, 'unit_price' => 24.2, 'vat_rate' => 21.0])
        ->and($correction['custom_id'])->toBe('evo:default:shop:order:1001:correction:' . Refund::fromEvent(fakturoidRefunded())[0]->factRef)
        ->and($document->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and(array_map(fn (DocumentLink $l) => [$l->type, $l->id, $l->relation], $document->links))->toEqualCanonicalizing([
            ['order', '1001', 'order'], ['document', $invoiceDocument, 'corrects'], ['payment', '0192a4f0-7c1e-7d3a-9b1e-00000000f001', 'refund'],
        ])
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->reviews)())->toBe([]);
});

it('corrects an unpaid invoice without a refund payment', function () {
    ($this->unpaid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)();

    expect($outcome->receipt)->toMatchArray(['refund_payment' => 'invoice_unpaid'])
        ->and(($this->corrections)()[0]['payments'])->toBe([]);
});

it('takes one correction per invoice: a second refund raises CORRECTION_EXISTS and issues nothing', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    ($this->refund)(['factId' => 'refund-fact-1']);

    $second = ($this->refund)(['factId' => 'refund-fact-2', 'refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f002']);

    expect($second->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->corrections)())->toHaveCount(1);
});

it('adopts Fakturoid\'s refusal of a second correction as CORRECTION_EXISTS', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::refused('correction_id', 'has already been corrected'), 'POST', 'accounts/*/invoices.json');

    $outcome = ($this->refund)();

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->corrections)())->toBe([]);
});

it('raises REFUND_MIXED_RATES when the invoice has several rates and the refund names no lines, and parks the refund for a person to split', function () {
    ($this->paid)(['total' => 23300, 'lines' => [fakturoidLine(), fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12', 'unit' => 10000])]]);
    $this->fake->advance(3600);

    $outcome = ($this->refund)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->reviews)(ReviewRequired::REFUND_MIXED_RATES))->toHaveCount(1)
        ->and(($this->corrections)())->toBe([]);
});

it('counts a small genuine line\'s rate and leaves out only the rounding line', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $id = (string) ($this->invoice)()['id'];
    $lines = &$this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][$id]['lines'];
    $lines[] = ['name' => 'Rounding', 'quantity' => 1.0, 'unit_price' => 0.01, 'vat_rate' => 0.0];

    $rounded = ($this->refund)(['amount' => 2420]);
    $lines[] = ['name' => 'Sticker', 'quantity' => 1.0, 'unit_price' => 0.04, 'vat_rate' => 12.0];

    expect($rounded->receipt)->toHaveKey('correction_id')
        ->and(($this->corrections)()[0]['lines'][0])->toMatchArray(['vat_rate' => 21.0])
        ->and($this->s['corrections']->rates($this->s['connection'], ($this->invoice)()))->toEqualCanonicalizing(['21', '12']);
});

it('reads the invoice\'s line amounts at the currency\'s own precision', function () {
    $invoice = ['currency' => 'KWD', 'lines' => [
        ['name' => 'Goods', 'quantity' => 1.0, 'unit_price' => 10.0, 'vat_rate' => 21.0],
        ['name' => 'Sticker', 'quantity' => 1.0, 'unit_price' => 0.004, 'vat_rate' => 12.0],
        ['name' => 'Rounding', 'quantity' => 1.0, 'unit_price' => 0.005, 'vat_rate' => 0.0],
    ]];

    expect($this->s['corrections']->rates($this->s['connection'], $invoice))->toEqualCanonicalizing(['21', '12'])
        ->and($this->s['corrections']->rates($this->s['connection'], ['currency' => 'JPY', 'lines' => [['name' => 'Goods', 'quantity' => 2.0, 'unit_price' => 500.0, 'vat_rate' => 10.0]]]))->toBe(['10']);
});

it('corrects the refunded order lines when the refund names them', function () {
    ($this->paid)(['total' => 23300, 'lines' => [fakturoidLine(), fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12', 'unit' => 10000])]]);
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 11200, 'lines' => [['l2', 11200, '1']]]);
    $correction = ($this->corrections)()[0];

    expect($outcome->receipt)->toHaveKey('correction_id')
        ->and($correction['lines'])->toHaveCount(1)
        ->and($correction['lines'][0])->toMatchArray(['name' => 'Book', 'quantity' => -1.0, 'unit_price' => 112.0, 'vat_rate' => 12.0])
        ->and($correction['total'])->toBe(-112.0);
});

it('corrects a refunded line at its own rate when the invoice has another line of the same name', function () {
    ($this->paid)(['total' => 23300, 'lines' => [fakturoidLine(['name' => 'Book']), fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12', 'unit' => 10000])]]);
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 11200, 'lines' => [['l2', 11200, '1']]]);

    expect($outcome->receipt)->toHaveKey('correction_id')
        ->and(($this->corrections)()[0]['lines'][0])->toMatchArray(['name' => 'Book', 'unit_price' => 112.0, 'vat_rate' => 12.0]);
});

it('raises REFUND_LINE_AMBIGUOUS when same-name lines differ in rate and none has the order line\'s rate', function () {
    ($this->paid)(['total' => 23300, 'lines' => [fakturoidLine(['name' => 'Book']), fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12', 'unit' => 10000])]]);
    $this->fake->advance(3600);
    $id = (string) ($this->invoice)()['id'];
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][$id]['lines'][1]['vat_rate'] = 10;

    $outcome = ($this->refund)(['amount' => 11200, 'lines' => [['l2', 11200, '1']]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->reviews)(ReviewRequired::REFUND_LINE_AMBIGUOUS))->toHaveCount(1)
        ->and(($this->corrections)())->toBe([]);
});

it('raises REFUND_LINE_UNKNOWN for a refunded line the invoice does not have', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 2420, 'lines' => [['l9', 2420]]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->reviews)(ReviewRequired::REFUND_LINE_UNKNOWN))->toHaveCount(1);
});

it('raises REFUND_BEFORE_INVOICE when the invoice was issued after the refund', function () {
    ($this->paid)();

    $outcome = ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::REFUND_BEFORE_INVOICE])
        ->and(($this->corrections)())->toBe([]);
});

it('skips the refund of a cancelled invoice and of another source, and its own events', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $id = ($this->invoice)()['id'];
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id]['status'] = 'cancelled';

    expect(($this->refund)()->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and(($this->refund)(['factId' => 'refund-other', 'allocations' => [['other-shop', '1001', 2100]]])->receipt)->toMatchArray(['skipped' => 'no_invoice'])
        ->and(($this->refund)(['source' => 'afinafakturoid'])->receipt)->toBe(['skipped' => 'own_event'])
        ->and(($this->corrections)())->toBe([]);
});

it('makes no correction for a refund that only follows money an accounting service took away', function () {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->paid)();
    $row = static fn (string $table, array $values): array => $values + array_map(static fn (array $c) => str_contains($c['type_name'], 'int') ? 0 : (str_contains($c['type_name'], 'date') ? '2026-12-08 10:00:00' : ''),
        array_column(array_filter(Schema::getColumns($table), static fn (array $c) => !$c['nullable'] && !$c['auto_increment'] && $c['default'] === null), null, 'name'));
    $money = DB::table(ExternalMoneyLedger::TABLE)->insertGetId($row(ExternalMoneyLedger::TABLE, ['source' => 'fakturoid']));
    DB::table(ExternalMoneyLedger::EVENTS)->insert($row(ExternalMoneyLedger::EVENTS, ['money_id' => $money, 'seq' => 1, 'refund_uuid' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009']));

    // A site's own minimisation policy may hide the refund's id; aFina finds it by the event.
    $payment = DB::table('afina_payments')->insertGetId($row('afina_payments', ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-0000000000aa']));
    $fact = '0192a4f0-7c1e-7d3a-9b1e-0000000000bb';
    DB::table('afina_refunds')->insert($row('afina_refunds', ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009', 'payment_id' => $payment, 'fact_id' => $fact]));
    DB::table('afina_transactions')->insert($row('afina_transactions', ['payment_id' => $payment, 'fact_id' => $fact, 'event_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000cc']));
    $event = fakturoidRefunded(['factId' => 'mirror']);
    $hidden = IntegrationEvent::fromArray(['event_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000cc', 'source_entity_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000aa',
        'payload' => array_diff_key($event->payload, ['refund_id' => 1])] + $event->toArray());

    expect(($this->refund)(['refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009', 'factId' => 'mirror'])->receipt)->toBe(['skipped' => 'follows_accounting_service'])
        ->and($this->s['delivery']->refund($this->s['connection']->id(), $hidden)->receipt)->toBe(['skipped' => 'follows_accounting_service'])
        ->and(($this->corrections)())->toBe([])
        ->and(($this->refund)()->receipt)->not->toHaveKey('skipped')
        ->and(($this->corrections)())->toHaveCount(1);
});

it('lets a refund wait while aFina is not migrated and cannot tell whether it needs a correction', function () {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->paid)();
    $rename = static fn (string $from, string $to) => Schema::table(ExternalMoneyLedger::EVENTS, static fn ($table) => $table->renameColumn($from, $to));
    $rename('refund_uuid', 'refund_away');
    $waits = ($this->refund)();
    $none = ($this->corrections)();
    $rename('refund_away', 'refund_uuid');

    expect([$waits->kind, $waits->code, $waits->wakeAt?->getTimestamp()])->toBe([DeliveryOutcome::PARKED, 'AWAITING_AFINA_MIGRATION', \Carbon\Carbon::now()->getTimestamp() + 300])
        ->and($none)->toBe([])
        ->and(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->corrections)())->toHaveCount(1);
});

// ---- Before the invoice ---------------------------------------------------------------------------------------

it('parks a refund of an order still to be invoiced on the order, and skips one of a cancelled order', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->order)();

    $parked = ($this->refund)();
    ($this->order)(['status' => 9]);
    $cancelled = ($this->refund)();

    expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_map(fn ($subject) => $subject->toArray(), $parked->wakeOn))->toContain(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($cancelled->receipt)->toBe(['skipped' => 'no_invoice', 'order_local_id' => '1001']);
});

it('raises REFUND_ON_ADVANCE for a refund of an order that has a proforma only', function () {
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');

    $outcome = ($this->refund)();

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::REFUND_ON_ADVANCE])
        ->and(($this->corrections)())->toBe([]);
});

it('handles each refunded order of a refund on its own', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $refunds = Refund::fromEvent(fakturoidRefunded(['amount' => 3000, 'allocations' => [['shop', '1001', 2000], ['shop', '1002', 1000]]]));

    expect(array_map(fn (Refund $r) => [$r->orderLocalId, $r->money->amount_minor], $refunds))->toBe([['1001', 2000], ['1002', 1000]])
        ->and($refunds[0]->factRef)->not->toBe($refunds[1]->factRef)
        ->and(Refund::fromEvent(fakturoidRefunded(['allocations' => []])))->toBe([]);
});

it('keys the refunded orders of two sources with the same local id apart', function () {
    $refunds = Refund::fromEvent(fakturoidRefunded(['amount' => 3000, 'allocations' => [['shop', '1001', 2000], ['other', '1001', 1000]]]));

    $key = fn (Refund $r) => \Elcreator\aFinaFakturoid\Refunds\Corrections::operationKey($this->s['connection'], fakturoidOrder(), $r->factRef);

    expect($refunds[0]->factRef)->not->toBe($refunds[1]->factRef)
        ->and($key($refunds[0]))->not->toBe($key($refunds[1]));
});

// ---- A non-VAT payer (LB-CZ-VAT-NON-PAYER) --------------------------------------------------------------------

it('cancels the whole invoice of a non-VAT payer on a full refund, and asks a person about a partial one', function () {
    ($this->setUp)([], false);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);

    $partial = ($this->refund)(['amount' => 4000]);
    $full = ($this->refund)(['amount' => 10000, 'factId' => 'refund-fact-2']);
    $invoice = ($this->invoice)();
    $document = $this->s['queries']->find($this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder()));

    expect($partial->receipt)->toMatchArray(['review' => ReviewRequired::PARTIAL_REFUND_NON_VAT])
        ->and($full->receipt)->toMatchArray(['cancelled' => $invoice['id']])
        ->and($invoice['status'])->toBe('cancelled')
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::CANCELLED)
        ->and(($this->corrections)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json')[0]->query)->toBe(['event' => 'cancel']);
});

it('asks a person about every partial refund of a non-VAT payer, not only the first', function () {
    ($this->setUp)([], false);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);

    $first = ($this->refund)(['amount' => 4000]);
    $second = ($this->refund)(['amount' => 1000, 'factId' => 'refund-fact-2']);

    expect($first->receipt)->toMatchArray(['review' => ReviewRequired::PARTIAL_REFUND_NON_VAT])
        ->and($second->receipt)->toMatchArray(['review' => ReviewRequired::PARTIAL_REFUND_NON_VAT])
        ->and(($this->reviews)(ReviewRequired::CORRECTION_EXISTS))->toBe([])
        ->and(DB::table('fakturoid_refunds')->pluck('review_code')->all())->toBe([ReviewRequired::PARTIAL_REFUND_NON_VAT, ReviewRequired::PARTIAL_REFUND_NON_VAT])
        // Each refund has its own item, keyed by its row; settling reuses it, so neither counts a repeat.
        ->and(DB::table('fakturoid_refunds')->pluck('review_id')->map(fn ($id) => (int) $id)->all())->toBe([$first->receipt['review_id'], $second->receipt['review_id']])
        ->and($first->receipt['review_id'])->not->toBe($second->receipt['review_id'])
        ->and(array_map(fn ($i) => [$i->subjectKey, $i->count], ($this->reviews)(ReviewRequired::PARTIAL_REFUND_NON_VAT)))
        ->toBe(DB::table('fakturoid_refunds')->orderBy('id')->pluck('id')->map(fn ($id) => ['fakturoid_refund:' . $id, 1])->all())
        ->and(($this->reviews)(ReviewRequired::PARTIAL_REFUND_NON_VAT)[0]->details)->toMatchArray(['order_local_id' => '1001', 'fact_ref' => 'refund-fact-1']);
});

it('raises a refund\'s review item and links it to the row together, so a stop between them leaves neither', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    DB::connection()->beforeExecuting(function (string $sql) {
        if (str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'fakturoid_refunds') && str_contains($sql, 'review_id')) {
            throw new \RuntimeException('stopped');
        }
    });

    try {
        ($this->refund)(['amount' => 12200]);
    } catch (\RuntimeException) {
    }

    expect(($this->reviews)(ReviewRequired::REFUND_EXCEEDS_INVOICE))->toBe([])
        ->and(DB::table('fakturoid_refunds')->first())->toMatchObject(['status' => 'pending', 'review_id' => null]);
});

it('resolves only the refund whose own review item is closed, not another refund of the order under the same code', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->paid)();
    $this->fake->advance(3600);

    $first = ($this->refund)(['amount' => 12200]);
    $second = ($this->refund)(['amount' => 12300, 'factId' => 'refund-fact-2']);
    $replay = ($this->refund)(['amount' => 12200]);
    $this->s['reviews']->resolve($first->receipt['review_id'], 'admin', 'corrected by hand');
    $this->s['refundDeadlines']->run();

    expect($first->receipt['review_id'])->not->toBe($second->receipt['review_id'])
        ->and($replay->receipt['review_id'])->toBe($first->receipt['review_id'])
        ->and(DB::table('fakturoid_refunds')->orderBy('id')->pluck('status')->all())->toBe(['resolved', 'review'])
        ->and(($this->reviews)(ReviewRequired::REFUND_EXCEEDS_INVOICE))->toHaveCount(1);
});

it('finds the cancel of a non-VAT payer\'s full refund whose answer was lost', function () {
    ($this->setUp)([], false);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/fire.json');

    $lost = ($this->refund)(['amount' => 10000]);
    $this->fake->advance(600);
    $found = ($this->refund)(['amount' => 10000]);

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($found->receipt)->toMatchArray(['cancelled' => ($this->invoice)()['id']])
        ->and($found->receipt)->not->toHaveKey('skipped')
        ->and($this->fake->writes('accounts/*/invoices/*/fire.json'))->toHaveCount(1)
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('cancelled');
});

// ---- Cancelled orders (spec §13.3) ----------------------------------------------------------------------------

it('cancels an unpaid proforma of a cancelled order', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $issued = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');

    $outcome = ($this->cancelled)();
    $again = ($this->cancelled)();
    $proforma = $this->fake->record('invoices', (int) $issued['proforma_id']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['cancellation']['proforma'])->toMatchArray(['cancelled' => $proforma['id']])
        ->and($proforma['status'])->toBe('cancelled')
        ->and($again->receipt['cancellation']['proforma'])->toMatchArray(['skipped' => 'cancelled'])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toHaveCount(1);
});

it('parks the cancel of an order whose invoice create is in flight, and corrects the invoice once it is attached', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    try {
        ($this->unpaid)();
    } catch (\Throwable) {
        // The create's answer is lost: its intent is sent, its reference is not attached.
    }

    $parked = ($this->cancelled)();
    $this->fake->advance(3600);
    ($this->unpaid)();
    $outcome = ($this->cancelled)();

    expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($parked->code)->toBe('AWAITING_INVOICE')
        ->and(array_map(fn ($subject) => $subject->toArray(), $parked->wakeOn))->toBe([['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1001']])
        ->and($outcome->receipt['cancellation']['invoice'])->toHaveKey('correction_id')
        ->and(($this->corrections)())->toHaveCount(1);
});

it('corrects the whole unpaid invoice of a VAT payer when its order is cancelled', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->unpaid)();

    $outcome = ($this->cancelled)();
    $again = ($this->cancelled)();
    $correction = ($this->corrections)()[0];

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['correction_id' => $correction['id']])
        ->and($correction)->toMatchArray(['total' => -121.0, 'note' => 'Order cancelled', 'taxable_fulfillment_due' => '2026-12-08'])
        ->and($correction['custom_id'])->toBe('evo:default:shop:order:1001:correction:cancel')
        ->and($correction['lines'][0])->toMatchArray(['quantity' => -1.0, 'unit_price' => 100.0, 'vat_rate' => 21.0])
        ->and($again->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'corrected'])
        ->and(($this->corrections)())->toHaveCount(1);
});

it('asks a person about a cancelled order whose unpaid invoice has a partial refund correction, never reporting it corrected', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->unpaid)();
    $this->fake->advance(3600);
    ($this->refund)(['amount' => 2420]);

    $outcome = ($this->cancelled)();
    $again = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and($outcome->receipt['cancellation']['invoice'])->not->toHaveKey('skipped')
        ->and($again->receipt['cancellation']['invoice'])->toMatchArray(['review' => ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->reviews)(ReviewRequired::CORRECTION_EXISTS))->toHaveCount(1)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->invoice)()['status'])->not->toBe('cancelled');
});

it('takes a full refund\'s correction of an unpaid invoice as the cancelled order\'s correction', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->unpaid)();
    $this->fake->advance(3600);
    ($this->refund)(['amount' => 12100]);

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'corrected', 'correction_id' => ($this->corrections)()[0]['id']])
        ->and(($this->reviews)())->toBe([])
        ->and(($this->corrections)())->toHaveCount(1);
});

it('asks a person when invoice.cancel_mode is review, and leaves a paid invoice to its refund', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]], 'invoice' => ['cancel_mode' => 'review']]);
    ($this->unpaid)();

    $review = ($this->cancelled)();

    expect($review->receipt['cancellation']['invoice'])->toMatchArray(['review' => ReviewRequired::CANCEL_NEEDS_DECISION])
        ->and(($this->corrections)())->toBe([]);
});

it('leaves a paid invoice to its refund when the order is cancelled', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->paid)();

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'paid'])
        ->and(($this->corrections)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toBe([]);
});

it('cancels the unpaid invoice of a non-VAT payer when its order is cancelled', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]], false);
    ($this->unpaid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['cancelled' => ($this->invoice)()['id']])
        ->and(($this->invoice)()['status'])->toBe('cancelled');
});

it('raises CANCEL_REFUSED when Fakturoid refuses the cancel, and changes nothing', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $issued = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $issued['proforma_id']]['locked_at'] = '2026-12-08T10:00:00+01:00';

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['proforma'])->toMatchArray(['review' => ReviewRequired::CANCEL_REFUSED])
        ->and($this->fake->record('invoices', (int) $issued['proforma_id'])['status'])->not->toBe('cancelled');
});

it('reads a cancel whose answer was lost before sending it again', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $issued = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $hold = $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PROFORMA_ORDER_CHANGED, 'order:shop:1001', ['fields' => ['total']]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/fire.json');

    $lost = ($this->cancelled)();
    $this->fake->advance(600);
    $found = ($this->cancelled)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($found->receipt['cancellation']['proforma'])->toMatchArray(['skipped' => 'cancelled', 'hold_closed' => $hold->id])
        ->and($this->s['reviews']->find($hold->id)->isOpen())->toBeFalse()
        ->and($this->fake->writes('accounts/*/invoices/*/fire.json'))->toHaveCount(1)
        ->and($this->fake->record('invoices', (int) $issued['proforma_id'])['status'])->toBe('cancelled')
        ->and($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $issued['proforma_id'])->status(DocumentStatus::LIFECYCLE))
        ->toBe(DocumentStatus::CANCELLED);
});

it('raises CANCEL_WITH_PAYMENTS for a cancelled order whose proforma has a payment', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $issued = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $this->s['client']->post("invoices/{$issued['proforma_id']}/payments.json", ['amount' => '50.00', 'paid_on' => '2026-12-08']);

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['proforma'])->toMatchArray(['review' => ReviewRequired::CANCEL_WITH_PAYMENTS])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toBe([]);
});

it('raises REFUND_EXCEEDS_INVOICE for a refund larger than the invoice', function () {
    ($this->paid)();
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 12200]);

    expect($outcome->receipt)->toMatchArray(['review' => ReviewRequired::REFUND_EXCEEDS_INVOICE])
        ->and(($this->corrections)())->toBe([]);
});

it('lets a live order with an invoice pass no further without a trigger', function () {
    ($this->paid)();
    $calls = count($this->fake->calls());
    $updated = fn (string $id) => $this->s['delivery']->order($this->s['connection']->id(), new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(),
        'OrderUpdated', 1, 'shop', 'order', $id, null, '2026-12-08T11:00:00.000Z', '2026-12-08T11:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']));

    expect($updated('1001')->receipt)->toBe(['skipped' => 'trigger'])
        ->and($this->fake->calls())->toHaveCount($calls)
        ->and(($this->reviews)())->toBe([]);
});

it('leaves the inbound side nothing to do after its own cancel and correction', function () {
    ($this->setUp)([], false);
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);
    ($this->refund)(['amount' => 10000]);
    $id = ($this->invoice)()['id'];
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
    $this->s['inboundQueue']->enqueue($this->s['connection'], $id);
    fakturoidWork($this->s);

    expect(($this->reviews)())->toBe([])
        ->and($this->s['queries']->find($documentId)->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::CANCELLED);
});

it('raises no review on the inbound pass after a correction and its refund payment', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $receipt = ($this->refund)()->receipt;
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder());
    $this->s['inboundQueue']->enqueue($this->s['connection'], ($this->invoice)()['id']);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['correction_id']);
    fakturoidWork($this->s);

    expect(($this->reviews)())->toBe([])
        ->and($this->s['queries']->find($documentId)->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and($this->s['queries']->find($receipt['document_id'])->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED);
});

// ---- Review round 1 ------------------------------------------------------------------------------------------

it('handles each refunded order of one refund on its own: a waiting order holds back none of the others', function () {
    ($this->paid)();
    $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $this->fake->advance(3600);
    $event = ['amount' => 3000, 'allocations' => [['shop', '1002', 1000], ['shop', '1001', 2000]], 'eventId' => '0192a4f0-0000-7000-8000-0000000000b1'];

    $first = ($this->refund)($event);
    $writes = count($this->fake->writes());
    $again = ($this->refund)($event);

    expect($first->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_map(fn ($subject) => $subject->toArray(), $first->wakeOn))->toContain(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1002'])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0]['total'])->toBe(-20.0)
        ->and($again->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(count($this->fake->writes()))->toBe($writes);
});

it('settles a review of one refunded order and corrects the others', function () {
    ($this->paid)();
    $this->s['proformas']->issue($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100])), $this->s['client'],
        ProformaExporter::MANUAL, 'console');
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 3000, 'allocations' => [['shop', '1002', 1000], ['shop', '1001', 2000]]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['orders'][0])->toMatchArray(['order_local_id' => '1002', 'review' => ReviewRequired::REFUND_ON_ADVANCE])
        ->and($outcome->receipt['orders'][1])->toHaveKey('correction_id')
        ->and(($this->corrections)())->toHaveCount(1);
});

it('corrects the later refunded orders when an earlier one fails for good, with a review on the failed one', function () {
    ($this->paid)();
    $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c2', 'orderId' => '1002']));
    $this->fake->advance(3600);
    // Order 1002 comes first: its correction is refused.
    $this->fake->inject(Fault::refused('lines', 'is invalid'), 'POST', 'accounts/*/invoices.json');

    $outcome = ($this->refund)(['amount' => 3000, 'allocations' => [['shop', '1002', 1000], ['shop', '1001', 2000]]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0]['total'])->toBe(-20.0)
        ->and(array_map(fn ($r) => [$r->code, $r->subjectKey], ($this->reviews)()))->toBe([['VALIDATION_LINES', 'order:shop:1002']]);
});

it('retries a refund whose payment back is in doubt, and finds the payment instead of sending it twice', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    $lost = ($this->refund)();
    $this->fake->advance(600);
    $found = ($this->refund)();
    $correction = ($this->corrections)()[0];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($found->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($found->receipt)->toMatchArray(['refund_payment_id' => $correction['payments'][0]['id']])
        ->and($correction['payments'])->toHaveCount(1)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('does not take an earlier partial payment of the same day for a refund payment in doubt', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->inject(Fault::serverError(), 'POST', 'accounts/*/invoices/*/payments.json');

    $lost = ($this->refund)(['amount' => 2420]);
    $correction = ($this->corrections)()[0];
    $partial = $this->fake->merchant()->pay((int) $correction['id'], 10.0, '2026-12-08');
    $this->fake->advance(600);
    $found = ($this->refund)(['amount' => 2420]);
    $correction = ($this->corrections)()[0];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($found->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($found->receipt['refund_payment_id'])->not->toBe($partial)
        ->and($correction['payments'])->toHaveCount(2)
        ->and($correction['status'])->toBe('paid');
});

it('parks the refund payment on a correction whose total a person must check, and pays it once the review is resolved', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');
    $this->fake->clearJournal();

    $outcome = ($this->refund)();
    $again = ($this->refund)();
    $review = ($this->reviews)(ReviewRequired::CORRECTION_TOTAL_MISMATCH)[0];

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_map(fn ($subject) => $subject->toArray(), $outcome->wakeOn))->toContain(['source' => 'afinafakturoid', 'entity_type' => 'fakturoid_review', 'entity_id' => (string) $review->id])
        ->and($again->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->corrections)()[0]['payments'])->toBe([])
        ->and($this->fake->writes('accounts/*/invoices/*/payments.json'))->toBe([])
        // The correction exists: no deadline alert on it.
        ->and(DB::table('fakturoid_refunds')->first())->toMatchObject(['status' => 'corrected', 'review_code' => ReviewRequired::CORRECTION_TOTAL_MISMATCH]);

    $this->s['reviews']->resolve($review->id, 'admin', 'the total is right');
    $woken = ($this->refund)();
    $replay = ($this->refund)();

    expect($woken->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($woken->receipt['refund_payment_id'])->toBe(($this->corrections)()[0]['payments'][0]['id'])
        ->and($replay->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->writes('accounts/*/invoices/*/payments.json'))->toHaveCount(1)
        ->and(($this->corrections)()[0]['payments'])->toHaveCount(1)
        ->and(($this->reviews)())->toBe([]);
});

it('pays nothing back on a correction whose total review was dismissed', function () {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');
    $this->fake->clearJournal();

    ($this->refund)();
    $this->s['reviews']->dismiss(($this->reviews)(ReviewRequired::CORRECTION_TOTAL_MISMATCH)[0]->id, 'admin', 'handled by hand');
    $woken = ($this->refund)();

    expect($woken->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($woken->receipt)->toMatchArray(['refund_payment' => 'review_dismissed'])
        ->and($this->fake->writes('accounts/*/invoices/*/payments.json'))->toBe([])
        ->and(($this->reviews)())->toBe([]);
});

it('pays back on a correction whose total is decided as accept_total, and nothing on one decided as no_refund_payment', function (string $action) {
    ($this->paid)();
    $this->fake->advance(3600);
    $this->fake->switch('correction_ignores_price_mode');
    $this->fake->clearJournal();

    $parked = ($this->refund)();
    $item = ($this->reviews)(ReviewRequired::CORRECTION_TOTAL_MISMATCH)[0];
    $offered = fakturoidActions($this)->decisions($item);
    fakturoidActions($this)->decide($item->id, $action, 'manager:3', '', false);
    $woken = ($this->refund)();

    expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($offered)->toBe(['accept_total', 'no_refund_payment'])
        ->and($woken->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->s['reviews']->find($item->id)->reason)->toBeNull()
        ->and($this->fake->writes('accounts/*/invoices/*/payments.json'))->toHaveCount($action === 'accept_total' ? 1 : 0)
        ->and($woken->receipt)->toMatchArray($action === 'accept_total' ? ['refund_payment_id' => ($this->corrections)()[0]['payments'][0]['id']] : ['refund_payment' => 'review_dismissed']);
})->with(['accept_total', 'no_refund_payment']);

it('finishes the record of a correction that stopped between its reference and K44', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    ($this->unpaid)();
    $armed = true;
    DB::listen(function ($query) use (&$armed) {
        if ($armed && preg_match('~^\s*insert\s+(or\s+ignore\s+)?into\s+\W?afina_documents\W~i', $query->sql) === 1) {
            $armed = false;

            throw new \RuntimeException('crash after the reference');
        }
    });

    $crashed = ($this->cancelled)();
    $correction = ($this->corrections)()[0];
    $before = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $correction['id']);
    $resumed = ($this->cancelled)();
    $document = $this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $correction['id']);

    expect($crashed->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($before)->toBeNull()
        ->and($resumed->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'corrected', 'correction_id' => $correction['id'], 'document_id' => $document?->id])
        ->and($document?->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('leaves a paid invoice and its paid proforma to the refund when the order is cancelled', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]], 'advance' => ['scenario' => 'final_on_payment']]);
    ($this->bankPaid)();

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['skipped' => 'paid'])
        ->and($outcome->receipt['cancellation']['proforma'])->toMatchArray(['skipped' => 'paid'])
        ->and(($this->reviews)(ReviewRequired::CANCEL_WITH_PAYMENTS))->toBe([]);
});

it('closes the proforma\'s hold once the package cancels it with its order', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [9]]]);
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $hold = $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::PROFORMA_ORDER_CHANGED, 'order:shop:1001', ['fields' => ['total']]);

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['proforma'])->toMatchArray(['hold_closed' => $hold->id])
        ->and($this->s['reviews']->find($hold->id)->isOpen())->toBeFalse();
});

it('corrects a full refund of an invoice at several rates by taking back its lines', function () {
    ($this->paid)(['total' => 23300, 'lines' => [fakturoidLine(), fakturoidLine(['lineKey' => 'l2', 'sku' => 'BOOK', 'name' => 'Book', 'taxRate' => '12', 'unit' => 10000])]]);
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 23300]);
    $correction = ($this->corrections)()[0];

    expect($outcome->receipt)->toHaveKey('refund_payment_id')
        ->and($correction['total'])->toBe(-233.0)
        ->and(array_map(fn (array $l) => [$l['name'], $l['quantity'], $l['vat_rate']], $correction['lines']))->toBe([['Water filter', -1.0, 21.0], ['Book', -1.0, 12.0]]);
});

it('issues a non-VAT payer\'s partial refund as a correction where Fakturoid takes one', function () {
    ($this->setUp)([], false);
    $this->fake->switch('correction_non_vat_payer');
    ($this->paid)(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    $this->fake->advance(3600);

    $outcome = ($this->refund)(['amount' => 4000]);

    expect($outcome->receipt)->toHaveKey('correction_id')
        ->and(($this->corrections)()[0]['total'])->toBe(-40.0)
        ->and(($this->invoice)()['status'])->toBe('paid')
        ->and(($this->reviews)())->toBe([]);
});

it('keeps the original supply date on a Slovak corrective invoice and dates it by its issue', function () {
    $this->fake->updateAccount(FakeFakturoid::SK_ACCOUNT, ['vat_mode' => 'vat_payer']);
    // The Czech account of the suite would make the routing ambiguous.
    $this->s['repo']->transitionStatus($this->s['connection']->id(), 'disabled');
    ($this->setUp)([], true, FakeFakturoid::SK_ACCOUNT);
    $order = $this->s['orders']->put(fakturoidOrder(['currency' => 'EUR', 'total' => 12300, 'lines' => [fakturoidLine(['currency' => 'EUR', 'taxRate' => '23'])]]));
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12300, 'currency' => 'EUR']));
    fakturoidFreeze($this->fake, '2026-12-20T10:00:00Z');

    $outcome = ($this->refund)(['amount' => 2460, 'currency' => 'EUR', 'refundedAt' => '2026-12-20T09:00:00.000Z']);
    $correction = array_values(array_filter($this->fake->records('invoices', FakeFakturoid::SK_ACCOUNT), static fn (array $i) => $i['document_type'] === 'correction'))[0];

    expect($outcome->receipt)->toHaveKey('correction_id')
        ->and($correction)->toMatchArray(['taxable_fulfillment_due' => '2026-12-08', 'issued_on' => '2026-12-20', 'note' => 'Refund of a payment'])
        ->and(DB::table('fakturoid_refunds')->value('due_on'))->toBe('2027-01-15');
});

it('alerts on a business refund whose correction is due, then overdue, and closes the alert once corrected', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    $parked = ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    fakturoidFreeze($this->fake, '2026-12-21T10:00:00Z');
    $due = $this->s['refundDeadlines']->run();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $overdue = $this->s['refundDeadlines']->run();
    $again = $this->s['refundDeadlines']->run();
    $this->s['exporter']->export($this->s['connection'], $this->s['orders']->get('1001'), $this->s['client'], InvoiceExporter::MANUAL);
    $corrected = ($this->refund)(['refundedAt' => '2026-12-24T11:00:00.000Z']);

    expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($row)->toMatchObject(['status' => 'pending', 'due_on' => '2026-12-23', 'refunded_on' => '2026-12-08'])
        ->and($due)->toMatchArray(['due' => 1, 'overdue' => 0])
        ->and($overdue)->toMatchArray(['due' => 0, 'overdue' => 1])
        ->and($again)->toMatchArray(['due' => 0, 'overdue' => 0])
        ->and($corrected->receipt)->toHaveKey('correction_id')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::DUE))->toBe([])
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::OVERDUE))->toBe([])
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('corrected');
});

it('raises the refund deadline alerts on the hourly fakturoid:advances run', function () {
    ($this->order)(['customer' => fakturoidCustomer(['companyId' => '27074358'])]);
    ($this->refund)();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $advances = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);

    [$code, $out] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\AdvancesCommand(), [], $advances, $this->s['refundDeadlines']);

    expect($code)->toBe(0)
        ->and($out)->toContain('Refunds: 0 due alert(s), 1 overdue alert(s), 0 alert(s) closed.')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::OVERDUE))->toHaveCount(1);
});

it('raises no deadline alert for a consumer\'s refund unless asked, nor for a non-VAT payer', function () {
    ($this->order)();
    ($this->refund)();
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $consumer = $this->s['refundDeadlines']->run();
    ($this->setUp)(['advance' => ['deadline_alerts' => 'all']]);
    $all = $this->s['refundDeadlines']->run();

    expect($consumer)->toMatchArray(['due' => 0, 'overdue' => 0])
        ->and($all)->toMatchArray(['overdue' => 1])
        ->and(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::dueOn($this->s['repo']->get($this->s['connection']->id()), '2026-12-08'))->toBe('2026-12-23');
});

it('keeps watching a refund under review until its review item is closed, not while it is missing or closed for an earlier refund', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    $key = "order:{$row->order_source}:{$row->order_local_id}";
    $old = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, $key);
    $this->s['reviews']->resolve($old->id, 'admin', 'an earlier refund');
    DB::table(\Elcreator\aFinaFakturoid\Review\ReviewQueue::TABLE)->where('id', $old->id)->update(['updated_at' => '2026-01-01 00:00:00']);
    // The process stopped between marking the row for review and raising its item.
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE]);
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');

    $missing = $this->s['refundDeadlines']->run();
    $status = DB::table('fakturoid_refunds')->value('status');
    $item = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, $key);
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['review_id' => $item->id]);
    $open = $this->s['refundDeadlines']->run();
    $this->s['reviews']->resolve($item->id, 'admin', 'corrected by hand');
    $closed = $this->s['refundDeadlines']->run();

    expect($missing)->toMatchArray(['overdue' => 1, 'closed' => 0])
        ->and($status)->toBe('review')
        ->and($open)->toMatchArray(['overdue' => 0, 'closed' => 0])
        ->and($closed)->toMatchArray(['closed' => 1])
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('resolved')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::OVERDUE))->toBe([]);
});

it('lets a person list and resolve a refund under review that has no linked item, closing its alerts', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE]);
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');
    $this->s['refundDeadlines']->run();
    $advances = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\AdvancesCommand(), $input, $advances, $this->s['refundDeadlines']);

    $alerts = ($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::OVERDUE);
    [$listed, $list] = $command(['--unlinked-refunds' => true]);
    [$noReason] = $command(['--resolve-refund' => (string) $row->id]);
    [$resolved] = $command(['--resolve-refund' => (string) $row->id, '--reason' => 'corrected by hand']);
    [$again] = $command(['--resolve-refund' => (string) $row->id, '--reason' => 'twice']);

    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]->details['action'])->toContain('--resolve-refund=' . $row->id)
        ->and($listed)->toBe(0)
        ->and($list)->toContain("Refund row {$row->id} ")->toContain('REFUND_ON_ADVANCE')
        ->and($noReason)->toBe(1)
        ->and($resolved)->toBe(0)
        ->and($again)->toBe(1)
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('resolved')
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::OVERDUE))->toBe([]);
});

it('keeps who resolved an unlinked refund under review, when and why, though it had no open alert', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE]);
    fakturoidFreeze($this->fake, '2026-12-09T10:00:00Z');

    $error = $this->s['refundDeadlines']->resolveUnlinked((int) $row->id, 'corrected by hand in Fakturoid', 'console');
    $after = DB::table('fakturoid_refunds')->first();

    expect($error)->toBeNull()
        ->and(($this->reviews)(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::DUE))->toBe([])
        ->and($after->status)->toBe('resolved')
        ->and($after->resolution_reason)->toBe('corrected by hand in Fakturoid')
        ->and($after->resolved_by)->toBe('console')
        ->and(substr((string) $after->resolved_at, 0, 19))->toBe('2026-12-09 10:00:00');
});

it('lists with an unlinked refund under review the order\'s items it may belong to, without linking any', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    $key = "order:{$row->order_source}:{$row->order_local_id}";
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE, 'created_at' => '2026-12-08 10:00:00']);
    $at = fn (int $id, string $time) => DB::table(\Elcreator\aFinaFakturoid\Review\ReviewQueue::TABLE)->where('id', $id)->update(['created_at' => $time, 'created_ts' => null]);
    $before = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, $key);
    $at($before->id, '2026-12-08 09:59:59');
    $this->s['reviews']->resolve($before->id, 'admin', 'an earlier refund');
    $same = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, $key);
    $at($same->id, '2026-12-08 10:00:00');
    $this->s['reviews']->resolve($same->id, 'admin', 'same second');
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_EXCEEDS_INVOICE, $key);
    $advances = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);

    [$code, $list] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\AdvancesCommand(), ['--unlinked-refunds' => true], $advances, $this->s['refundDeadlines']);

    expect($code)->toBe(0)
        ->and($list)->toContain("raised since (any may be another refund's): {$same->id}.")
        ->and($list)->not->toContain((string) $other->id . '.')
        ->and(DB::table('fakturoid_refunds')->value('review_id'))->toBeNull();
});

it('copies who closed a refund\'s review item, when and why onto the row it resolves', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    $item = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, "fakturoid_refund:{$row->id}");
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE, 'review_id' => $item->id]);
    $this->s['reviews']->resolve($item->id, 'admin-7', 'corrected the advance by hand');
    DB::table(\Elcreator\aFinaFakturoid\Review\ReviewQueue::TABLE)->where('id', $item->id)->update(['updated_at' => '2026-12-10 08:30:00']);
    fakturoidFreeze($this->fake, '2026-12-11T10:00:00Z');

    $this->s['refundDeadlines']->run();
    $after = DB::table('fakturoid_refunds')->first();

    expect($after->status)->toBe('resolved')
        ->and($after->resolved_by)->toBe('admin-7')
        ->and($after->resolution_reason)->toBe('corrected the advance by hand')
        ->and(substr((string) $after->resolved_at, 0, 19))->toBe('2026-12-10 08:30:00');
});

it('keeps the close time of a refund\'s review item in UTC when the app runs in another zone', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    $item = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, "fakturoid_refund:{$row->id}");
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE, 'review_id' => $item->id]);
    $this->s['reviews']->resolve($item->id, 'admin-7', 'corrected');
    // Written by Carbon::now() in Prague time (UTC+1 in December), before the rows kept seconds and a zone.
    DB::table(\Elcreator\aFinaFakturoid\Review\ReviewQueue::TABLE)->where('id', $item->id)
        ->update(['updated_at' => '2026-12-10 09:30:00', 'updated_ts' => null, 'day_zone' => null, 'day_zone_from' => null]);
    fakturoidFreeze($this->fake, '2026-12-11T10:00:00Z');
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Prague');

    try {
        $this->s['refundDeadlines']->run();
    } finally {
        date_default_timezone_set($zone);
    }

    expect(substr((string) DB::table('fakturoid_refunds')->value('resolved_at'), 0, 19))->toBe('2026-12-10 08:30:00');
});

it('resolves a refund under review once: a second person is refused and the first one\'s reason stays', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE]);
    fakturoidFreeze($this->fake, '2026-12-09T10:00:00Z');
    $log = new \Elcreator\aFinaFakturoid\Refunds\RefundLog();
    $advances = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $command = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\AdvancesCommand(), $input, $advances, $this->s['refundDeadlines']);

    // Two people who both read the row while it was still open: only the first update lands.
    $first = $log->resolve((int) $row->id, null, 'corrected by hand', 'alice', new DateTimeImmutable('2026-12-09 10:00:00 UTC'));
    $second = $log->resolve((int) $row->id, null, 'twice', 'bob', new DateTimeImmutable('2026-12-09 10:00:01 UTC'));
    // A linked item's pass does not take it over either.
    $linkedPass = $log->resolve((int) $row->id, 99, 'the item was closed', 'admin', new DateTimeImmutable('2026-12-09 10:00:02 UTC'));
    $refused = $this->s['refundDeadlines']->resolveUnlinked((int) $row->id, 'third', 'console');
    [$code, $out] = $command(['--resolve-refund' => (string) $row->id, '--reason' => 'fourth']);
    $after = DB::table('fakturoid_refunds')->first();

    expect([$first, $second, $linkedPass])->toBe([true, false, false])
        ->and($refused)->toBe('already_resolved')
        ->and($code)->toBe(1)
        ->and($out)->toContain('already resolved by alice')->toContain('corrected by hand')
        ->and($after->resolution_reason)->toBe('corrected by hand')
        ->and($after->resolved_by)->toBe('alice')
        ->and(substr((string) $after->resolved_at, 0, 19))->toBe('2026-12-09 10:00:00');
});

it('keeps watching a refund under review whose own item is not raised, though an earlier refund\'s item was closed after the row', function () {
    ($this->order)(['customer' => fakturoidCustomer(['company' => 'Firma s.r.o.', 'companyId' => '27074358'])]);
    ($this->refund)(['refundedAt' => '2026-12-08T09:00:00.000Z']);
    $row = DB::table('fakturoid_refunds')->first();
    $old = $this->s['reviews']->raise($this->s['connection']->id(), 'test', ReviewRequired::REFUND_ON_ADVANCE, "order:{$row->order_source}:{$row->order_local_id}");
    // The earlier refund's item is closed in the same second as (or after) this row was made; this row's item never got raised.
    $this->s['reviews']->resolve($old->id, 'admin', 'an earlier refund');
    DB::table('fakturoid_refunds')->where('id', $row->id)->update(['status' => 'review', 'review_code' => ReviewRequired::REFUND_ON_ADVANCE]);
    fakturoidFreeze($this->fake, '2026-12-24T10:00:00Z');

    expect($this->s['refundDeadlines']->run())->toMatchArray(['overdue' => 1, 'closed' => 0])
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('review');
});

// ---- A bank transfer sent back by hand (until KR-17) ----------------------------------------------------------

it('corrects the follow-up invoice of a bank transfer sent back by hand and raises REFUND_NOT_IN_SHOP', function () {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->bankPaid)();
    $followup = ($this->invoice)();

    [$missing] = ($this->command)(['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08']);
    [$zero] = ($this->command)(['order' => '1001', '--amount' => '0', '--refunded-on' => '2026-12-08', '--reason' => 'x']);
    [$code, $out] = ($this->command)(['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank']);
    [$again] = ($this->command)(['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank']);

    expect($followup)->toMatchArray(['document_type' => 'invoice', 'status' => 'paid'])
        ->and($missing)->toBe(1)
        ->and($zero)->toBe(1)
        ->and($code)->toBe(0)
        ->and($out)->toContain('Issued Fakturoid correction')
        ->and($again)->toBe(0)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0])->toMatchArray(['correction_id' => $followup['id'], 'total' => -24.2, 'taxable_fulfillment_due' => '2026-12-08', 'status' => 'paid',
            'note' => 'sent back by bank'])
        ->and(($this->reviews)(ReviewRequired::REFUND_NOT_IN_SHOP))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::REFUND_NOT_IN_SHOP)[0]->details)->toMatchArray(['reason' => 'sent back by bank'])
        ->and(($this->reviews)(ReviewRequired::REFUND_NOT_IN_SHOP)[0]->subjectKey)->toBe('fakturoid_refund:' . DB::table('fakturoid_refunds')->value('id'))
        ->and(DB::table('fakturoid_refunds')->first())->toMatchObject(['manual' => 1, 'reason' => 'sent back by bank', 'status' => 'corrected'])
        ->and($this->s['references']->find($this->s['orderRefs']->query($this->s['connection'], fakturoidOrder(), OrderReferences::ROLE_CORRECTION))->metadata['correction'])
        ->toMatchArray(['reason' => 'sent back by bank']);
});

it('leaves the refund payment of a bank transfer sent back by hand to a re-run once the correction\'s total is resolved', function () {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->bankPaid)();
    $this->fake->switch('correction_ignores_price_mode');
    $input = ['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank'];

    [$code, $out] = ($this->command)($input);
    $unpaid = ($this->corrections)()[0]['payments'];
    $this->s['reviews']->resolve(($this->reviews)(ReviewRequired::CORRECTION_TOTAL_MISMATCH)[0]->id, 'admin', 'the total is right');
    [$rerun] = ($this->command)($input);
    [$again] = ($this->command)($input);

    expect($code)->toBe(0)
        ->and($out)->toContain('run this command again')
        ->and($unpaid)->toBe([])
        ->and($rerun)->toBe(0)
        ->and($again)->toBe(0)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0]['payments'])->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::CORRECTION_TOTAL_MISMATCH))->toBe([]);
});

it('asks a person about a bank transfer sent back under the tax_document scenario, without REFUND_NOT_IN_SHOP', function () {
    ($this->setUp)(['advance' => ['scenario' => 'tax_document']]);
    ($this->bankPaid)();

    [$code, $out] = ($this->command)(['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank']);

    expect($code)->toBe(1)
        ->and($out)->toContain(ReviewRequired::REFUND_ON_ADVANCE)
        ->and(($this->reviews)(ReviewRequired::REFUND_ON_ADVANCE))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::REFUND_NOT_IN_SHOP))->toBe([])
        ->and(($this->corrections)())->toBe([]);
});

it('refuses a refund by hand of an order paid by a gateway', function () {
    ($this->paid)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, '0192a4f0-7c1e-7d3a-9b1e-00000000card', 'card')];

    [$code, $out] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\RefundCommand(), ['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'x'],
        $this->s['reader'], $this->s['connections'], $this->s['orderRefs'], $this->s['clients'], $this->s['refunds'], $this->s['reviews'], $this->s['settings']);

    expect($code)->toBe(1)
        ->and(($this->corrections)())->toBe([]);
});

it('caps a refund by hand of a bank and gateway order at what the bank payments have left to refund', function () {
    ($this->paid)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(6000, '0192a4f0-7c1e-7d3a-9b1e-00000000bank', 'fakturoid', 'CZK', '1001', 1000),
        fakturoidFinancePayment(6100, '0192a4f0-7c1e-7d3a-9b1e-00000000card', 'card')];
    $input = fn (string $amount) => ['order' => '1001', '--amount' => $amount, '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank'];

    [$over, $out] = ($this->command)($input('50.01'));
    $rows = DB::table('fakturoid_refunds')->count();
    [$code] = ($this->command)($input('30.00'));
    [$again] = ($this->command)($input('30.00'));
    [$more, $moreOut] = ($this->command)($input('20.01'));

    expect($over)->toBe(1)
        ->and($out)->toContain(\Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_EXCEEDS_BANK)
        ->and($rows)->toBe(0)
        ->and($code)->toBe(0)
        ->and($again)->toBe(0)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0]['total'])->toBe(-30.0)
        ->and($more)->toBe(1)
        ->and($moreOut)->toContain(\Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_EXCEEDS_BANK)
        ->and(DB::table('fakturoid_refunds')->count())->toBe(1)
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('error_refund_exceeds_bank'))->toBeTrue()
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('remedy_refund_exceeds_bank'))->toBeTrue();
});

// ACC-07fk-c: the ledger linked a Fakturoid bank payment to a receipt a person recorded in the shop (a cash desk).
it('refunds by hand a bank payment the ledger linked to a cash-desk receipt, up to what the receipt has left', function (string $status, int $code) {
    ($this->paid)();
    $desk = '0192a4f0-7c1e-7d3a-9b1e-00000000desk';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $desk, 'cash_desk', 'CZK', '1001', 2100)];
    DB::table('fakturoid_advances')->insert(['connection_id' => $this->s['connection']->id(), 'environment' => $this->s['connection']->environment(),
        'commerce_source' => FAKTUROID_TEST_SOURCE, 'order_local_id' => '1001', 'proforma_id' => 9001, 'payment_id' => 7001, 'amount_minor' => 12100, 'currency' => 'CZK',
        'received_on' => '2026-12-07', 'due_on' => '2026-12-22', 'status' => 'not_required', 'origin' => 'bank', 'capture_status' => $status, 'capture_ref' => $desk,
        'ledger_movement' => '0192a4f0-7c1e-7d3a-9b1e-0000000000aa', 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);
    $input = fn (string $amount) => ['order' => '1001', '--amount' => $amount, '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank'];

    [$over, $overOut] = ($this->command)($input('100.01'));
    [$refunded, $out] = ($this->command)($input('30.00'));

    expect($over)->toBe(1)
        ->and($overOut)->toContain($status === 'captured' ? \Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_EXCEEDS_BANK : \Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_NOT_BANK)
        ->and($refunded)->toBe($code)
        ->and(($this->corrections)())->toHaveCount($code === 0 ? 1 : 0);
})->with(['captured through the ledger' => ['captured', 0], 'still held' => ['held', 1]]);

it('takes two refunds by hand of the same amount and day with different --ref as two, and the same --ref again as a repeat', function () {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->bankPaid)();
    $input = fn (?string $ref) => ['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank'] + array_filter(['--ref' => $ref]);

    [$first] = ($this->command)($input('TX-1'));
    [$second, $out] = ($this->command)($input('TX-2'));
    [$again] = ($this->command)($input('TX-2'));
    [$long] = ($this->command)($input(str_repeat('x', 65)));
    $rows = DB::table('fakturoid_refunds')->orderBy('id')->get();

    expect($first)->toBe(0)
        ->and($second)->toBe(1)
        ->and($out)->toContain(ReviewRequired::CORRECTION_EXISTS)
        ->and($again)->toBe(1)
        ->and($long)->toBe(1)
        ->and($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchObject(['status' => 'corrected', 'amount_minor' => 2420])
        ->and($rows[1])->toMatchObject(['status' => 'review', 'review_code' => ReviewRequired::CORRECTION_EXISTS, 'amount_minor' => 2420])
        ->and($rows[0]->fact_ref)->not->toBe($rows[1]->fact_ref)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('keeps the fact of a refund by hand without --ref as before, so an earlier one is still a repeat', function () {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->bankPaid)();

    ($this->command)(['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08', '--reason' => 'x', '--ref' => '  ']);
    $order = fakturoidOrder();

    expect(DB::table('fakturoid_refunds')->value('fact_ref'))
        ->toBe('manual-' . substr(hash('sha256', implode('|', [$order->source, $order->localId, 2420, 'CZK', '2026-12-08'])), 0, 24));
});

// ---- Split refund refs (FK10b) -------------------------------------------------------------------------------

function fakturoidHandleRefund(object $t, Refund $refund): array|string
{
    try {
        return $t->s['refunds']->handle($t->s['connection'], $refund, $t->s['client']);
    } catch (ReviewRequired|\Elcreator\aFinaFakturoid\Exceptions\WaitingFor $e) {
        return $e->errorCode;
    }
}

// Orders 1001 and 1002 paid; `$split` is order 1001's part of a refund of orders 1001 and 1003.
function fakturoidTwoPaid(object $t): void
{
    ($t->paid)();
    $t->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $t->s['delivery']->payment($t->s['connection']->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000c2', 'orderId' => '1002', 'factId' => 'pay-1002']));
    $t->fake->advance(3600);
}

function fakturoidSplitRefund(string $fact): Refund
{
    return Refund::fromEvent(fakturoidRefunded(['factId' => $fact, 'amount' => 3000, 'allocations' => [['shop', '1001', 2000], ['shop', '1003', 1000]]]))[0];
}

function fakturoidSingleRefund(string $fact, string $order = '1002'): Refund
{
    return Refund::fromEvent(fakturoidRefunded(['factId' => $fact, 'amount' => 1000, 'orderId' => $order]))[0];
}

it('keys an order of a refund of several orders apart from a single-order fact spelling the same ref', function () {
    fakturoidTwoPaid($this);

    $single = fakturoidHandleRefund($this, fakturoidSingleRefund('rf-z/shop/1001'));
    $split = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-z'));

    expect(fakturoidSplitRefund('rf-z')->factRef)->toBe('rf-z/shop/1001')
        ->and($split['correction_id'])->not->toBe($single['correction_id'])
        ->and(($this->corrections)())->toHaveCount(2)
        ->and(DB::table('fakturoid_refunds')->orderBy('id')->get(['fact_ref', 'split'])->map(fn ($r) => [$r->fact_ref, (bool) $r->split])->all())
        ->toBe([['rf-z/shop/1001', false], ['rf-z/shop/1001', true]]);
});

it('meets an order of a refund of several orders that 0.1.13 corrected under its old ref again instead of correcting it twice', function () {
    fakturoidTwoPaid($this);

    // What 0.1.13 did: order 1001's part keyed `<fact>:<source>:<order>`, as a single-order ref.
    $old = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-old')->legacy());
    $writes = count($this->fake->writes());
    $again = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-old'));

    expect($again['correction_id'])->toBe($old['correction_id'])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(DB::table('fakturoid_refunds')->pluck('fact_ref')->all())->toBe(['rf-old:shop:1001']);
});

it('reviews a refund whose old or own ref another refund holds, touching neither that refund nor Fakturoid', function () {
    fakturoidTwoPaid($this);

    // A single-order fact `rf-x:shop:1001` of order 1002 first: split `rf-x` cannot tell it from its own 0.1.13 row.
    fakturoidHandleRefund($this, fakturoidSingleRefund('rf-x:shop:1001'));
    $writes = count($this->fake->writes());
    $splitAfter = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-x'));
    // Delivered again (another order of the refund was parked): still a review.
    $again = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-x'));
    $own = DB::table('fakturoid_refunds')->where('split', true)->first();

    $items = ($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_REFUND);

    // The delivery parks on the refund's own review item, which a person resolves (both real) or dismisses (a duplicate).
    expect($splitAfter)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW)
        ->and($again)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and([$own->fact_ref, $own->status, $own->review_code])->toBe(['rf-x/shop/1001', 'review', ReviewRequired::POSSIBLE_DUPLICATE_REFUND])
        ->and($items)->toHaveCount(1)
        ->and([$items[0]->id, $items[0]->subjectKey, $items[0]->details['on_resolve']])->toBe([(int) $own->review_id, 'fakturoid_refund:' . $own->id, 'correct'])
        ->and(DB::table('fakturoid_refunds')->where('fact_ref', 'rf-x:shop:1001')->value('status'))->toBe('corrected');
});

it('follows a person who closed a split refund\'s duplicate review: a replay sends nothing and raises nothing again', function () {
    fakturoidTwoPaid($this);

    fakturoidHandleRefund($this, fakturoidSingleRefund('rf-r:shop:1001'));
    fakturoidHandleRefund($this, fakturoidSplitRefund('rf-r'));
    $own = DB::table('fakturoid_refunds')->where('split', true)->first();
    $this->s['reviews']->resolve((int) $own->review_id, 'admin', 'corrected by hand');
    $writes = count($this->fake->writes());
    $closed = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-r'));
    $this->s['refundDeadlines']->run();
    $resolved = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-r'));
    $after = DB::table('fakturoid_refunds')->where('split', true)->first();

    expect($closed)->toMatchArray(['skipped' => 'duplicate_resolved', 'review_id' => (int) $own->review_id])
        ->and($resolved)->toMatchArray(['skipped' => 'duplicate_resolved'])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and([$after->status, (int) $after->review_id])->toBe(['resolved', (int) $own->review_id])
        ->and(($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_REFUND))->toBe([]);
});

it('never lets a single-order fact `<fact>:<source>:<order>` take the row 0.1.13 kept for that order of a split refund', function () {
    fakturoidTwoPaid($this);

    fakturoidHandleRefund($this, fakturoidSplitRefund('rf-y')->legacy());
    $writes = count($this->fake->writes());
    $taken = fakturoidHandleRefund($this, fakturoidSingleRefund('rf-y:shop:1001'));

    expect($taken)->toBe(ReviewRequired::POSSIBLE_DUPLICATE_REFUND)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(DB::table('fakturoid_refunds')->get(['fact_ref', 'order_local_id', 'status'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['fact_ref' => 'rf-y:shop:1001', 'order_local_id' => '1001', 'status' => 'corrected']]);
});

it('keeps correcting a split refund under its own ref when a single-order fact spells its old one only later', function () {
    fakturoidTwoPaid($this);

    $first = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-w'));
    fakturoidHandleRefund($this, fakturoidSingleRefund('rf-w:shop:1001'));
    $writes = count($this->fake->writes());
    $later = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-w'));

    expect($later['correction_id'])->toBe($first['correction_id'])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->corrections)())->toHaveCount(2);
});

it('tells refunds apart by their whole refund id, not its first 64 characters', function () {
    fakturoidTwoPaid($this);
    $fact = str_repeat('r', 64);

    // A single-order refund of order 1001 for the same amount whose refund id only adds `:shop:1001`.
    fakturoidHandleRefund($this, Refund::fromEvent(fakturoidRefunded(['factId' => $fact . ':shop:1001', 'refundId' => $fact . ':shop:1001', 'amount' => 2000, 'orderId' => '1001']))[0]);
    $writes = count($this->fake->writes());
    $split = fakturoidHandleRefund($this, Refund::fromEvent(fakturoidRefunded(['factId' => $fact, 'refundId' => $fact, 'amount' => 3000,
        'allocations' => [['shop', '1001', 2000], ['shop', '1003', 1000]]]))[0]);

    expect($split)->toBe(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::AWAITING_REVIEW)
        ->and(($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_REFUND))->toHaveCount(1)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(DB::table('fakturoid_refunds')->where('split', false)->value('refund_id'))->toBe(hash('sha256', $fact . ':shop:1001'));
});

it('keeps the whole refund id for comparing, hashing it before any truncation', function () {
    $a = Refund::fromEvent(fakturoidRefunded(['factId' => 'f1', 'refundId' => str_repeat('r', 191) . 'A', 'orderId' => '1001']))[0];
    $b = Refund::fromEvent(fakturoidRefunded(['factId' => 'f1', 'refundId' => str_repeat('r', 191) . 'B', 'orderId' => '1001']))[0];
    $row = (object) ['order_source' => $a->commerceSource, 'order_local_id' => $a->orderLocalId, 'refund_id' => RefundLog::refundId($a->refundId),
        'amount_minor' => $a->money->amount_minor, 'currency' => $a->money->currency];

    expect(RefundLog::holds($row, $a))->toBeTrue()
        ->and(RefundLog::holds($row, $b))->toBeFalse();
});

// ---- Closing a duplicate refund's review (FK11) --------------------------------------------------------------

/** Order 1001's part of split refund `rf-d` meets the row of single-order fact `rf-d:shop:1001` (order 1002): its own review. */
function fakturoidDuplicateRefund(object $t): object
{
    fakturoidTwoPaid($t);
    fakturoidHandleRefund($t, fakturoidSingleRefund('rf-d:shop:1001'));
    fakturoidHandleRefund($t, fakturoidSplitRefund('rf-d'));

    return DB::table('fakturoid_refunds')->where('split', true)->first();
}

function fakturoidActions(object $t): \Elcreator\aFinaFakturoid\Review\ReviewActions
{
    return new \Elcreator\aFinaFakturoid\Review\ReviewActions($t->s['reviews'], $t->s['refundLog'], $t->s['allocations'], $t->s['adoptions']);
}

it('parks a delivered split refund on its duplicate review and corrects it once the review is resolved as both real', function () {
    fakturoidTwoPaid($this);
    $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded(['factId' => 'rf-p:shop:1001', 'amount' => 1000, 'orderId' => '1002']));
    $split = fakturoidRefunded(['factId' => 'rf-p', 'amount' => 3000, 'allocations' => [['shop', '1001', 2000], ['shop', '1003', 1000]]]);

    $parked = $this->s['delivery']->refund($this->s['connection']->id(), $split);
    $own = DB::table('fakturoid_refunds')->where('split', true)->first();
    fakturoidActions($this)->resolve((int) $own->review_id, 'manager:7', 'two refunds');
    $woken = $this->s['delivery']->refund($this->s['connection']->id(), $split);

    expect($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($parked->wakeAt)->toBeNull()
        ->and(array_map(fn ($s) => $s->key(), $parked->wakeOn))->toContain(\Elcreator\aFina\Delivery\Subject::of(\Elcreator\aFinaFakturoid\Review\ReviewQueue::subject((int) $own->review_id))->key())
        ->and(($this->corrections)())->toHaveCount(2)
        ->and(DB::table('fakturoid_refunds')->where('split', true)->value('status'))->toBe('corrected')
        ->and(($this->corrections)()[1]['custom_id'])->toEndWith(':correction-allocation:rf-p/shop/1001')
        ->and($woken->kind)->not->toBe(DeliveryOutcome::PERMANENT);
});

it('parks a split refund due at once through the worker when its duplicate review is closed before the delivery parks', function (string $close) {
    fakturoidTwoPaid($this);
    $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded(['factId' => 'rf-q:shop:1001', 'amount' => 1000, 'orderId' => '1002']));
    // Order 1001's review is raised first; an operator closes it while order 1003 is still being handled.
    [$closed, $busy] = [null, false];
    DB::listen(function () use (&$closed, &$busy, $close) {
        if ($closed !== null || $busy || DB::transactionLevel() > 0) {
            return;
        }

        $busy = true;
        $own = DB::table('fakturoid_refunds')->where('split', true)->where('order_local_id', '1001')->where('status', 'review')->first();

        if ($own !== null && DB::table('fakturoid_refunds')->where('order_local_id', '1003')->exists()) {
            $closed = fakturoidActions($this)->{$close}((int) $own->review_id, 'manager:7', 'decided');
        }

        $busy = false;
    });
    $config = \Illuminate\Container\Container::getInstance()['config'];
    (new \Elcreator\aFinaFakturoid\Delivery\Consumers($this->s['settings'], fn () => $this->s['delivery']))->register($this->s['subscriptions'], $config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $this->s['publisher']->publish(fakturoidRefunded(['factId' => 'rf-q', 'amount' => 3000, 'fees' => [], 'allocations' => [['shop', '1001', 2000], ['shop', '1003', 1000]]]));
    $delivery = fn () => DB::table('afina_deliveries')->where('consumer_id', \Elcreator\aFinaFakturoid\Delivery\RefundsSubscriber::consumerId($this->s['connection']->id()))->first();

    $worker();
    $parked = $delivery();
    $before = count(($this->corrections)());
    // No time passes: only a park due at once runs again.
    $worker();
    $woken = $delivery();

    expect($closed)->not->toBeNull()
        ->and($parked->status)->toBe('parked')
        ->and(\Carbon\Carbon::parse($parked->next_at)->lessThanOrEqualTo(\Carbon\Carbon::now()))->toBeTrue()
        ->and($woken->status)->toBe('succeeded')
        ->and(count(($this->corrections)()))->toBe($before + ($close === 'resolve' ? 1 : 0))
        ->and(DB::table('fakturoid_refunds')->where('split', true)->where('order_local_id', '1001')->value('status'))->toBe($close === 'resolve' ? 'corrected' : 'review')
        ->and(($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_REFUND))->toBe([]);
})->with(['resolve', 'dismiss']);

it('corrects a refund resolved as both real under its own key, once, and keeps the person\'s name and reason', function () {
    $own = fakturoidDuplicateRefund($this);
    $before = count(($this->corrections)());

    $item = fakturoidActions($this)->resolve((int) $own->review_id, 'manager:7', 'two real refunds');
    $marked = DB::table('fakturoid_refunds')->where('id', $own->id)->first();
    // The hourly run between the close and the delivery's wake must not take the refund for resolved.
    $this->s['refundDeadlines']->run();
    $first = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $writes = count($this->fake->writes());
    $again = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $after = DB::table('fakturoid_refunds')->where('id', $own->id)->first();

    expect([$item->status, $item->resolvedBy, $item->reason])->toBe(['resolved', 'manager:7', 'two real refunds'])
        ->and([$marked->status, $marked->decision])->toBe(['pending', 'both_real'])
        ->and($first['correction_id'])->toBeInt()
        ->and($again['correction_id'])->toBe($first['correction_id'])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->corrections)())->toHaveCount($before + 1)
        ->and(($this->corrections)()[$before]['custom_id'])->toEndWith(':correction-allocation:rf-d/shop/1001')
        ->and([$after->status, $after->decision, (int) $after->correction_id])->toBe(['corrected', 'both_real', $first['correction_id']])
        ->and(($this->reviews)())->toBe([]);
});

it('corrects a refund whose duplicate review is resolved as both real after the delivery read its row', function () {
    $own = fakturoidDuplicateRefund($this);
    $before = count(($this->corrections)());
    $inserted = $raced = false;

    // The person resolves the review between track()'s read of the row and the delivery's look at the review.
    DB::listen(function ($query) use (&$inserted, &$raced, $own) {
        if ($raced || !str_contains($query->sql, 'fakturoid_refunds')) {
            return;
        }
        if (str_starts_with(strtolower(ltrim($query->sql)), 'insert')) {
            $inserted = true;
        } elseif ($inserted && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $raced = true;
            fakturoidActions($this)->resolve((int) $own->review_id, 'manager:7', 'two real refunds');
        }
    });

    $receipt = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $row = DB::table('fakturoid_refunds')->where('id', $own->id)->first();

    expect($raced)->toBeTrue()
        ->and($receipt['correction_id'] ?? null)->toBeInt()
        ->and(($this->corrections)())->toHaveCount($before + 1)
        ->and([$row->status, $row->decision])->toBe(['corrected', 'both_real']);
});

it('issues no second correction when an order resolved as both real was corrected meanwhile: CORRECTION_EXISTS instead', function () {
    $own = fakturoidDuplicateRefund($this);
    // Order 1001 corrected by another refund (or a person) before the decision.
    fakturoidHandleRefund($this, fakturoidSingleRefund('rf-other', '1001'));
    $count = count(($this->corrections)());

    fakturoidActions($this)->resolve((int) $own->review_id, 'console', 'both real');
    $first = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $writes = count($this->fake->writes());
    $again = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $row = DB::table('fakturoid_refunds')->where('id', $own->id)->first();

    expect($first)->toBe(ReviewRequired::CORRECTION_EXISTS)
        ->and($again)->toBe(ReviewRequired::CORRECTION_EXISTS)
        ->and(count(($this->corrections)()))->toBe($count)
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and([$row->status, $row->review_code])->toBe(['review', ReviewRequired::CORRECTION_EXISTS])
        ->and(($this->reviews)(ReviewRequired::CORRECTION_EXISTS))->toHaveCount(1);
});

it('dismisses a duplicate refund\'s review as a duplicate: nothing is corrected and the refund takes the person\'s reason', function () {
    $own = fakturoidDuplicateRefund($this);
    $before = count(($this->corrections)());

    fakturoidActions($this)->dismiss((int) $own->review_id, 'manager:7', 'the same refund twice');
    $replay = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $this->s['refundDeadlines']->run();
    $row = DB::table('fakturoid_refunds')->where('id', $own->id)->first();

    expect($replay)->toMatchArray(['skipped' => 'duplicate_resolved'])
        ->and(count(($this->corrections)()))->toBe($before)
        ->and([$row->status, $row->decision, $row->resolved_by, $row->resolution_reason])->toBe(['resolved', null, 'manager:7', 'the same refund twice']);
});

it('closes a duplicate refund\'s review from aFina\'s Reviews tab exactly as from the console', function (string $via) {
    $own = fakturoidDuplicateRefund($this);
    $source = new \Elcreator\aFinaFakturoid\Review\FakturoidReviewSource(fn () => $this->s['reviews'], fn () => fakturoidActions($this));

    if ($via === 'tab') {
        $source->resolve((string) $own->review_id, 'console', 'both real');
    } else {
        [$code] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), ['--resolve' => (string) $own->review_id, '--both-real' => true, '--reason' => 'both real'],
            $this->s['reviews'], fakturoidActions($this));
        expect($code)->toBe(0);
    }

    $item = $this->s['reviews']->find((int) $own->review_id);
    $row = DB::table('fakturoid_refunds')->where('id', $own->id)->first();
    $receipt = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));

    expect([$item->status, $item->resolvedBy, $item->reason, $row->status, $row->decision])->toBe(['resolved', 'console', 'both real', 'pending', 'both_real'])
        ->and($receipt['correction_id'])->toBeInt();
})->with(['tab', 'console']);

it('refuses to resolve a duplicate review as both real when the refund has no correction key of its own', function () {
    fakturoidTwoPaid($this);
    // The reverse: single-order fact `rf-y:shop:1001` meets the row 0.1.13 kept for split refund `rf-y`; its review is on the order.
    fakturoidHandleRefund($this, fakturoidSplitRefund('rf-y')->legacy());
    try {
        fakturoidHandleRefund($this, fakturoidSingleRefund('rf-y:shop:1001'));
    } catch (\Throwable) {
    }
    $e = new ReviewRequired(ReviewRequired::POSSIBLE_DUPLICATE_REFUND, 'x', 'order:shop:1001', ['fact_ref' => 'rf-y:shop:1001']);
    $item = $this->s['reviews']->raiseFor($e, $this->s['connection']);
    $writes = count($this->fake->writes());

    expect(fn () => fakturoidActions($this)->resolve($item->id, 'manager:7', 'both real'))->toThrow(\Elcreator\aFina\Review\ReviewException::class, 'dismiss')
        ->and($this->s['reviews']->find($item->id)->isOpen())->toBeTrue()
        ->and(count($this->fake->writes()))->toBe($writes);

    fakturoidActions($this)->dismiss($item->id, 'manager:7', 'corrected by hand');
    expect($this->s['reviews']->find($item->id)->status)->toBe('dismissed');
});

it('takes an explicit --both-real in the console and refuses closed items and empty reasons', function () {
    $own = fakturoidDuplicateRefund($this);
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), $input, $this->s['reviews'], fakturoidActions($this));
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'live', 'PDF_NOT_READY', 'order:shop:1002');

    [$noFlag, $noFlagOut] = $run(['--resolve' => (string) $own->review_id, '--reason' => 'x']);
    [$misplaced] = $run(['--resolve' => (string) $other->id, '--both-real' => true, '--reason' => 'x']);
    [$noReason] = $run(['--dismiss' => (string) $other->id]);
    [$list, $listOut] = $run([]);
    [$closed] = $run(['--resolve' => (string) $other->id, '--reason' => 'downloaded']);
    [$twice, $twiceOut] = $run(['--resolve' => (string) $other->id, '--reason' => 'again']);

    expect([$noFlag, $misplaced, $noReason, $list, $closed, $twice])->toBe([1, 1, 1, 0, 0, 1])
        ->and($noFlagOut)->toContain('--decide=' . $own->review_id)
        ->and($listOut)->toContain('POSSIBLE_DUPLICATE_REFUND')->toContain('PDF_NOT_READY')
        ->and($twiceOut)->toContain('not open')
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('status'))->toBe('review')
        ->and($this->s['reviews']->find((int) $own->review_id)->isOpen())->toBeTrue();
});

// ---- A duplicate refund's decisions as review actions (FK12) ------------------------------------------------

function fakturoidSource(object $t): \Elcreator\aFinaFakturoid\Review\FakturoidReviewSource
{
    return new \Elcreator\aFinaFakturoid\Review\FakturoidReviewSource(fn () => $t->s['reviews'], fn () => fakturoidActions($t));
}

it('offers a duplicate refund the package can correct as two decisions that alone close it, both_real with a warning', function () {
    $own = fakturoidDuplicateRefund($this);
    $source = fakturoidSource($this);

    $found = $source->find((string) $own->review_id)->toArray();
    $listed = array_values(array_filter($source->open(1), fn ($i) => $i->id === (string) $own->review_id))[0]->toArray();

    expect($source)->toBeInstanceOf(\Elcreator\aFina\Review\ResolvesWithAction::class)
        ->and($found)->toBe($listed)
        ->and($found['closable_by'])->toBe(\Elcreator\aFina\Review\ReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and(array_column($found['actions'], 'key'))->toBe(['duplicate', 'both_real'])
        ->and(array_column($found['actions'], 'needs_confirm'))->toBe([false, true])
        ->and($found['actions'][1]['confirm'])->toContain('corrected')
        ->and(implode(' ', array_column($found['actions'], 'label')))->not->toContain('review_action_');
});

it('corrects the refund on the both_real decision and closes the item with the person\'s name and reason', function () {
    $own = fakturoidDuplicateRefund($this);
    $before = count(($this->corrections)());

    fakturoidSource($this)->resolveWith((string) $own->review_id, 'both_real', 'manager:7', 'two real refunds');
    $item = $this->s['reviews']->find((int) $own->review_id);
    $marked = DB::table('fakturoid_refunds')->where('id', $own->id)->first();
    $receipt = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));

    expect([$item->status, $item->resolvedBy, $item->reason])->toBe(['resolved', 'manager:7', 'two real refunds'])
        ->and([$marked->status, $marked->decision])->toBe(['pending', 'both_real'])
        ->and($receipt['correction_id'])->toBeInt()
        ->and(($this->corrections)())->toHaveCount($before + 1)
        ->and(fakturoidSource($this)->find((string) $own->review_id))->toBeNull();
});

it('dismisses the item on the duplicate decision and corrects nothing', function () {
    $own = fakturoidDuplicateRefund($this);
    $before = count(($this->corrections)());

    fakturoidSource($this)->resolveWith((string) $own->review_id, 'duplicate', 'manager:7', 'the same refund twice');
    $replay = fakturoidHandleRefund($this, fakturoidSplitRefund('rf-d'));
    $this->s['refundDeadlines']->run();
    $row = DB::table('fakturoid_refunds')->where('id', $own->id)->first();

    expect($this->s['reviews']->find((int) $own->review_id)->status)->toBe('dismissed')
        ->and($replay)->toMatchArray(['skipped' => 'duplicate_resolved'])
        ->and(count(($this->corrections)()))->toBe($before)
        ->and([$row->status, $row->decision])->toBe(['resolved', null]);
});

it('refuses a decision the item does not offer, a closed item and an empty actor, changing nothing', function () {
    $own = fakturoidDuplicateRefund($this);
    $source = fakturoidSource($this);
    $id = (string) $own->review_id;
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'live', 'PDF_NOT_READY', 'order:shop:1002');

    expect(fn () => $source->resolveWith($id, 'resolve', 'manager:7', 'x'))->toThrow(\Elcreator\aFina\Review\ReviewException::class, 'does not offer')
        ->and(fn () => $source->resolveWith($id, 'both_real', '  ', 'x'))->toThrow(\Elcreator\aFina\Review\ReviewException::class)
        ->and(fn () => $source->resolveWith((string) $other->id, 'duplicate', 'manager:7', 'x'))->toThrow(\Elcreator\aFina\Review\ReviewException::class, 'does not offer')
        ->and($this->s['reviews']->find((int) $id)->isOpen())->toBeTrue()
        ->and($this->s['reviews']->find($other->id)->isOpen())->toBeTrue()
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('status'))->toBe('review');

    $source->resolveWith($id, 'duplicate', 'manager:7', 'the same refund twice');
    expect(fn () => $source->resolveWith($id, 'both_real', 'manager:7', 'x'))->toThrow(\Elcreator\aFina\Review\ReviewException::class, 'not open')
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('decision'))->toBeNull();
});

it('offers no decision on a duplicate refund that is corrected by hand: it closes as any other item', function () {
    fakturoidTwoPaid($this);
    fakturoidHandleRefund($this, fakturoidSplitRefund('rf-y')->legacy());
    try {
        fakturoidHandleRefund($this, fakturoidSingleRefund('rf-y:shop:1001'));
    } catch (\Throwable) {
    }
    $e = new ReviewRequired(ReviewRequired::POSSIBLE_DUPLICATE_REFUND, 'x', 'order:shop:1001', ['fact_ref' => 'rf-y:shop:1001']);
    $item = $this->s['reviews']->raiseFor($e, $this->s['connection']);
    $source = fakturoidSource($this);

    expect($source->find((string) $item->id)->toArray())->toMatchArray(['actions' => [], 'closable_by' => 'any'])
        ->and(fn () => $source->resolveWith((string) $item->id, 'both_real', 'manager:7', 'x'))->toThrow(\Elcreator\aFina\Review\ReviewException::class, 'does not offer');

    $source->dismiss((string) $item->id, 'manager:7', 'corrected by hand');
    expect($this->s['reviews']->find($item->id)->status)->toBe('dismissed');
});

it('decides a duplicate refund in the console with --decide and --action, and answers plain resolve and dismiss with a hint', function (string $action) {
    $own = fakturoidDuplicateRefund($this);
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), $input, $this->s['reviews'], fakturoidActions($this));
    $id = (string) $own->review_id;
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'live', 'PDF_NOT_READY', 'order:shop:1002');

    [$dismiss, $dismissOut] = $run(['--dismiss' => $id, '--reason' => 'x']);
    [$wrongItem, $wrongItemOut] = $run(['--decide' => (string) $other->id, '--action' => 'duplicate', '--reason' => 'x']);
    [$noAction] = $run(['--decide' => $id, '--reason' => 'x']);
    [$unknown, $unknownOut] = $run(['--decide' => $id, '--action' => 'resolve', '--reason' => 'x']);
    $open = $this->s['reviews']->find((int) $id)->isOpen();
    [$done, $doneOut] = $run(['--decide' => $id, '--action' => $action, '--reason' => 'decided']);
    [$again] = $run(['--decide' => $id, '--action' => $action, '--reason' => 'again']);

    expect([$dismiss, $wrongItem, $noAction, $unknown, $done, $again])->toBe([1, 1, 1, 1, 0, 1])
        ->and($dismissOut)->toContain('--action=duplicate')
        ->and($wrongItemOut)->toContain('offers none')
        ->and($unknownOut)->toContain('does not offer')
        ->and($open)->toBeTrue()
        ->and($doneOut)->toContain($action === 'both_real' ? 'both refunds are real' : 'dismissed')
        ->and($this->s['reviews']->find((int) $id)->status)->toBe($action === 'both_real' ? 'resolved' : 'dismissed')
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('decision'))->toBe($action === 'both_real' ? 'both_real' : null);
})->with(['duplicate', 'both_real']);

it('refuses --both-real together with --action or --decide in the console instead of picking one', function () {
    $own = fakturoidDuplicateRefund($this);
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), $input, $this->s['reviews'], fakturoidActions($this));
    $id = (string) $own->review_id;

    [$withAction] = $run(['--resolve' => $id, '--both-real' => true, '--action' => 'duplicate', '--reason' => 'x']);
    [$withDecide] = $run(['--decide' => $id, '--action' => 'duplicate', '--both-real' => true, '--reason' => 'x']);

    expect([$withAction, $withDecide])->toBe([1, 1])
        ->and($this->s['reviews']->find((int) $id)->isOpen())->toBeTrue()
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('status'))->toBe('review');
});

it('lets an agent dismiss a duplicate without a reason: NULL is stored and the actor is kept', function () {
    $own = fakturoidDuplicateRefund($this);

    fakturoidSource($this)->resolveWith((string) $own->review_id, 'duplicate', 'agent:7', '  ');
    $item = $this->s['reviews']->find((int) $own->review_id);

    expect([$item->status, $item->resolvedBy, $item->reason])->toBe(['dismissed', 'agent:7', null]);
});

it('lets an agent confirm both_real without a reason: NULL is stored and the refund is still corrected', function () {
    $own = fakturoidDuplicateRefund($this);

    fakturoidSource($this)->resolveWith((string) $own->review_id, 'both_real', 'agent:7', '');
    $item = $this->s['reviews']->find((int) $own->review_id);

    expect([$item->status, $item->resolvedBy, $item->reason])->toBe(['resolved', 'agent:7', null])
        ->and(DB::table('fakturoid_refunds')->where('id', $own->id)->value('status'))->toBe('pending');
});

it('still requires a reason on the console and manager close paths', function () {
    $own = fakturoidDuplicateRefund($this);
    $id = (int) $own->review_id;

    expect(fn () => fakturoidActions($this)->resolve($id, 'manager:7', ' '))->toThrow(\Elcreator\aFina\Review\ReviewException::class)
        ->and(fn () => fakturoidActions($this)->dismiss($id, 'manager:7', ''))->toThrow(\Elcreator\aFina\Review\ReviewException::class)
        ->and(fn () => fakturoidSource($this)->resolve((string) $id, 'manager:7', ' '))->toThrow(\Elcreator\aFina\Review\ReviewException::class)
        ->and($this->s['reviews']->find($id)->isOpen())->toBeTrue();
});

// ---- Cancelled orders by default (FK20) -----------------------------------------------------------------------

it('treats status 9 as cancelled without any setting, and a site\'s empty list as none', function () {
    ($this->unpaid)();
    $receipt = ($this->cancelled)()->receipt;
    $site = \Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider::mergeConfig(require fakturoidPath('config/aFinaFakturoid.php'), ['orders' => ['cancelled_statuses' => []]]);
    $listed = \Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider::mergeConfig(require fakturoidPath('config/aFinaFakturoid.php'), ['orders' => ['cancelled_statuses' => [5]]]);

    expect($receipt['cancellation']['invoice'])->toHaveKey('correction_id')
        ->and($site['orders']['cancelled_statuses'])->toBe([])
        ->and($listed['orders']['cancelled_statuses'])->toBe([5]);
});

it('cancels nothing for a deleted order', function () {
    ($this->unpaid)();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9, 'deleted' => true]));

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1,
        'shop', 'order', '1001', null, '2026-12-08T11:00:00.000Z', '2026-12-08T11:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']));

    expect($outcome->receipt)->toBe(['skipped' => 'order_deleted'])
        ->and(($this->corrections)())->toBe([]);
});

it('writes nothing when the order is restored between the read and the write', function (bool $vatPayer) {
    ($this->setUp)([], $vatPayer);
    ($this->unpaid)($vatPayer ? [] : ['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);

    $receipt = $this->s['cancellations']->order($this->s['connection'], ($this->order)(['status' => 9]), $this->s['client'], '2026-12-08', static fn () => false);

    expect($receipt['invoice'])->toMatchArray(['skipped' => 'order_not_cancelled'])
        ->and(($this->corrections)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toBe([])
        ->and(($this->invoice)()['status'])->not->toBe('cancelled');
})->with([true, false]);

it('leaves an unpaid proforma alone when the order is restored before the cancel', function () {
    $issued = $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');

    $receipt = $this->s['cancellations']->order($this->s['connection'], ($this->order)(['status' => 9]), $this->s['client'], '2026-12-08', static fn () => false);

    expect($receipt['proforma'])->toMatchArray(['skipped' => 'order_not_cancelled'])
        ->and($this->fake->record('invoices', (int) $issued['proforma_id'])['status'])->not->toBe('cancelled');
});

it('reads the order afresh right before it writes: a restored order is left alone', function () {
    ($this->unpaid)();
    $reader = $this->s['reader'];
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));
    $stale = $reader->snapshot('1001');
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 1]));

    $receipt = $this->s['cancellations']->order($this->s['connection'], $stale, $this->s['client'], '2026-12-08', fn () => $reader->stillCancelled($this->s['connection'], '1001', 'shop'));

    expect($receipt['invoice'])->toMatchArray(['skipped' => 'order_not_cancelled'])
        ->and(($this->corrections)())->toBe([]);
});

it('stops with CANCEL_WITH_PAYMENTS for money captured in part or not posted yet', function (string $status, int $captured) {
    ($this->unpaid)();
    $payment = fakturoidFinancePayment($captured, '0192a4f0-7c1e-7d3a-9b1e-00000000card', 'card');
    $this->s['financeHolder']['finance'] = [new \Elcreator\aFina\Finance\Payments\PaymentRecord($payment->id, '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', $status, $captured, 0, null)];

    $outcome = ($this->cancelled)();

    expect($outcome->receipt['cancellation']['invoice'])->toMatchArray(['review' => ReviewRequired::CANCEL_WITH_PAYMENTS])
        ->and(($this->corrections)())->toBe([]);
})->with([['partially_captured', 5000], ['captured', 12100]]);

it('does not stop for a failed payment or one refunded in full', function () {
    ($this->unpaid)();
    $this->s['financeHolder']['finance'] = [
        new \Elcreator\aFina\Finance\Payments\PaymentRecord('a', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', 'failed', 0, 0, null),
        fakturoidFinancePayment(12100, 'b', 'card', 'CZK', '1001', 12100),
    ];

    expect(($this->cancelled)()->receipt['cancellation']['invoice'])->toHaveKey('correction_id');
});

it('waits for an open payment before it cancels an unpaid proforma', function (string $open) {
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $this->s['financeHolder']['finance'] = [new \Elcreator\aFina\Finance\Payments\PaymentRecord('a', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', $open, 0, 0, null)];

    $outcome = ($this->cancelled)();

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_PAYMENT_OUTCOME'])
        ->and(($this->reviews)())->toBe([])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toBe([]);

    $this->s['financeHolder']['finance'] = [new \Elcreator\aFina\Finance\Payments\PaymentRecord('a', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', 'failed', 0, 0, null)];

    expect(($this->cancelled)()->receipt['cancellation']['proforma'])->toHaveKey('cancelled');
})->with(['created', 'pending', 'unknown']);

it('checks source, shop and environment of the fresh order, not its status alone', function (array $fresh, array $settings) {
    ($this->setUp)($settings);
    ($this->order)(['status' => 9] + $fresh);

    expect($this->s['reader']->stillCancelled($this->s['connection'], '1001', 'shop'))->toBe($fresh === [] && $settings === []);
})->with([
    'the same order' => [[], []],
    'another source than the event' => [['source' => 'other-shop'], []],
    'another environment than the connection' => [['environment' => 'test'], []],
    'another shop than orders.commerce_source' => [[], ['orders' => ['commerce_source' => 'other-shop']]],
]);

it('cancels nothing, asks nobody and waits for nothing for an order of another environment or shop', function (array $fresh, array $settings, string $skipped) {
    ($this->unpaid)();
    ($this->setUp)($settings);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'a')];
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9] + $fresh));

    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrder1001Updated());

    expect($outcome->receipt)->toBe(['cancellation' => ['skipped' => $skipped]])
        ->and(($this->corrections)())->toBe([])
        ->and(($this->reviews)())->toBe([]);
})->with([
    'another source than the event' => [['source' => 'other-shop'], [], 'other_source'],
    'another environment than the connection' => [['environment' => 'test'], [], 'other_environment'],
    'another shop than orders.commerce_source' => [[], ['orders' => ['commerce_source' => 'other-shop']], 'other_source'],
]);

/** The worker of orders.v1 on the suite's database, and an order cancelled in the shop with an open payment of the kernel's Finance. */
function fakturoidCancelledWithOpenPayment(object $test, string $status = 'pending'): \Closure
{
    $s = $test->s;
    $config = \Illuminate\Container\Container::getInstance()['config'];
    (new \Elcreator\aFinaFakturoid\Delivery\Consumers($s['settings'], fn () => $test->s['delivery']))->register($s['subscriptions'], $config, $s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', []));

    DB::table('afina_payments')->insert(['uuid' => '0192a4f0-7c1e-7d3a-9b1e-00000000abcd', 'connection_id' => $s['connection']->id(), 'account_key' => $s['connection']->accountKey(),
        'environment' => 'live', 'provider' => 'card', 'remote_payment_id' => 'cs_1', 'commerce_source' => 'shop', 'order_local_type' => 'order', 'order_local_id' => '1001',
        'ledger_kind' => 'final', 'amount_minor' => 12100, 'currency' => 'CZK', 'method_code' => 'card', 'status' => $status, 'create_operation_key' => 'op-1',
        'context' => json_encode((new \Elcreator\aFina\Finance\Data\ExecutionContext('live', $s['connection']->id(), $s['connection']->accountKey(), \Illuminate\Support\Str::uuid()->toString()))->toArray()),
        'created_at' => \Carbon\Carbon::now(), 'updated_at' => \Carbon\Carbon::now()]);
    $s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));
    $s['publisher']->publish(fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));

    return function (?\Elcreator\aFina\Delivery\Parking $parking = null) use ($test, $minimiser): object {
        $s = $test->s;
        (new \Elcreator\aFina\Delivery\DeliveryWorker($s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
            new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser, parking: $parking))->run(100);

        return DB::table('afina_deliveries')->where('consumer_id', \Elcreator\aFinaFakturoid\Delivery\OrdersSubscriber::consumerId($s['connection']->id()))->orderBy('created_at')->first();
    };
}

/** The provider reports the open payment's outcome, applied by the kernel's own journal. */
function fakturoidPaymentFact(object $test, \Elcreator\aFina\Finance\Data\FactKind $kind): void
{
    $money = $kind === \Elcreator\aFina\Finance\Data\FactKind::CAPTURE ? new \Elcreator\aFina\Events\Money(12100, 'CZK') : null;
    DB::transaction(fn () => (new \Elcreator\aFina\Finance\Payments\PaymentJournal($test->s['publisher']))->apply($test->s['connection'],
        new \Elcreator\aFina\Finance\Data\ProviderFact($kind, 'fact-1', 'cs_1', '0192a4f0-7c1e-7d3a-9b1e-00000000abcd', $money, \Elcreator\aFina\Events\Timestamp::format(\Carbon\Carbon::now()), 'card'), \Illuminate\Support\Str::uuid()->toString()));
}

it('waits for an open payment of a cancelled order and corrects the invoice by itself once it ended without money', function (string $kind) {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);

    $parked = $run();
    $before = [($this->corrections)(), ($this->reviews)()];
    // No time passes: only the payment's own event makes the delivery due.
    fakturoidPaymentFact($this, \Elcreator\aFina\Finance\Data\FactKind::from($kind));
    $done = $run();

    expect([$parked->status, $parked->park_code])->toBe(['parked', 'AWAITING_PAYMENT_OUTCOME'])
        ->and($before)->toBe([[], []])
        ->and($done->status)->toBe('succeeded')
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->reviews)())->toBe([]);
})->with(['expired', 'canceled', 'failure']);

it('also finds the payment ended on the recheck, without an event', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    DB::table('afina_payments')->update(['status' => 'failed']);

    $early = $run();
    fakturoidTravel($this->fake, 61);

    expect($early->status)->toBe('parked')
        ->and($run()->status)->toBe('succeeded')
        ->and(($this->corrections)())->toHaveCount(1);
});

it('asks a person when the awaited payment of a cancelled order brought money', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();

    fakturoidPaymentFact($this, \Elcreator\aFina\Finance\Data\FactKind::CAPTURE);

    expect($run()->status)->toBe('succeeded')
        ->and(($this->reviews)(ReviewRequired::CANCEL_WITH_PAYMENTS))->toHaveCount(1)
        ->and(($this->corrections)())->toBe([]);
});

it('raises CANCEL_PAYMENT_UNSETTLED at a parking deadline earlier than the limit, and closes it when the payment ends later', function () {
    ($this->setUp)(['orders' => ['cancel_payment_wait_days' => 365]]);
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this, 'unknown');
    $run();
    fakturoidTravel($this->fake, 90 * 86400 - 600);
    $last = $run();
    fakturoidTravel($this->fake, 600);

    $over = $run();
    $raised = ($this->reviews)();

    expect($last->status)->toBe('parked')
        ->and($over->status)->toBe('succeeded')
        ->and(array_column($raised, 'code'))->toBe([ReviewRequired::CANCEL_PAYMENT_UNSETTLED])
        ->and($raised[0]->details)->toMatchArray(['payment_id' => '0192a4f0-7c1e-7d3a-9b1e-00000000abcd', 'payment_status' => 'unknown'])
        ->and(($this->corrections)())->toBe([]);

    DB::table('afina_payments')->update(['status' => 'failed']);
    ($this->edited)();

    // Begun on 8 December: a later event finishes it under that day.
    expect(($this->reviews)())->toBe([])
        ->and(array_column(($this->corrections)(), 'taxable_fulfillment_due'))->toBe(['2026-12-08']);
});

/** The services again with other settings, on the same database and worker. */
function fakturoidResettle(object $test, array $settings): void
{
    $subscriptions = $test->s['subscriptions'];
    ($test->setUp)($settings);
    $test->s['subscriptions'] = $subscriptions;
    ($test->order)(['status' => 9]);
}

it('ends the wait at its own limit to the minute, without any event, also with rare rechecks', function (?\Elcreator\aFina\Delivery\Parking $parking) {
    ($this->setUp)(parking: $parking);
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $start = \Carbon\Carbon::now();

    // Only runs the kernel itself schedules: each at the delivery's next_at.
    for ($delivery = $run($parking), $runs = 0; $delivery->status === 'parked' && $runs < 100; $runs++) {
        $next = \Carbon\Carbon::parse($delivery->next_at);
        fakturoidTravel($this->fake, max(1, (int) ceil(\Carbon\Carbon::now()->diffInSeconds($next))));
        $delivery = $run($parking);
    }

    expect($delivery->status)->toBe('succeeded')
        ->and((int) round($start->diffInSeconds(\Carbon\Carbon::now())))->toBeGreaterThanOrEqual(10 * 86400)->toBeLessThan(10 * 86400 + 60)
        ->and(($this->reviews)(ReviewRequired::CANCEL_PAYMENT_UNSETTLED))->toHaveCount(1)
        ->and(($this->corrections)())->toBe([]);
})->with(['the default rechecks' => [null], 'rechecks up to 30 days apart' => [new \Elcreator\aFina\Delivery\Parking(recheckMaxSeconds: 30 * 86400)]]);

it('still parks one minute before the limit, and an ended payment then needs no person', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    fakturoidTravel($this->fake, 10 * 86400 - 60);
    $before = $run();
    DB::table('afina_payments')->update(['status' => 'failed']);
    fakturoidTravel($this->fake, 60);

    expect($before->status)->toBe('parked')
        ->and($run()->status)->toBe('succeeded')
        ->and(($this->reviews)())->toBe([])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(DB::table('fakturoid_cancellation_waits')->count())->toBe(0);
});

it('applies a limit lowered or raised during the wait', function (int $days, int $travelled, string $status, int $reviews) {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    fakturoidResettle($this, ['orders' => ['cancel_payment_wait_days' => $days]]);
    fakturoidTravel($this->fake, $travelled * 86400);

    expect($run()->status)->toBe($status)
        ->and(($this->reviews)(ReviewRequired::CANCEL_PAYMENT_UNSETTLED))->toHaveCount($reviews);
})->with(['lowered' => [3, 4, 'succeeded', 1], 'raised' => [20, 15, 'parked', 0]]);

it('counts the wait from its start across order events and retries, and asks again at once after it', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    $since = DB::table('fakturoid_cancellation_waits')->value('waiting_since');

    foreach ([3, 6] as $day) {
        fakturoidTravel($this->fake, 3 * 86400);
        $this->s['publisher']->publish(fakturoidStatusChange(fakturoidOrder1001Updated("2026-12-1{$day}T11:00:00.000Z"), 9, 9));
        $run();
    }

    // A failed read ends the kernel's park, and with it the kernel's own count.
    fakturoidTravel($this->fake, 86400);
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::serverError(), 'GET', 'accounts/*/invoices/*.json', 10);
    $retried = $run();
    $this->fake->clearFaults();
    fakturoidTravel($this->fake, 86400);
    $parked = $run();
    fakturoidTravel($this->fake, 2 * 86400);
    $run();
    $run();
    $statuses = DB::table('afina_deliveries')->where('consumer_id', \Elcreator\aFinaFakturoid\Delivery\OrdersSubscriber::consumerId($this->s['connection']->id()))->pluck('status')->all();

    expect([$retried->status, $retried->parked_at])->toBe(['retry', null])
        ->and([$parked->status, $parked->parked_at > $since])->toBe(['parked', true])
        ->and(DB::table('fakturoid_cancellation_waits')->value('waiting_since'))->toBe($since)
        ->and($statuses)->toBe(['succeeded', 'succeeded', 'succeeded'])
        ->and(($this->reviews)())->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::CANCEL_PAYMENT_UNSETTLED))->toHaveCount(1);
});

it('starts the count afresh when the order is cancelled again after it was restored', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    fakturoidTravel($this->fake, 8 * 86400);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 1]));
    $run();
    $restored = DB::table('fakturoid_cancellation_waits')->count();
    fakturoidTravel($this->fake, 3 * 86400);

    expect($restored)->toBe(0)
        ->and(($this->cancelled)()->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(($this->reviews)())->toBe([]);
});

it('never waits for ever on an invalid limit', function (mixed $value, int $days) {
    ($this->setUp)(['orders' => ['cancel_payment_wait_days' => $value]]);

    expect((new \Elcreator\aFinaFakturoid\Refunds\CancellationWaits($this->s['settings']))->days($this->s['connection']))->toBe($days);
})->with([[5, 5], ['7', 7], [0, 10], [-3, 10], [null, 10], ['', 10], ['never', 10], [2.5, 10], [true, 10], [false, 10], [['x' => 1], 10], ['99999999999999999999', 10]]);

it('leaves an order restored during the wait to the restoring event', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => [3]]]);
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 3]));
    fakturoidTravel($this->fake, 5 * 86400);

    $done = $run();

    expect(json_decode($done->remote_receipt, true))->toBe(['skipped' => 'order_not_cancelled'])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toBe([]);
});

it('prefers the review of captured money to the wait for another open payment', function () {
    ($this->unpaid)();
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, 'a'),
        new \Elcreator\aFina\Finance\Payments\PaymentRecord('b', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', 'pending', 0, 0, null)];

    expect(($this->cancelled)()->receipt['cancellation']['invoice'])->toMatchArray(['review' => ReviewRequired::CANCEL_WITH_PAYMENTS]);
});

it('asks a person, not a dead delivery, when the parking limit was lowered during the wait', function () {
    ($this->unpaid)();
    $run = fakturoidCancelledWithOpenPayment($this);
    $run();
    $lowered = new \Elcreator\aFina\Delivery\Parking(maxDays: 10);
    $subscriptions = $this->s['subscriptions'];
    ($this->setUp)(parking: $lowered);
    $this->s['subscriptions'] = $subscriptions;
    ($this->order)(['status' => 9]);
    fakturoidTravel($this->fake, 20 * 86400);

    expect($run($lowered)->status)->toBe('succeeded')
        ->and(($this->reviews)(ReviewRequired::CANCEL_PAYMENT_UNSETTLED))->toHaveCount(1);
});

it('finishes the record of a proforma before it cancels it, and holds nothing', function () {
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    $this->s['financeHolder']['finance'] = [new \Elcreator\aFina\Finance\Payments\PaymentRecord('a', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', 'failed', 0, 0, null)];

    expect(($this->cancelled)()->receipt)->toHaveKeys(['proforma_id', 'document_id', 'cancellation'])->not->toHaveKey('held')
        ->and(($this->reviews)())->toBe([]);
});

// ---- Only a fresh cancellation runs by itself (FK20) ------------------------------------------------------------

/** An event that cancelled order 1001 at `$at`, published to this connection, its delivery left in `$status`. */
function fakturoidCancelledBy(object $test, string $at, string $status, int $to = 9): \Elcreator\aFina\Events\IntegrationEvent
{
    (new \Elcreator\aFinaFakturoid\Delivery\Consumers($test->s['settings'], fn () => $test->s['delivery']))
        ->register($test->s['subscriptions'], \Illuminate\Container\Container::getInstance()['config'], $test->s['connections']->all());
    $event = fakturoidStatusChange(fakturoidOrder1001Updated($at), 1, $to, $at);
    $test->s['publisher']->publish($event);

    if (DB::table('afina_deliveries')->where('event_id', $event->event_id)->update(['status' => $status]) === 0) {
        throw new \RuntimeException('The event has no delivery.');
    }

    return $event;
}

it('leaves an order cancelled long before the update to a person, once, when it is edited', function (string $document) {
    ($this->setUp)([], $document !== 'invoice of a non-payer');
    $document === 'proforma'
        ? $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console')
        : ($this->unpaid)($document === 'invoice' ? [] : ['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]);
    fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-11-20T23:30:00Z');
    $writes = count($this->fake->writes());

    $first = ($this->edited)();
    $second = ($this->edited)();
    $review = ($this->reviews)()[0];
    $this->s['reviews']->resolve($review->id, 'admin', 'corrected by hand');
    $closed = ($this->edited)();

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt['cancellation'])->toBe(['review' => ReviewRequired::CANCEL_UNCONFIRMED, 'review_id' => $review->id])
        ->and($review->details)->toMatchArray(['reason' => 'cancelled_earlier', 'cancelled_on' => '2026-11-21', 'document_ids' => [$this->fake->records('invoices')[0]['id']]])
        ->and($review->count)->toBe(1)
        ->and($second->receipt['cancellation'])->toBe(['skipped' => 'asked', 'review_id' => $review->id])
        ->and($closed->receipt['cancellation'])->toBe(['skipped' => 'asked', 'review_id' => $review->id])
        ->and(($this->reviews)())->toBe([])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(DB::table('fakturoid_cancellation_waits')->count())->toBe(0);
})->with(['invoice', 'invoice of a non-payer', 'proforma']);

it('asks a person about an order first seen cancelled, and waits for no open payment of it', function () {
    ($this->unpaid)();
    $this->s['financeHolder']['finance'] = [new \Elcreator\aFina\Finance\Payments\PaymentRecord('a', '', 'card', 'live', FAKTUROID_TEST_SOURCE, 'order', '1001', 12100, 'CZK', 'pending', 0, 0, null)];

    $outcome = ($this->edited)(null);
    ($this->edited)();

    expect($outcome->receipt['cancellation'])->toHaveKey('review', ReviewRequired::CANCEL_UNCONFIRMED)
        ->and(array_map(fn ($r) => [$r->code, $r->count, $r->details['reason'], $r->details['cancelled_on']], ($this->reviews)()))
        ->toBe([[ReviewRequired::CANCEL_UNCONFIRMED, 1, 'earlier_status_unknown', null]])
        ->and(($this->corrections)())->toBe([])
        ->and(DB::table('fakturoid_cancellation_waits')->count())->toBe(0);
});

it('records no payment on the proforma of an order cancelled earlier, left to a person', function () {
    $this->s['proformas']->issue($this->s['connection'], ($this->order)(), $this->s['client'], ProformaExporter::MANUAL, 'console');
    ($this->edited)(null);

    $paid = $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['amount' => 12100]));

    expect([$paid->kind, $paid->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_REVIEW'])
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/payments.json'))->toBe([]);
});

it('asks nobody about an old cancelled order without a live document, or with a review of its cancellation', function (string $case) {
    $case === 'paid' ? ($this->paid)() : ($this->unpaid)();
    fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-11-20T10:00:00Z');

    if ($case === 'cancelled') {
        $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) ($this->invoice)()['id']]['status'] = 'cancelled';
    } elseif ($case === 'asked') {
        $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::CANCEL_REFUSED, 'order:shop:1001', []);
    }

    expect(($this->edited)()->receipt['cancellation'])->toHaveKey('skipped', $case === 'asked' ? 'asked' : 'no_live_document')
        ->and(($this->reviews)(ReviewRequired::CANCEL_UNCONFIRMED))->toBe([])
        ->and(($this->corrections)())->toBe([]);
})->with(['paid', 'cancelled', 'asked']);

it('finishes a cancellation whose own delivery was lost, under its own day, only when it is proven to be later than the start', function (string $case, bool $runs) {
    ($this->unpaid)();

    if ($case === 'status listed later') {
        ($this->setUp)(['orders' => ['cancelled_statuses' => [5]]]);
    }

    // The first order event after the update: the package handles the statuses from 10:00 on 8 December.
    if ($case !== 'no start') {
        $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 1));
    }

    $case === 'not ours' ? fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-12-09T10:00:00Z')
        : fakturoidCancelledBy($this, $case === 'at the start' ? '2026-12-08T10:00:00.000Z' : '2026-12-09T10:00:00.000Z', $case === 'ignored' ? 'ignored' : 'dead');
    fakturoidTravel($this->fake, 5 * 86400);

    if ($case === 'status listed later') {
        ($this->setUp)();
    }

    ($this->edited)();

    expect(array_column(($this->corrections)(), 'taxable_fulfillment_due'))->toBe($runs ? ['2026-12-09'] : [])
        ->and(array_column(($this->corrections)(), 'issued_on'))->toBe($runs ? ['2026-12-13'] : [])
        ->and(array_column(($this->reviews)(), 'code'))->toBe($runs ? [] : [ReviewRequired::CANCEL_UNCONFIRMED]);
})->with([
    'dead' => ['dead', true],
    'ignored' => ['ignored', true],
    'cancelled in the second of the start' => ['at the start', false],
    'no event handled before' => ['no start', false],
    'the event was not meant for the connection' => ['not ours', false],
    'the status was listed after the cancellation' => ['status listed later', false],
]);

it('leaves the cancellation to its own event when that is still to be handled', function (string $status, bool $sinceStart) {
    ($this->unpaid)();

    if ($sinceStart) {
        $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 1));
    }

    fakturoidCancelledBy($this, $sinceStart ? '2026-12-09T10:00:00.000Z' : '2026-12-01T10:00:00.000Z', $status);

    expect(($this->edited)()->receipt['cancellation'])->toBe(['skipped' => 'later_event'])
        ->and(($this->corrections)())->toBe([])
        ->and(($this->reviews)())->toBe([]);
})->with(['queued', 'running', 'retry', 'parked'])->with(['before the start' => [false], 'after the start' => [true]]);

it('does nothing for an event older than the cancellation', function () {
    ($this->unpaid)();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

    // The shop's order is cancelled already; aFina has not recorded that change yet.
    $outcome = $this->s['delivery']->order($this->s['connection']->id(), fakturoidStatusChange(fakturoidOrder1001Updated(), null, 1));

    expect($outcome->receipt['cancellation'])->toBe(['skipped' => 'later_event'])
        ->and(($this->reviews)())->toBe([])
        ->and(($this->cancelled)()->receipt['cancellation']['invoice'])->toHaveKey('correction_id');
});

it('runs a cancellation that waited in the queue across the update, dated by the change of status', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->unpaid)();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 5]));
    // 23:30 UTC is the next day in Prague.
    $event = fakturoidStatusChange(fakturoidOrder1001Updated('2026-12-07T09:00:00.000Z'), 1, 5, '2026-12-04T23:30:00Z');

    $this->s['delivery']->order($this->s['connection']->id(), $event);

    expect(($this->corrections)()[0])->toMatchArray(['taxable_fulfillment_due' => '2026-12-05', 'issued_on' => '2026-12-08'])
        ->and(($this->reviews)())->toBe([]);
});

it('finishes on a later event what it began, under the day of the cancellation', function (string $case) {
    ($this->unpaid)();
    $this->fake->inject($case === 'sent before the update' ? Fault::timeoutAfterWrite() : Fault::serverError(), $case === 'sent before the update' ? 'POST' : 'GET',
        $case === 'sent before the update' ? 'accounts/*/invoices.json' : 'accounts/*/invoices/*.json', $case === 'sent before the update' ? 1 : 10);
    $begun = ($this->cancelled)();
    $this->fake->clearFaults();

    if ($case === 'sent before the update') {
        DB::table('fakturoid_cancellation_waits')->delete();
    } elseif ($case === 'the record was erased') {
        DB::table('afina_source_journal')->update(['before' => null, 'after' => null]);
    }

    fakturoidTravel($this->fake, 3 * 86400);
    $done = ($this->edited)();

    expect($begun->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($done->receipt['cancellation']['invoice'])->toHaveKey('correction_id')
        ->and(array_column(($this->corrections)(), 'taxable_fulfillment_due'))->toBe(['2026-12-08'])
        ->and(($this->reviews)())->toBe([])
        ->and(DB::table('fakturoid_cancellation_waits')->count())->toBe(0);
})->with(['begun', 'the record was erased', 'sent before the update']);

it('keeps the taxable day of a correction already sent on a retry, and dates one with no other record by the send in UTC', function (string $zone, bool $landed, bool $keptDay, string $day) {
    ($this->unpaid)();
    // 23:30 UTC is the next day in Prague.
    fakturoidFreeze($this->fake, '2026-12-08T23:30:00Z');
    $before = date_default_timezone_get();
    date_default_timezone_set($zone);
    FakturoidTestCore::$config['site_timezone'] = $zone;

    try {
        $landed ? $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json') : $this->fake->inject(Fault::serverError(), 'POST', 'accounts/*/invoices.json');
        $this->cancelling = fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-12-08T11:00:00Z');
        ($this->cancelled)();
        $this->fake->clearFaults();
        $keptDay || DB::table('fakturoid_issue_intents')->where('document_type', 'correction')->update(['terms' => '[]']);
        DB::table('fakturoid_cancellation_waits')->delete();
        DB::table('afina_source_journal')->update(['before' => null, 'after' => null]);
        fakturoidTravel($this->fake, 3 * 86400);
        // Lost once more, so the day must hold over several retries.
        $landed || $this->fake->inject(Fault::serverError(), 'POST', 'accounts/*/invoices.json');
        ($this->edited)();
        $this->fake->clearFaults();
        fakturoidTravel($this->fake, 86400);
        ($this->edited)();
    } finally {
        date_default_timezone_set($before);
    }

    expect(array_column(($this->corrections)(), 'taxable_fulfillment_due'))->toBe([$day])
        ->and(($this->reviews)())->toBe([]);
})->with([
    'landed' => ['Europe/Bratislava', true, true, '2026-12-08'],
    'landed, sent before the day was kept' => ['Europe/Bratislava', true, false, '2026-12-08'],
    'not landed' => ['Europe/Bratislava', false, true, '2026-12-08'],
    'not landed, sent before the day was kept, east' => ['Europe/Bratislava', false, false, '2026-12-09'],
    'not landed, sent before the day was kept, west' => ['America/New_York', false, false, '2026-12-09'],
]);

it('cancels an order restored and cancelled afresh by itself, and closes the review of the old cancellation', function () {
    ($this->unpaid)();
    fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-11-20T10:00:00Z');
    ($this->edited)();
    $asked = ($this->reviews)(ReviewRequired::CANCEL_UNCONFIRMED);
    fakturoidStatusChange(fakturoidOrder1001Updated(), 9, 1);

    expect($asked)->toHaveCount(1)
        ->and(($this->cancelled)()->receipt['cancellation']['invoice'])->toHaveKey('correction_id')
        ->and(($this->corrections)()[0]['taxable_fulfillment_due'])->toBe('2026-12-08')
        ->and(($this->reviews)())->toBe([]);
});

it('dates a late event by the cancellation in force, not by an earlier one it made itself', function () {
    ($this->unpaid)();
    $first = fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-12-01T10:00:00Z');
    fakturoidStatusChange(fakturoidOrder1001Updated(), 9, 1, '2026-12-02T10:00:00Z');
    fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9, '2026-12-03T10:00:00Z');
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 9]));

    $this->s['delivery']->order($this->s['connection']->id(), $first);

    expect(($this->corrections)())->toBe([])
        ->and(($this->reviews)()[0]->details['cancelled_on'])->toBe('2026-12-03');
});

it('knows no cancellation to be fresh on an aFina without the record of the statuses', function () {
    $s = $this->s;
    $origins = new \Elcreator\aFinaFakturoid\Refunds\CancellationOrigins($s['reader'], new \Elcreator\aFinaFakturoid\Refunds\CancellationWaits($s['settings']),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository(), new \Elcreator\aFina\Delivery\DeliveryQueries());

    $origin = $origins->judge($s['connection'], fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9), fakturoidOrder(['status' => 9]));

    expect([$origin->verdict, $origin->at])->toBe([\Elcreator\aFinaFakturoid\Refunds\CancellationOrigin::ASK, null]);
});

it('reads the cancelled statuses as the order\'s own codes, and starts a status removed and listed again anew', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['9', ' 5 ', 9, 'x', '', null, 0]]]);
    $statuses = $this->s['reader']->cancelledStatuses($this->s['connection']);
    $since = function (array $listed): array {
        ($this->setUp)(['orders' => ['cancelled_statuses' => $listed]]);
        $this->s['delivery']->order($this->s['connection']->id(), fakturoidOrder1001Updated());
        $cursor = json_decode((string) DB::table('afina_checkpoints')->where('cursor_type', 'cancelled_statuses')->value('cursor'), true);
        fakturoidTravel($this->fake, 3600);

        return $cursor['since'];
    };

    expect($statuses)->toBe([9, 5, 0])
        ->and($since([0, 9]))->toBe(['2026-12-08T10:00:00Z', 9 => '2026-12-08T10:00:00Z'])
        ->and($since([9]))->toBe([9 => '2026-12-08T10:00:00Z'])
        ->and($since([5]))->toBe([5 => '2026-12-08T12:00:00Z'])
        ->and($since([9]))->toBe([9 => '2026-12-08T13:00:00Z']);
});
