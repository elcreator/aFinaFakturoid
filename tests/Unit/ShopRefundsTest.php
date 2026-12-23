<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFinaFakturoid\Delivery\Consumers;
use Elcreator\aFinaFakturoid\Delivery\RefundsSubscriber;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

// ACC-15fk: refunds of payments recorded in the shop (aFina 0.1.85, ACC-15b), as aFina's Finance publishes them.

if (!class_exists(InternalRefund::class) || !property_exists(InternalCapture::class, 'shopRecorded') || !class_exists(CorrectionQueries::class)) {
    it('needs an aFina with internal refunds and the correction ledger')->skip('this aFina records no internal refunds');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (bool $vatPayer = true, array $package = []): void {
        if (!$vatPayer) {
            $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['vat_mode' => 'non_vat_payer']);
        }

        $this->s = fakturoidInbound($this->fake, $package + ['invoice' => ['taxable_date' => 'issue_date']]);

        if (!$vatPayer) {
            $this->s['snapshots']->refresh($this->s['connection'], $this->s['client']);
            $this->s['connection'] = $this->s['repo']->get($this->s['connection']->id());
        }

        $this->s['providers']->registerInternalSource('scommerce');
        $this->s['financeHolder']['finance'] = [];
        (new Consumers($this->s['settings'], fn () => $this->s['delivery']))->register($this->s['subscriptions'], Container::getInstance()['config'], $this->s['connections']->all());
    };
    ($this->setUp)();
    $this->order = fn () => $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    // The event as the consumer sees it: read from the outbox, through the package's allowlist.
    $this->event = function (string $id, string $consumer): IntegrationEvent {
        $minimiser = Minimiser::fromConfig(Container::getInstance()['config']->get('cms.settings.aFina.minimisation'));

        return $minimiser->project((new EventStore())->find($id), $consumer)->event;
    };
    // A shop payment as aFina's sCommerce import records it (ShopPayments): `ledger:<row id>`, no connection.
    $this->received = fn (int $amount = 12100, string $row = '11', string $method = 'cash') => DB::transaction(fn () => $this->s['finance']->capture(new InternalCapture('scommerce',
        'ledger:' . $row, new Money($amount, 'CZK'), 'live', 'final', FAKTUROID_TEST_SOURCE, '1001', $method, 'order', '2026-12-08T09:30:00.000Z', shopRecorded: true)));
    $this->exported = fn (object $capture) => $this->s['delivery']->payment($this->s['connection']->id(),
        ($this->event)($capture->eventId, 'afinafakturoid/' . $this->s['connection']->id() . '/payments.v1'));
    $this->returned = fn (int $amount, string $row = '12', string $of = '11') => DB::transaction(fn () => $this->s['finance']->refund(new InternalRefund('scommerce', 'ledger:' . $row,
        'ledger:' . $of, new Money($amount, 'CZK'), '', '2026-12-08T11:30:00.000Z')));
    $this->deliver = fn (object $refund) => $this->s['subscriptions']->subscriber(RefundsSubscriber::consumerId($this->s['connection']->id()))
        ->handle(($this->event)($refund->eventId, RefundsSubscriber::consumerId($this->s['connection']->id())));
    $this->corrections = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'correction'));
    $this->position = fn () => (new CorrectionQueries())->position($this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder()));
    $this->reviews = fn () => array_map(static fn ($r) => $r->code, $this->s['reviews']->open($this->s['connection']->id()));
});

it('reaches the connection\'s refund consumer without a connection of its own', function () {
    ($this->order)();
    ($this->received)();
    fakturoidTravel($this->fake, 7200);
    $refund = ($this->returned)(3000);
    $event = (new EventStore())->find($refund->eventId)->event;

    expect($event->connection_id)->toBeNull()
        ->and($event->payload)->toMatchArray(['provider' => 'scommerce', 'provider_ref' => 'ledger:12', 'parent_provider_ref' => 'ledger:11', 'method_code' => 'cash'])
        ->and(DB::table('afina_deliveries')->where('event_id', $refund->eventId)->pluck('consumer_id')->all())
        ->toBe([RefundsSubscriber::consumerId($this->s['connection']->id())]);
});

