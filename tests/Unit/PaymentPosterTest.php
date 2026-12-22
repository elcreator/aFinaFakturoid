<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Payments\PaymentIntent;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidExport($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->order = $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    // The invoice exists before the captures arrive (manual trigger), so each capture is only a payment.
    $this->issue = fn () => $this->s['exporter']->export($this->s['connection'], $this->order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured($o));
    $this->invoice = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0];
    $this->intents = fn () => DB::table(PaymentIntents::TABLE)->orderBy('id')->get()->map(fn ($r) => [$r->fact_ref, $r->status, $r->payment_id === null ? null : (int) $r->payment_id])->all();
    $this->paidByHand = function (string $amount, string $paidOn): int {
        $invoice = ($this->invoice)();

        return (int) $this->fake->handle('POST', "https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices/{$invoice['id']}/payments.json", fakturoidFakeHeaders($this->fake),
            (string) json_encode(['amount' => $amount, 'paid_on' => $paidOn]))->data()['id'];
    };
});

it('claims the captures of one Finance payment under a named lock held for the claim only', function () {
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000e9';
    $claim = fn (string $fact) => $this->s['intents']->claim($this->s['connection'], 777, 6050, 9100, $finance, 'CZK', '2026-12-08', $fact, 'key-' . $fact);
    DB::enableQueryLog();

    $a = $claim('a');
    $b = $claim('b');
    $c = $claim('c');
    $locked = array_values(array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'fakturoid_locks') && str_starts_with(strtolower($q['query']), 'select')));
    DB::disableQueryLog();

    expect([$a->amountMinor, $b->amountMinor, $c])->toBe([6050, 3050, null])
        ->and($locked)->toHaveCount(3)
        ->and($locked[0]['bindings'])->toContain(PaymentIntents::lockName($finance))
        ->and(DB::table('fakturoid_locks')->pluck('name')->all())->toBe(['afinafakturoid:finance-payment:' . $finance])
        ->and(DB::transactionLevel())->toBe(0)
        ->and(fakturoidCatch(fn () => \Elcreator\aFinaFakturoid\Support\Locks::hold(DB::connection(), 'x')))->toBeInstanceOf(\LogicException::class);
});

it('shares a Finance payment between connections: two allocations in two connections claim what is left once', function () {
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000f9';
    $second = fakturoidConnection($this->s, ['account_slug' => 'second-shop'], null, 'live', 'second-shop', false);

    $a = $this->s['intents']->claim($this->s['connection'], 501, 5000, 5000, $finance, 'CZK', '2026-12-08', 'fact-x:1001', 'key-a');
    $b = $this->s['intents']->claim($second, 601, 5000, 5000, $finance, 'CZK', '2026-12-08', 'fact-x:1002', 'key-b');

    expect($a->amountMinor)->toBe(5000)
        ->and($b)->toBeNull()
        ->and((int) DB::table(PaymentIntents::TABLE)->whereIn('status', ['pending', 'posted'])->sum('amount_minor'))->toBe(5000);
});

it('retries a refused intent at what is left of its payment under the lock, or voids it when nothing is', function () {
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000f8';
    $claim = fn (string $fact, int $amount) => $this->s['intents']->claim($this->s['connection'], 501, $amount, 5000, $finance, 'CZK', '2026-12-08', $fact, 'key-' . $fact);

    $this->s['intents']->fail($claim('a', 5000));
    $b = $claim('b', 3000);
    $retried = $claim('a', 5000);
    $this->s['intents']->fail($retried);
    DB::table(PaymentIntents::TABLE)->where('fact_ref', 'b')->update(['amount_minor' => 5000]);
    $voided = $claim('a', 5000);

    expect($b->amountMinor)->toBe(3000)
        ->and([$retried->status, $retried->amountMinor])->toBe(['pending', 2000])
        ->and($voided->status)->toBe(PaymentIntents::VOID);
});