it('corrects the invoice for cash given back in the shop once, and settles the correction by that refund', function (int $amount) {
    ($this->order)();
    $exported = ($this->exported)(($this->received)());
    fakturoidTravel($this->fake, 7200);
    $refund = ($this->returned)($amount);

    $outcome = ($this->deliver)($refund);
    $again = ($this->deliver)($refund);
    $corrections = ($this->corrections)();
    $settlements = ($this->position)()->corrections[0]->settlements;

    expect($exported->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($again->receipt['correction_id'])->toBe($outcome->receipt['correction_id'])
        ->and($corrections)->toHaveCount(1)
        ->and($corrections[0])->toMatchArray(['correction_id' => $outcome->receipt['invoice_id'], 'total' => -$amount / 100, 'status' => 'paid', 'taxable_fulfillment_due' => '2026-12-08'])
        ->and($corrections[0]['payments'])->toHaveCount(1)
        ->and($settlements)->toHaveCount(1)
        ->and($settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refund->refundId, 'amountMinor' => $amount])
        ->and(($this->position)()->duties(CorrectionDuty::SETTLE))->toBe([])
        ->and(($this->position)()->duties(CorrectionDuty::CORRECT))->toBe([])
        ->and(DB::table(RefundLog::TABLE)->count())->toBe(1)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(($this->reviews)())->toBe([]);
})->with(['in full' => 12100, 'a part' => 3000]);

it('asks a person about a second return of the same invoice, as about a second gateway refund', function () {
    ($this->order)();
    ($this->exported)(($this->received)());
    fakturoidTravel($this->fake, 7200);
    ($this->deliver)(($this->returned)(3000));
    $second = ($this->deliver)(($this->returned)(2000, '13'));

    expect(($this->corrections)())->toHaveCount(1)
        ->and(($this->reviews)())->toBe([ReviewRequired::CORRECTION_EXISTS])
        ->and(json_encode($second->receipt))->toContain(ReviewRequired::CORRECTION_EXISTS);
});

it('cancels a non-VAT payer\'s invoice for cash given back in full', function () {
    fakturoidBoot();
    ($this->setUp)(false);
    $this->s['orders']->put(fakturoidOrder(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]));
    ($this->exported)(($this->received)(10000));
    fakturoidTravel($this->fake, 7200);
    $outcome = ($this->deliver)(($this->returned)(10000));

    expect($outcome->receipt)->toHaveKey('cancelled')
        ->and(($this->corrections)())->toBe([]);
});

it('takes the refund of a shop payment never exported the way of a gateway refund whose capture is unknown', function (bool $invoiced) {
    $run = function (bool $shop) use ($invoiced): array {
        fakturoidBoot();
        $this->fake = FakeFakturoid::seeded();
        fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
        ($this->setUp)();
        $order = ($this->order)();

        if ($invoiced) {
            $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], 'manual', actor: 'console');
        }

        fakturoidTravel($this->fake, 7200);

        if ($shop) {
            ($this->received)();
            $refund = ($this->returned)(3000);
            $outcome = ($this->deliver)($refund);

            if ($invoiced) {
                expect(($this->position)()->corrections[0]->settlements)->toHaveCount(1)
                    ->and(($this->position)()->corrections[0]->settlements[0]->ref)->toBe($refund->refundId)
                    ->and(($this->position)()->duties(CorrectionDuty::SETTLE))->toBe([]);
            }
        } else {
            $outcome = $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded(['amount' => 3000, 'refundedAt' => '2026-12-08T11:30:00.000Z']));
        }

        $receipt = array_diff_key((array) $outcome->receipt, array_flip(['document_id', 'ledger_correction_id', 'ledger_settlement_id', 'ledger_settlement_error']));

        return [$outcome->kind, $receipt, array_column(($this->corrections)(), 'total'), array_column(($this->corrections)(), 'status'), ($this->reviews)()];
    };
    $gateway = $run(false);

    expect($run(true))->toEqual($gateway)
        ->and($gateway[2])->toBe($invoiced ? [-30.0] : [])
        ->and($gateway[1]['refund_payment'] ?? null)->toBe($invoiced ? 'invoice_unpaid' : null);
})->with(['invoiced, unpaid' => true, 'no invoice yet' => false]);