it('sends a refused payment retried at another amount under an operation key carrying that amount', function () {
    $receipt = ($this->issue)();
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000f7';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(6050, $finance)];
    $key = InvoiceIssuer::key('afinafakturoid/' . $this->s['connection']->id() . '/payment.create/' . $receipt['invoice_id'] . '/fact-fact-1');
    $this->s['intents']->fail($this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 6050, 6050, $finance, 'CZK', '2026-12-08', 'fact-1', $key));
    $this->s['intents']->claim($this->s['connection'], 777, 2000, 6050, $finance, 'CZK', '2026-12-08', 'fact-other', 'key-other');

    $outcome = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050, 'entityId' => $finance]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn ($p) => (string) $p['amount'], ($this->invoice)()['payments']))->toBe(['40.5'])
        ->and(DB::table('afina_operations')->where('scope', 'fakturoid.payment.write')->pluck('idempotency_key')->all())->toBe([$key . '/amount-4050']);
});

it('reads the claimed sum without a row lock, which PostgreSQL refuses on an aggregate', function () {
    DB::enableQueryLog();
    $this->s['intents']->claim($this->s['connection'], 501, 5000, 5000, '0192a4f0-7c1e-7d3a-9b1e-0000000000f6', 'CZK', '2026-12-08', 'a', 'key-a');
    $sums = array_values(array_filter(DB::getQueryLog(), fn (array $q) => str_contains(strtolower($q['query']), 'sum(')));
    DB::disableQueryLog();

    expect($sums)->toHaveCount(1)
        ->and(strtolower($sums[0]['query']))->not->toContain('for update');
});

it('lowers an attempt never sent to what is left after a refund, under a new key', function () {
    $receipt = ($this->issue)();
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000f5';
    $key = InvoiceIssuer::key('afinafakturoid/' . $this->s['connection']->id() . '/payment.create/' . $receipt['invoice_id'] . '/fact-fact-1');
    // The intent was stored, then the process stopped before sending; a refund followed.
    $this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 5000, 5000, $finance, 'CZK', '2026-12-08', 'fact-1', $key);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(5000, $finance, refunded: 3000)];

    $outcome = ($this->deliver)(['factId' => 'fact-1', 'amount' => 5000, 'entityId' => $finance]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn ($p) => (string) $p['amount'], ($this->invoice)()['payments']))->toBe(['20'])
        ->and(DB::table('afina_operations')->where('scope', 'fakturoid.payment.write')->pluck('idempotency_key')->all())
        ->toEqualCanonicalizing([$key . '/amount-5000', $key . '/amount-2000'])
        ->and(($this->intents)())->toBe([['fact-1', 'posted', $outcome->receipt['payment_id']]]);
});

it('recovers an attempt that may have landed at its original amount despite a later refund', function () {
    ($this->issue)();
    $finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000f4';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(5000, $finance)];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)(['factId' => 'fact-1', 'amount' => 5000, 'entityId' => $finance]);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(5000, $finance, refunded: 3000)];
    fakturoidTravel($this->fake, 400);
    $found = ($this->deliver)(['factId' => 'fact-1', 'amount' => 5000, 'entityId' => $finance]);

    expect($found->receipt)->toMatchArray(['payment_adopted' => true])
        ->and(array_map(fn ($p) => (string) $p['amount'], ($this->invoice)()['payments']))->toBe(['50']);
});

it('records the intent before sending: after a crash between the two, the next delivery sends exactly one payment', function () {
    $receipt = ($this->issue)();
    $key = InvoiceIssuer::key('afinafakturoid/' . $this->s['connection']->id() . '/payment.create/' . $receipt['invoice_id'] . '/fact-fact-1');
    // The process died right after the intent was committed.
    $this->s['intents']->open($this->s['connection'], $receipt['invoice_id'], 12100, 'CZK', '2026-12-08', 'fact-1', $key);

    $outcome = ($this->deliver)(['factId' => 'fact-1']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoice)()['payments'])->toHaveCount(1)
        ->and(($this->intents)())->toBe([['fact-1', 'posted', $outcome->receipt['payment_id']]]);
});

it('binds the payment a lost answer created to its intent, without posting it again', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    $lost = ($this->deliver)(['factId' => 'fact-1']);
    $pending = ($this->intents)();
    fakturoidTravel($this->fake, 30);
    $early = ($this->deliver)(['factId' => 'fact-1']);
    fakturoidTravel($this->fake, 400);
    $found = ($this->deliver)(['factId' => 'fact-1']);
    $payments = ($this->invoice)()['payments'];

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($pending)->toBe([['fact-1', 'pending', null]])
        ->and($payments)->toHaveCount(1)
        ->and($found->receipt)->toMatchArray(['payment_id' => $payments[0]['id'], 'payment_adopted' => true])
        ->and(($this->intents)())->toBe([['fact-1', 'posted', $payments[0]['id']]]);
});