// A cash receipt of 121.00 in the shop that the ledger linked to a bank payment in Fakturoid, on a paid follow-up invoice.
// A non-VAT payer's receipt is of 100.00.
function fakturoidLinkedShopReceipt(object $t, bool $vatPayer = true): object
{
    fakturoidBoot();
    ($t->setUp)($vatPayer, ['advance' => ['scenario' => 'final_on_payment']]);
    $t->s['ledgerOn']['on'] = true;
    $order = $vatPayer ? ($t->order)() : $t->s['orders']->put(fakturoidOrder(['total' => 10000, 'lines' => [fakturoidLine(['taxRate' => '0'])]]));
    $amount = $vatPayer ? 12100 : 10000;
    $proforma = $t->s['proformas']->issue($t->s['connection'], $order, $t->s['client'], \Elcreator\aFinaFakturoid\Proforma\ProformaExporter::MANUAL, 'console');
    $capture = ($t->received)($amount);
    $t->s['ledger']->recognise(fn (string $uuid): ?string => $uuid === $capture->paymentId ? $proforma['variable_symbol'] : null);
    $t->fake->merchant()->bankTransfer($proforma['variable_symbol'], $amount / 100, '2026-12-08');
    $t->s['inboundQueue']->enqueue($t->s['connection'], $proforma['proforma_id']);
    fakturoidWork($t->s);
    fakturoidTravel($t->fake, 7200);

    return $capture;
}

function fakturoidByHand(object $t, string $amount, string $ref = ''): array
{
    return fakturoidRun(new \Elcreator\aFinaFakturoid\Console\RefundCommand(), ['order' => '1001', '--amount' => $amount, '--refunded-on' => '2026-12-08', '--reason' => 'sent back by bank', '--ref' => $ref],
        $t->s['reader'], $t->s['connections'], $t->s['orderRefs'], $t->s['clients'], $t->s['refunds'], $t->s['reviews'], $t->s['settings']);
}

it('asks whether a return recorded in the shop is the refund already made by hand of the linked bank payment, and corrects nothing for a duplicate', function () {
    $capture = fakturoidLinkedShopReceipt($this);
    [$code] = fakturoidByHand($this, '24.20');
    $refund = ($this->returned)(2420);
    $parked = ($this->deliver)($refund);
    $parkedAgain = ($this->deliver)($refund);
    $item = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND));
    $actions = new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']);
    $actions->decide($item[0]->id, ReviewActions::DUPLICATE, 'manager:3', 'the same money');
    $after = ($this->deliver)($refund);

    expect($code)->toBe(0)
        ->and(DB::table('fakturoid_advances')->value('capture_ref'))->toBe($capture->paymentId)
        ->and([$parked->kind, $parkedAgain->kind])->toBe([DeliveryOutcome::PARKED, DeliveryOutcome::PARKED])
        ->and($item)->toHaveCount(1)
        ->and($item[0]->details)->toMatchArray(['by_hand' => true, 'amount_minor' => 2420])
        ->and($after->receipt)->toMatchArray(['skipped' => 'duplicate_resolved'])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->reviews)())->toBe([ReviewRequired::REFUND_NOT_IN_SHOP])
        // The known limit in docs/invoicing.md.
        ->and(($this->position)()->corrections[0]->settlements)->toHaveCount(1)
        ->and(array_map(static fn ($d) => $d->refundId, ($this->position)()->duties(CorrectionDuty::CORRECT)))->toBe([$refund->refundId]);
});