it('never guesses between two equal captures of the same day whose answers were lost: a review, nothing bound', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json', 2);

    ($this->deliver)(['factId' => 'fact-a', 'amount' => 6050]);
    ($this->deliver)(['factId' => 'fact-b', 'amount' => 6050]);
    $early = ($this->deliver)(['factId' => 'fact-b', 'amount' => 6050]);
    fakturoidTravel($this->fake, 400);
    $b = ($this->deliver)(['factId' => 'fact-b', 'amount' => 6050]);
    $a = ($this->deliver)(['factId' => 'fact-a', 'amount' => 6050]);

    expect($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and([$a->receipt['review'] ?? null, $b->receipt['review'] ?? null])->toBe(['IN_DOUBT_AMBIGUOUS', 'IN_DOUBT_AMBIGUOUS'])
        ->and(($this->invoice)()['payments'])->toHaveCount(2)
        ->and(($this->intents)())->toBe([['fact-a', 'pending', null], ['fact-b', 'pending', null]]);
});

it('does not take an equal payment recorded after the send window for a write that never landed', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    // The answer was lost and the write did not land after all.
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) ($this->invoice)()['id']]['payments'] = [];
    fakturoidTravel($this->fake, 400);
    ($this->paidByHand)('60.50', '2026-12-08');
    $outcome = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($outcome->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->invoice)()['payments'])->toHaveCount(1)
        ->and(($this->intents)())->toBe([['fact-1', 'pending', null]]);
});

it('posts each capture of one payment without fact ids once, keyed by its event', function () {
    ($this->issue)();
    $first = ['factId' => null, 'providerRef' => 'ch_same', 'amount' => 4000, 'eventId' => '0192a4f0-0000-7000-8000-0000000000f1'];
    $second = ['factId' => null, 'providerRef' => 'ch_same', 'amount' => 4000, 'eventId' => '0192a4f0-0000-7000-8000-0000000000f2'];

    $a = ($this->deliver)($first);
    $b = ($this->deliver)($second);
    $writes = count($this->fake->calls('POST'));
    $again = ($this->deliver)($first);

    expect(($this->invoice)()['payments'])->toHaveCount(2)
        ->and($a->receipt['payment_id'])->not->toBe($b->receipt['payment_id'])
        ->and($again->receipt['payment_id'])->toBe($a->receipt['payment_id'])
        ->and(count($this->fake->calls('POST')))->toBe($writes)
        ->and(array_column(($this->intents)(), 0))->toBe(['event-0192a4f0-0000-7000-8000-0000000000f1', 'event-0192a4f0-0000-7000-8000-0000000000f2']);
});

it('adopts no equal payment inside the send window, and reviews once its own write landed next to it', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $invoiceId = (string) ($this->invoice)()['id'];
    // The write is still in flight: it is not on the invoice yet.
    $ours = $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][$invoiceId]['payments'];
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][$invoiceId]['payments'] = [];
    fakturoidTravel($this->fake, 30);
    ($this->paidByHand)('60.50', '2026-12-08');
    $inWindow = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][$invoiceId]['payments'][] = $ours[0];
    fakturoidTravel($this->fake, 400);
    $after = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($inWindow->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($after->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->invoice)()['payments'])->toHaveCount(2)
        ->and(($this->intents)())->toBe([['fact-1', 'pending', null]]);
});

it('raises a review instead of adopting when an equal payment appeared next to the lost one', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    ($this->paidByHand)('60.50', '2026-12-08');
    fakturoidTravel($this->fake, 400);
    $outcome = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($outcome->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->intents)())->toBe([['fact-1', 'pending', null]]);
});

it('adopts nothing after a lost answer when the only equal payment has no created_at', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)(['factId' => 'fact-1']);
    $invoiceId = ($this->invoice)()['id'];
    unset($this->fake->state()->accounts['demo-shop']['invoices'][(string) $invoiceId]['payments'][0]['created_at']);
    fakturoidTravel($this->fake, 400);
    $outcome = ($this->deliver)(['factId' => 'fact-1']);

    expect($outcome->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->intents)())->toBe([['fact-1', 'pending', null]]);
});

it('raises IN_DOUBT_AMBIGUOUS on a paid invoice with two equal payments instead of picking one', function () {
    ($this->issue)();
    ($this->paidByHand)('60.50', '2026-12-08');
    ($this->paidByHand)('60.50', '2026-12-08');

    $outcome = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($outcome->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->intents)())->toBe([['fact-1', 'failed', null]]);
});

it('adopts a matching payment on an invoice that is already paid, and raises ALREADY_PAID when none matches', function () {
    ($this->issue)();
    $byHand = ($this->paidByHand)('121.00', '2026-12-08');

    $adopted = ($this->deliver)(['factId' => 'fact-1']);
    $refused = ($this->deliver)(['factId' => 'fact-2', 'amount' => 500]);

    expect($adopted->receipt)->toMatchArray(['payment_id' => $byHand, 'payment_adopted' => true])
        ->and($refused->receipt['review'])->toBe('ALREADY_PAID')
        ->and(($this->invoice)()['payments'])->toHaveCount(1)
        ->and(($this->intents)())->toBe([['fact-1', 'posted', $byHand], ['fact-2', 'failed', null]]);
});

it('refuses a capture in another currency than the invoice permanently', function () {
    ($this->issue)();

    $outcome = ($this->deliver)(['currency' => 'EUR', 'amount' => 484]);

    expect([$outcome->kind, $outcome->code, $outcome->remedy])->toBe([DeliveryOutcome::PERMANENT, 'currency_mismatch', 'aFinaFakturoid::global.remedy_currency_mismatch'])
        ->and(($this->invoice)()['payments'])->toBe([])
        ->and(($this->intents)())->toBe([]);
});

it('tells the inbound side which Fakturoid payments are its own (rule 3)', function () {
    $receipt = ($this->issue)();
    $intent = $this->s['intents']->open($this->s['connection'], $receipt['invoice_id'], 12100, 'CZK', '2026-12-08', 'fact-1', 'k-1');
    $id = $this->s['connection']->id();

    expect($this->s['intents']->own($id, $receipt['invoice_id'], 777, 5000, 'CZK', '2026-12-08'))->toBeFalse()
        ->and($this->s['intents']->own($id, $receipt['invoice_id'], 778, 12100, 'CZK', '2026-12-08'))->toBeTrue()
        ->and($this->s['intents']->find($id, 'k-1')->paymentId)->toBe(778)
        ->and($this->s['intents']->own($id, $receipt['invoice_id'], 778, 1, 'EUR', '2000-01-01'))->toBeTrue()
        ->and($this->s['intents']->bind($intent, 779))->toBeFalse();
});

it('adopts the payment the inbound side bound to the intent first, without posting', function () {
    $receipt = ($this->issue)();
    $byHand = ($this->paidByHand)('121.00', '2026-12-08');
    $key = InvoiceIssuer::key('afinafakturoid/' . $this->s['connection']->id() . '/payment.create/' . $receipt['invoice_id'] . '/fact-fact-1');
    $this->s['intents']->open($this->s['connection'], $receipt['invoice_id'], 12100, 'CZK', '2026-12-08', 'fact-1', $key);
    $this->s['intents']->own($this->s['connection']->id(), $receipt['invoice_id'], $byHand, 12100, 'CZK', '2026-12-08');
    $posts = count($this->fake->calls('POST'));

    $outcome = ($this->deliver)(['factId' => 'fact-1']);

    expect($outcome->receipt['payment_id'])->toBe($byHand)
        ->and($this->fake->calls('POST'))->toHaveCount($posts);
});

it('posts the payment as before while the export_unended_at migration has not run', function () {
    ($this->issue)();
    Schema::table(PaymentIntents::TABLE, static function (Blueprint $table): void {
        $table->dropIndex(['export_unended_at']);
        $table->dropColumn('export_unended_at');
    });

    $outcome = ($this->deliver)(['factId' => 'fact-1']);
    $intent = PaymentIntent::fromRow(DB::table(PaymentIntents::TABLE)->first());
    $this->s['intents']->exportUnended($intent);
    $this->s['intents']->deferExport($intent);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoice)()['payments'])->toHaveCount(1)
        ->and(($this->intents)())->toBe([['fact-1', 'posted', $outcome->receipt['payment_id']]])
        ->and($this->s['intents']->unendedExports(10))->toBe([])
        ->and($this->s['intents']->endExport($intent, static fn () => throw new \LogicException('nothing to end')))->toBeFalse();
});