it('takes the return as another refund once a person says both are real', function () {
    fakturoidLinkedShopReceipt($this);
    fakturoidByHand($this, '24.20');
    $refund = ($this->returned)(2420);
    ($this->deliver)($refund);
    $item = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND))[0];
    (new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']))->decide($item->id, ReviewActions::BOTH_REAL, 'manager:3', 'two transfers');
    ($this->deliver)($refund);

    // One invoice takes one correction: the second is a person's, as for a second gateway refund.
    expect(($this->reviews)())->toContain(ReviewRequired::CORRECTION_EXISTS)
        ->and(($this->reviews)())->not->toContain(ReviewRequired::POSSIBLE_DUPLICATE_REFUND)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('does not ask about a return of another amount, nor about a gateway refund of the same amount', function (bool $shop) {
    $capture = fakturoidLinkedShopReceipt($this);
    fakturoidByHand($this, '24.20');
    $e = fakturoidRefunded(['amount' => 2420, 'refundedAt' => '2026-12-08T11:30:00.000Z']);
    // The same linked payment, but of a gateway: its events name their connection.
    $shop ? ($this->deliver)(($this->returned)(3000))
        : $this->s['delivery']->refund($this->s['connection']->id(), new IntegrationEvent($e->event_id, $e->event_type, 1, 'afina', 'payment', $capture->paymentId,
            '0192a4f0-7c1e-7d3a-9b1e-00000000c0c0', $e->occurred_at, $e->recorded_at, $e->correlation_id, null, $e->payload));

    expect(($this->reviews)())->toContain(ReviewRequired::CORRECTION_EXISTS)
        ->and(($this->reviews)())->not->toContain(ReviewRequired::POSSIBLE_DUPLICATE_REFUND);
})->with(['another amount' => true, 'a gateway refund' => false]);

it('still repeats a refund by hand after its return was recorded in the shop, and refuses another one', function () {
    fakturoidLinkedShopReceipt($this);
    [$first] = fakturoidByHand($this, '121.00');
    ($this->returned)(12100);
    [$again] = fakturoidByHand($this, '121.00');
    [$other, $out] = fakturoidByHand($this, '10.00');

    expect([$first, $again, $other])->toBe([0, 0, 1])
        ->and($out)->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and(($this->corrections)())->toHaveCount(1);
});

it('checks what is left again for a refund by hand that never completed', function (Fault $fault, string $status) {
    fakturoidLinkedShopReceipt($this);
    $this->fake->inject($fault, 'POST', 'accounts/*/invoices.json');
    [$first] = fakturoidByHand($this, '96.80');
    $row = DB::table(RefundLog::TABLE)->first();
    // Another refund, of another amount, takes a part of what the unfinished one counted on.
    ($this->returned)(3000);
    [$retry, $out] = fakturoidByHand($this, '96.80');

    expect($first)->toBe(1)
        ->and($row->status)->toBe($status)
        ->and($retry)->toBe(1)
        ->and($out)->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and(($this->corrections)())->toBe([]);
})->with([
    'pending' => [fn () => Fault::serverError(), RefundLog::PENDING],
    'under review' => [fn () => Fault::refused('correction_id', 'has already been corrected'), RefundLog::REVIEW],
]);

// A return recorded in the shop that asks whether it repeats a refund by hand; `$action` decides it, null leaves it open.
function fakturoidReturnAsked(object $t, int $amount, string $row, ?string $action = ReviewActions::DUPLICATE): void
{
    ($t->deliver)(($t->returned)($amount, $row));
    $items = array_values(array_filter($t->s['reviews']->open($t->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND));
    expect($items)->toHaveCount(1);

    if ($action !== null) {
        (new ReviewActions($t->s['reviews'], $t->s['refundLog'], $t->s['allocations'], $t->s['adoptions']))->decide($items[0]->id, $action, 'manager:3', 'checked');
    }
}

// Of 121.00: 24.20 sent back by hand and recorded in the shop leaves 96.80 once a person says it is the same money.
it('counts a return a person called a duplicate once in what is left to refund by hand', function (?string $action, string $over, string $left) {
    fakturoidLinkedShopReceipt($this);
    fakturoidByHand($this, '24.20');
    fakturoidReturnAsked($this, 2420, '12', $action);
    [, $refused] = fakturoidByHand($this, $over);
    [, $taken] = fakturoidByHand($this, $left);

    // One invoice takes one correction, so the refund within the limit is a person's.
    expect($refused)->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and($taken)->not->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and($taken)->toContain(ReviewRequired::CORRECTION_EXISTS);
})->with(['a duplicate' => [ReviewActions::DUPLICATE, '96.81', '96.80'], 'both real' => [ReviewActions::BOTH_REAL, '72.61', '72.60'], 'not decided yet' => [null, '72.61', '72.60']]);

it('takes back no more duplicates than there are refunds by hand of that amount', function (array $refs) {
    fakturoidLinkedShopReceipt($this);

    foreach ($refs as $ref) {
        fakturoidByHand($this, '24.20', $ref);
    }

    fakturoidReturnAsked($this, 2420, '12');
    fakturoidReturnAsked($this, 2420, '13');
    [, $refused] = fakturoidByHand($this, '72.61');
    [, $taken] = fakturoidByHand($this, '72.60');

    // Two refunds of 24.20 either way: two by hand recorded in the shop, or one by hand and one more in the shop.
    expect($refused)->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and($taken)->not->toContain(OrderRefused::REFUND_EXCEEDS_BANK);
})->with(['two by hand, both recorded' => [['TX-1', 'TX-2']], 'one by hand, two returns' => [['TX-1']]]);

it('completes an unfinished refund by hand once its return in the shop is called a duplicate of it', function () {
    fakturoidLinkedShopReceipt($this);
    $this->fake->inject(Fault::refused('correction_id', 'has already been corrected'), 'POST', 'accounts/*/invoices.json');
    fakturoidByHand($this, '121.00');
    fakturoidReturnAsked($this, 12100, '12', null);
    [, $undecided] = fakturoidByHand($this, '121.00');
    $before = ($this->corrections)();
    $item = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND))[0];
    (new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']))->decide($item->id, ReviewActions::DUPLICATE, 'manager:3', 'the same money');
    [$code] = fakturoidByHand($this, '121.00');

    expect($undecided)->toContain(OrderRefused::REFUND_EXCEEDS_BANK)
        ->and($before)->toBe([])
        ->and($code)->toBe(0)
        ->and(array_column(($this->corrections)(), 'total'))->toBe([-121.0]);
});

// The full refund of a non-VAT payer cancels the invoice; 29.00 of a second bank transfer stays to be refunded.
it('asks about a return recorded in the shop also when the refund by hand cancelled the invoice', function (string $action) {
    fakturoidLinkedShopReceipt($this, false);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(2900, '0192a4f0-7c1e-7d3a-9b1e-00000000c0de', 'fakturoid')];
    [$code] = fakturoidByHand($this, '100.00');
    $status = DB::table(RefundLog::TABLE)->value('status');
    $refund = ($this->returned)(10000);
    $parked = ($this->deliver)($refund);
    $item = array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()), static fn ($r) => $r->code === ReviewRequired::POSSIBLE_DUPLICATE_REFUND));

    expect([$code, $status, $parked->kind])->toBe([0, RefundLog::CANCELLED, DeliveryOutcome::PARKED])
        ->and($item)->toHaveCount(1)
        ->and($item[0]->details)->toMatchArray(['by_hand' => true, 'amount_minor' => 10000]);

    (new ReviewActions($this->s['reviews'], $this->s['refundLog'], $this->s['allocations'], $this->s['adoptions']))->decide($item[0]->id, $action, 'manager:3', 'checked');
    $after = ($this->deliver)($refund);
    [, $out] = fakturoidByHand($this, '29.00');

    expect($after->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($after->receipt)->toHaveKey($action === ReviewActions::DUPLICATE ? 'skipped' : 'cancelled')
        ->and($this->fake->calls('POST', 'accounts/*/invoices/*/fire.json'))->toHaveCount(1)
        ->and(($this->corrections)())->toBe([])
        // Once for a duplicate, so the second transfer is left; both real, more went back than the transfers brought.
        ->and(str_contains($out, OrderRefused::REFUND_EXCEEDS_BANK))->toBe($action === ReviewActions::BOTH_REAL);
})->with(['a duplicate' => ReviewActions::DUPLICATE, 'both real' => ReviewActions::BOTH_REAL]);
