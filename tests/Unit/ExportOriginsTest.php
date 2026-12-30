<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Payments\ExportOrigins;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ACC-07fk-b: the shop's payments posted to Fakturoid are recorded in aFina's ExternalOrigins.

if (!class_exists(ExternalOrigins::class)) {
    it('needs an aFina with ExternalOrigins')->skip('this aFina has no Finance\\External');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidExport($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->order = $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->issue = fn () => $this->s['exporter']->export($this->s['connection'], $this->order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->finance = '0192a4f0-7c1e-7d3a-9b1e-00000000a701';
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $this->finance)];
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured($o + ['factId' => 'fact-1', 'entityId' => $this->finance]));
    $this->payments = fn () => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))[0]['payments'];
    $this->origins = fn () => DB::table(ExternalOrigins::TABLE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    $this->state = fn () => array_map(static fn (array $r) => $r['state'], ($this->origins)());
    $this->kernel = new ExternalOrigins();
    $this->own = fn (int|string $paymentId) => $this->kernel->isOwnExport('live', $this->s['connection']->id(), $this->s['connection']->accountKey(), 'payment', (string) $paymentId);
    $this->open = fn (int $amount) => $this->kernel->openAttempt('live', $this->s['connection']->id(), $this->s['connection']->accountKey(), 'payment',
        [new OrderIdentity('live', FAKTUROID_TEST_SOURCE, '1001')], new Money($amount, 'CZK'));
});

it('records a gateway capture posted to Fakturoid as aFina\'s confirmed export, and a repeat changes nothing', function () {
    ($this->issue)();

    $outcome = ($this->deliver)();
    $before = ($this->origins)();
    fakturoidTravel($this->fake, 60);
    ($this->deliver)();
    [$payment] = ($this->payments)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($before)->toHaveCount(1)
        ->and($before[0])->toMatchArray(['environment' => 'live', 'connection_id' => $this->s['connection']->id(), 'organization' => $this->s['connection']->accountKey(),
            'origin' => 'afina', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $this->finance, 'remote_kind' => 'payment',
            'remote_id' => (string) $payment['id'], 'commerce_source' => FAKTUROID_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001',
            'currency' => 'CZK'])
        ->and((int) $before[0]['amount_minor'])->toBe(12100)
        ->and(($this->origins)())->toBe($before)
        ->and(($this->own)($payment['id']))->toBeTrue()
        ->and($this->kernel->crossed($this->s['connection']->id(), $this->finance))->toBeTrue()
        ->and(($this->open)(12100))->toBeFalse();
});

it('leaves a refused payment\'s export failed, and opens it again when the capture is retried', function () {
    ($this->issue)();
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)();
    $refused = ($this->state)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)();
    $retried = ($this->state)();

    expect($refused)->toBe(['failed'])
        ->and(($this->payments)())->toHaveCount(1)
        ->and($retried)->toBe(['attempt'])
        ->and(($this->open)(12100))->toBeTrue();
});

it('keeps an export in doubt open until the recovery read finds the payment, then confirms it', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    $lost = ($this->deliver)();
    $doubt = ($this->state)();
    $open = ($this->open)(12100);
    fakturoidTravel($this->fake, 30);
    ($this->deliver)();
    $early = ($this->state)();
    fakturoidTravel($this->fake, 400);
    $found = ($this->deliver)();
    [$payment] = ($this->payments)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and([$doubt, $open, $early])->toBe([['attempt'], true, ['attempt']])
        ->and($found->receipt)->toMatchArray(['payment_id' => $payment['id'], 'payment_adopted' => true])
        ->and(($this->origins)()[0])->toMatchArray(['state' => 'confirmed', 'remote_id' => (string) $payment['id']])
        ->and(($this->own)($payment['id']))->toBeTrue()
        ->and(($this->open)(12100))->toBeFalse();
});

it('ends an export the recovery read proves absent: sent again it is confirmed, refunded meanwhile it stays failed', function (bool $refunded) {
    $receipt = ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');

    ($this->deliver)();
    $doubt = ($this->state)();
    // The write did not stay: the recovery read finds nothing once the window has passed.
    $this->fake->merchant()->removePayment($receipt['invoice_id'], ($this->payments)()[0]['id']);
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $this->finance, refunded: $refunded ? 12100 : 0)];
    fakturoidTravel($this->fake, 400);
    $outcome = ($this->deliver)();

    expect($doubt)->toBe(['attempt'])
        ->and(($this->payments)())->toHaveCount($refunded ? 0 : 1)
        ->and(($this->state)())->toBe([$refunded ? 'failed' : 'confirmed'])
        ->and($outcome->receipt['payment_skipped'] ?? null)->toBe($refunded ? 'refunded' : null)
        ->and(($this->open)(12100))->toBeFalse();
})->with(['sent again' => false, 'refunded meanwhile' => true]);

it('fails the export of a payment Fakturoid could not be reached for, as nothing was sent', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices/*/payments.json');

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->state)())->toBe(['failed'])
        ->and(($this->open)(12100))->toBeFalse();
});

it('records the payment the inbound side bound to the intent first, with its order and amount', function () {
    $receipt = ($this->issue)();
    $byHand = (int) $this->fake->handle('POST', "https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices/{$receipt['invoice_id']}/payments.json", fakturoidFakeHeaders($this->fake),
        (string) json_encode(['amount' => '121.00', 'paid_on' => '2026-12-08']))->data()['id'];
    $key = InvoiceIssuer::key('afinafakturoid/' . $this->s['connection']->id() . '/payment.create/' . $receipt['invoice_id'] . '/fact-fact-1');
    $this->s['intents']->open($this->s['connection'], $receipt['invoice_id'], 12100, 'CZK', '2026-12-08', 'fact-1', $key);
    $this->s['intents']->own($this->s['connection']->id(), $receipt['invoice_id'], $byHand, 12100, 'CZK', '2026-12-08');

    ($this->deliver)();

    expect(($this->origins)())->toHaveCount(1)
        ->and(($this->origins)()[0])->toMatchArray(['state' => 'confirmed', 'local_ref' => $this->finance, 'remote_id' => (string) $byHand, 'order_local_id' => '1001'])
        ->and((int) ($this->origins)()[0]['amount_minor'])->toBe(12100);
});

it('records the one equal payment adopted on an invoice that is already paid', function () {
    $receipt = ($this->issue)();
    $byHand = (int) $this->fake->handle('POST', "https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices/{$receipt['invoice_id']}/payments.json", fakturoidFakeHeaders($this->fake),
        (string) json_encode(['amount' => '121.00', 'paid_on' => '2026-12-08']))->data()['id'];

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toMatchArray(['payment_id' => $byHand, 'payment_adopted' => true])
        ->and(($this->origins)()[0])->toMatchArray(['state' => 'confirmed', 'remote_id' => (string) $byHand])
        ->and(($this->own)($byHand))->toBeTrue();
});

it('keeps one export per Fakturoid payment when one Finance payment is posted by several captures', function () {
    ($this->issue)();

    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $refusedSecond = ($this->state)();
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $payments = ($this->payments)();
    $second = (int) DB::table(PaymentIntents::TABLE)->orderByDesc('id')->value('id');
    $origins = ($this->origins)();

    expect($payments)->toHaveCount(2)
        ->and($refusedSecond)->toBe(['confirmed', 'failed'])
        ->and(array_map(static fn (array $r) => [$r['local_ref'], $r['state'], $r['remote_id']], $origins))->toBe([
            [$this->finance, 'confirmed', (string) $payments[0]['id']],
            [$this->finance . '/intent-' . $second, 'confirmed', (string) $payments[1]['id']],
        ])
        ->and(($this->own)($payments[0]['id']))->toBeTrue()
        ->and(($this->own)($payments[1]['id']))->toBeTrue();
});

it('records the bare uuid for a first payment posted before origins were, when a later capture is exported', function () {
    ($this->issue)();
    $this->s['exportOrigins']['on'] = false;
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->s['exportOrigins']['on'] = true;

    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $payments = ($this->payments)();
    $second = (int) DB::table(PaymentIntents::TABLE)->orderByDesc('id')->value('id');

    expect($payments)->toHaveCount(2)
        ->and(array_map(static fn (array $r) => [$r['local_ref'], $r['state'], $r['remote_id']], ($this->origins)()))->toBe([
            [$this->finance, 'confirmed', (string) $payments[0]['id']],
            [$this->finance . '/intent-' . $second, 'confirmed', (string) $payments[1]['id']],
        ])
        ->and($this->kernel->crossed($this->s['connection']->id(), $this->finance))->toBeTrue()
        ->and(($this->own)($payments[0]['id']))->toBeTrue();
});

it('records the bare uuid as failed for a first payment refused before origins were, and its own retry opens it', function () {
    ($this->issue)();
    $this->s['exportOrigins']['on'] = false;
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->s['exportOrigins']['on'] = true;

    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $backfilled = array_map(static fn (array $r) => [$r['local_ref'], $r['state']], ($this->origins)());
    $crossed = $this->kernel->crossed($this->s['connection']->id(), $this->finance);
    $open = ($this->open)(6050);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $second = (int) DB::table(PaymentIntents::TABLE)->orderByDesc('id')->value('id');

    expect($backfilled)->toBe([[$this->finance, 'failed'], [$this->finance . '/intent-' . $second, 'confirmed']])
        // aFina 0.1.96 no longer counts a failed export as crossed.
        ->and([$crossed, $open])->toBe([!class_exists(\Elcreator\aFina\Documents\Corrections\MirroredRefunds::class), false])
        ->and(DB::table(ExternalOrigins::TABLE)->where('local_ref', $this->finance)->value('state'))->toBe('attempt')
        ->and(($this->open)(6050))->toBeTrue();
});

// The first capture's answer is lost before origins are recorded; a later capture then exports.
$lostFirst = function (object $t, Fault $fault): void {
    ($t->issue)();
    $t->s['exportOrigins']['on'] = false;
    $t->fake->inject($fault, 'POST', 'accounts/*/invoices/*/payments.json');
    ($t->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $t->s['exportOrigins']['on'] = true;
};
$bare = static fn (object $t): ?string => DB::table(ExternalOrigins::TABLE)->where('local_ref', $t->finance)->value('state');

it('backfills a first payment in doubt as an open attempt, which its own delivery ends', function (bool $landed) use ($lostFirst, $bare) {
    $lostFirst($this, $landed ? Fault::timeoutAfterWrite() : Fault::serverError());
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050, 'capturedAt' => '2026-12-07T10:00:00.000Z']);
    $open = [$bare($this), ($this->open)(6050), $this->kernel->crossed($this->s['connection']->id(), $this->finance)];
    // Known absent and refused at once: the read ends the attempt, and so does the refusal.
    $landed || $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    fakturoidTravel($this->fake, 600);
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($open)->toBe(['attempt', true, true])
        ->and($bare($this))->toBe($landed ? 'confirmed' : 'failed')
        ->and(($this->open)(6050))->toBeFalse();
})->with(['it landed' => true, 'it did not' => false]);

it('backfills also on an aFina that cannot tell its exports by payment yet (0.1.82, 0.1.83)', function (?Fault $fault, string $state) use ($bare) {
    ($this->issue)();
    $this->s['exportOrigins']['on'] = false;
    $fault === null || $this->fake->inject($fault, 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    // ExternalOrigins without exportedTo().
    $this->s['exportOrigins']['object'] = new class ($this->kernel) {
        public function __construct(private readonly ExternalOrigins $kernel)
        {
        }

        public function exporting(mixed ...$a): mixed
        {
            return $this->kernel->exporting(...$a);
        }

        public function exported(mixed ...$a): mixed
        {
            return $this->kernel->exported(...$a);
        }

        public function failed(mixed ...$a): mixed
        {
            return $this->kernel->failed(...$a);
        }

        public function isOwnExport(mixed ...$a): bool
        {
            return $this->kernel->isOwnExport(...$a);
        }

        public function crossed(mixed ...$a): bool
        {
            return $this->kernel->crossed(...$a);
        }
    };
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050, 'capturedAt' => '2026-12-07T10:00:00.000Z']);
    $first = $bare($this);
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050, 'capturedAt' => '2026-12-07T10:00:00.000Z']);

    expect([$first, $bare($this)])->toBe([$state, $state]);
})->with(['posted' => [null, 'confirmed'], 'in doubt' => [Fault::timeoutAfterWrite(), 'attempt'], 'refused' => [Fault::refused('amount', 'is not valid'), 'failed']]);

it('backfills the first payment with its own order when the payment is split over several', function (Fault $fault, string $state) use ($lostFirst, $bare) {
    $other = $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $this->s['exporter']->export($this->s['connection'], $other, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $lostFirst($this, $fault);
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050, 'orderId' => '1002']);
    $second = (int) DB::table(PaymentIntents::TABLE)->orderByDesc('id')->value('id');
    $row = static fn (string $ref) => DB::table(ExternalOrigins::TABLE)->where('local_ref', $ref)->value('order_local_id');

    expect($bare($this))->toBe($state)
        ->and([$row($this->finance), $row($this->finance . '/intent-' . $second)])->toBe(['1001', '1002'])
        // Its lost payment on the first order's invoice waits for a person.
        ->and(($this->open)(6050))->toBe($state === 'attempt');
})->with(['in doubt' => [Fault::timeoutAfterWrite(), 'attempt'], 'refused' => [Fault::refused('amount', 'is not valid'), 'failed']]);

it('turns the failed row an earlier version wrote for a first payment in doubt into an open attempt', function () use ($lostFirst, $bare) {
    $lostFirst($this, Fault::timeoutAfterWrite());
    $c = $this->s['connection'];
    // What 0.1.29 and 0.1.30 wrote.
    $this->kernel->exporting('live', $c->id(), $c->accountKey(), 'payment', $this->finance, 'payment', new OrderIdentity('live', FAKTUROID_TEST_SOURCE, '1001'), new Money(6050, 'CZK'));
    $this->kernel->failed('live', $c->id(), 'payment', $this->finance);
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050, 'capturedAt' => '2026-12-07T10:00:00.000Z']);

    expect($bare($this))->toBe('attempt')->and(($this->open)(6050))->toBeTrue();
});

it('confirms the open attempt of a first payment the inbound side bound meanwhile, when a later capture is exported', function () use ($lostFirst, $bare) {
    $lostFirst($this, Fault::timeoutAfterWrite());
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 3000, 'capturedAt' => '2026-12-07T10:00:00.000Z']);
    $before = $bare($this);
    $first = $this->s['intents']->firstOf($this->s['connection']->id(), $this->finance);
    $landed = array_values(array_filter(($this->payments)(), static fn (array $p) => (float) $p['amount'] === 60.5))[0];
    $this->s['intents']->bind($first, (int) $landed['id']);
    ($this->deliver)(['factId' => 'fact-3', 'amount' => 3050, 'capturedAt' => '2026-12-06T10:00:00.000Z']);

    expect($before)->toBe('attempt')->and($bare($this))->toBe('confirmed')
        ->and(($this->own)($landed['id']))->toBeTrue();
});

it('keeps the backfill failed when an earlier send is proven absent and the next one was not sent', function () use ($lostFirst, $bare) {
    $lostFirst($this, Fault::serverError());
    $this->s['exportOrigins']['on'] = false;
    fakturoidTravel($this->fake, 600);
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->s['exportOrigins']['on'] = true;
    $first = DB::table(PaymentIntents::TABLE)->first();
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    // Its first send left `sent_at`; the operation tells that nothing stands.
    expect([$first->status, $first->sent_at !== null])->toBe(['pending', true])
        ->and($bare($this))->toBe('failed')
        ->and(($this->open)(6050))->toBeFalse();
});

it('ends the attempt another capture opened just before the first payment was marked refused', function () use ($lostFirst, $bare) {
    $lostFirst($this, Fault::serverError());
    fakturoidTravel($this->fake, 600);
    $c = $this->s['connection'];
    $armed = true;
    DB::connection()->listen(function ($query) use (&$armed, $c) {
        // Between the end of the export and fail(): the operation is set back, the intent not yet.
        if ($armed && str_starts_with($query->sql, 'update "afina_operations"') && in_array('pending', $query->bindings, true)) {
            $armed = false;
            $this->kernel->exporting('live', $c->id(), $c->accountKey(), 'payment', $this->finance, 'payment', new OrderIdentity('live', FAKTUROID_TEST_SOURCE, '1001'), new Money(6050, 'CZK'));
        }
    });
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($armed)->toBeFalse()->and($bare($this))->toBe('failed');
});

it('never fails the attempt the first payment opens while a later capture backfills its bare uuid', function () {
    ($this->issue)();
    $this->s['exportOrigins']['on'] = false;
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->s['exportOrigins']['on'] = true;
    $connection = $this->s['connection'];
    $armed = true;
    // The first capture's send opens its attempt when the later capture's export starts its first transaction: before
    // that export took the payment's lock and looked for the bare uuid, not after it looked and before it wrote.
    DB::connection()->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$armed, $connection) {
        $inExport = array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $f) => ($f['class'] ?? null) === ExportOrigins::class && $f['function'] === 'exporting');

        if ($armed && $inExport !== []) {
            $armed = false;
            $this->kernel->exporting('live', $connection->id(), $connection->accountKey(), 'payment', $this->finance, 'payment',
                new OrderIdentity('live', FAKTUROID_TEST_SOURCE, '1001'), new Money(6050, 'CZK'));
        }
    });

    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect($armed)->toBeFalse()
        ->and(DB::table(ExternalOrigins::TABLE)->where('local_ref', $this->finance)->value('state'))->toBe('attempt')
        ->and(($this->open)(6050))->toBeTrue();
});

it('opens the first payment\'s export under the payment\'s lock', function () {
    ($this->issue)();
    $levels = [];
    $this->s['exportOrigins']['object'] = new class ($this->kernel, $levels) {
        public function __construct(private readonly ExternalOrigins $kernel, private array &$levels)
        {
        }

        public function crossed(string $connectionId, string $paymentId): bool
        {
            return $this->kernel->crossed($connectionId, $paymentId);
        }

        public function __call(string $method, array $args): mixed
        {
            $this->levels[] = [$method, DB::transactionLevel()];

            return $this->kernel->{$method}(...$args);
        }
    };
    $outside = DB::transactionLevel();

    ($this->deliver)();

    expect(array_column($levels, 0))->toBe(['exporting', 'exporting', 'exported'])
        ->and(array_filter($levels, static fn (array $l) => $l[1] <= $outside))->toBe([])
        ->and(DB::table(Locks::TABLE)->where('name', PaymentIntents::lockName($this->finance))->exists())->toBeTrue();
});

it('sends nothing when aFina cannot record the export, and posts once it can', function () {
    ($this->issue)();
    $this->s['exportOrigins']['object'] = new class () {
        public function exporting(mixed ...$args): void
        {
            throw new \RuntimeException('database is away');
        }

        public function failed(mixed ...$args): void
        {
        }
    };

    $held = ($this->deliver)();
    $posts = count($this->fake->calls('POST'));
    $this->s['exportOrigins']['object'] = null;
    $posted = ($this->deliver)();

    expect($held->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(DB::table(PaymentIntents::TABLE)->value('status'))->toBe(PaymentIntents::POSTED)
        ->and($posted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(count($this->fake->calls('POST')))->toBe($posts + 1)
        ->and(($this->payments)())->toHaveCount(1)
        ->and(($this->state)())->toBe(['confirmed']);
});

it('keeps both exports open while two equal payments whose answers were lost cannot be told apart', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json', 2);

    ($this->deliver)(['factId' => 'fact-a', 'amount' => 6050, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000a70a']);
    ($this->deliver)(['factId' => 'fact-b', 'amount' => 6050, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000a70b']);
    fakturoidTravel($this->fake, 400);
    $b = ($this->deliver)(['factId' => 'fact-b', 'amount' => 6050, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000a70b']);

    expect($b->receipt['review'] ?? null)->toBe('IN_DOUBT_AMBIGUOUS')
        ->and(($this->state)())->toBe(['attempt', 'attempt'])
        ->and(($this->open)(6050))->toBeTrue();
});

it('reports a refusal as such when aFina cannot end the export as failed', function () {
    ($this->issue)();
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    $this->s['exportOrigins']['object'] = new class () {
        public function exporting(mixed ...$args): void
        {
        }

        public function failed(mixed ...$args): void
        {
            throw new \RuntimeException('database is away');
        }
    };

    $outcome = ($this->deliver)();

    expect($outcome->kind)->not->toBe(DeliveryOutcome::RETRY)
        ->and(DB::table(PaymentIntents::TABLE)->value('status'))->toBe(PaymentIntents::FAILED)
        ->and(DB::table('afina_operations')->where('scope', 'fakturoid.payment.write')->value('state'))->toBe('pending');
});

it('ends later the export of a payment known unsent when aFina could not end it then', function (string $case) {
    $receipt = ($this->issue)();
    // The real kernel, whose failed() throws while `away` is set.
    $this->s['exportOrigins']['object'] = $flaky = new class ($this->kernel) {
        public bool $away = true;

        public function __construct(private readonly ExternalOrigins $kernel)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            if ($method === 'failed' && $this->away) {
                throw new \RuntimeException('database is away');
            }

            return $this->kernel->{$method}(...$args);
        }
    };

    if ($case === 'refused') {
        $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
        ($this->deliver)();
    } else {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
        ($this->deliver)();
        $this->fake->merchant()->removePayment($receipt['invoice_id'], ($this->payments)()[0]['id']);
        $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $this->finance, refunded: 12100)];
        fakturoidTravel($this->fake, 400);
        ($this->deliver)();
    }

    $held = [($this->state)(), ($this->open)(12100)];
    $none = $this->s['exportOriginsService']->retryUnended($this->s['connections']);
    $flaky->away = false;
    $ended = $this->s['exportOriginsService']->retryUnended($this->s['connections']);

    expect($held)->toBe([['attempt'], true])
        ->and([$none, $ended])->toBe([0, 1])
        ->and(($this->state)())->toBe(['failed'])
        ->and(($this->open)(12100))->toBeFalse()
        ->and(DB::table(PaymentIntents::TABLE)->whereNotNull('export_unended_at')->count())->toBe(0)
        ->and($this->s['exportOriginsService']->retryUnended($this->s['connections']))->toBe(0);
})->with(['refused' => 'refused', 'refunded before the send' => 'refunded']);

it('reaches later unended exports while an older one keeps failing to end', function () {
    ($this->issue)();
    // The real kernel, whose failed() throws for the first payment's export always and for the others while `away` is set.
    $this->s['exportOrigins']['object'] = $flaky = new class ($this->kernel, $this->finance) {
        public bool $away = true;

        public function __construct(private readonly ExternalOrigins $kernel, private readonly string $stuck)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            if ($method === 'failed' && ($this->away || $args[3] === $this->stuck)) {
                throw new \RuntimeException('database is away');
            }

            return $this->kernel->{$method}(...$args);
        }
    };
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json', times: 2);
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $flaky->away = false;
    $marked = DB::table(PaymentIntents::TABLE)->whereNotNull('export_unended_at')->count();

    $ticks = [];

    foreach ([1, 2] as $tick) {
        fakturoidTravel($this->fake, 60);
        $ticks[] = $this->s['exportOriginsService']->retryUnended($this->s['connections'], 1);
    }

    expect($marked)->toBe(2)
        ->and($ticks)->toBe([0, 1])
        ->and(($this->state)())->toBe(['attempt', 'failed'])
        ->and(DB::table(PaymentIntents::TABLE)->whereNotNull('export_unended_at')->pluck('id')->all())
        ->toBe([(int) DB::table(PaymentIntents::TABLE)->orderBy('id')->value('id')]);
});

it('moves an unended export of a removed connection behind the others, and clears a mark with nothing to end', function () {
    ($this->issue)();
    $this->s['exportOrigins']['object'] = new class ($this->kernel) {
        public function __construct(private readonly ExternalOrigins $kernel)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            if ($method === 'failed') {
                throw new \RuntimeException('database is away');
            }

            return $this->kernel->{$method}(...$args);
        }
    };
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json', times: 2);
    ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    [$gone, $bare] = DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('id')->all();
    DB::table(PaymentIntents::TABLE)->where('id', $gone)->update(['connection_id' => 'removed-connection']);
    DB::table(PaymentIntents::TABLE)->where('id', $bare)->update(['finance_payment_id' => null]);
    $marked = DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('export_unended_at')->all();
    fakturoidTravel($this->fake, 60);

    $ended = $this->s['exportOriginsService']->retryUnended($this->s['connections']);
    $after = DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('export_unended_at')->all();

    expect($ended)->toBe(0)
        ->and($marked[0])->not->toBeNull()
        ->and($after[0])->not->toBeNull()
        ->and($after[0] > $marked[0])->toBeTrue()
        ->and($after[1])->toBeNull();
});

it('never ends an export that a later send opened again', function () {
    ($this->issue)();
    $this->s['exportOrigins']['object'] = new class ($this->kernel) {
        public function __construct(private readonly ExternalOrigins $kernel)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            if ($method === 'failed') {
                throw new \RuntimeException('database is away');
            }

            return $this->kernel->{$method}(...$args);
        }
    };
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)();
    $marked = DB::table(PaymentIntents::TABLE)->whereNotNull('export_unended_at')->count();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)();
    $this->s['exportOrigins']['object'] = null;

    expect($marked)->toBe(1)
        ->and($this->s['exportOriginsService']->retryUnended($this->s['connections']))->toBe(0)
        ->and(($this->state)())->toBe(['attempt'])
        ->and(($this->open)(12100))->toBeTrue();
});

it('marks the export again when aFina cannot record a new attempt after the mark was cleared', function () {
    ($this->issue)();
    $this->s['exportOrigins']['object'] = $flaky = new class ($this->kernel) {
        public bool $away = true;

        public bool $exportingAway = false;

        public function __construct(private readonly ExternalOrigins $kernel)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            if ($this->away && ($method === 'failed' || ($method === 'exporting' && $this->exportingAway))) {
                throw new \RuntimeException('database is away');
            }

            return $this->kernel->{$method}(...$args);
        }
    };
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/invoices/*/payments.json');
    ($this->deliver)();
    $flaky->exportingAway = true;
    $before = count($this->fake->calls('POST'));
    $held = ($this->deliver)();
    $posts = count($this->fake->calls('POST')) - $before;
    $marked = DB::table(PaymentIntents::TABLE)->whereNotNull('export_unended_at')->count();
    $flaky->away = false;

    expect($held->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($posts)->toBe(0)
        ->and($marked)->toBe(1)
        ->and($this->s['exportOriginsService']->retryUnended($this->s['connections']))->toBe(1)
        ->and(($this->state)())->toBe(['failed'])
        ->and(($this->open)(12100))->toBeFalse();
});

it('ends unended exports from the poll tick', function () {
    $s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $order = $s['orders']->put(fakturoidOrder(['total' => 12100]));
    $s['exporter']->export($s['connection'], $order, $s['client'], InvoiceExporter::MANUAL, null, $s['clock']->now());
    $s['financeHolder']['finance'] = [fakturoidFinancePayment(12100, $this->finance)];
    $s['exportOrigins']['object'] = new class () {
        public function exporting(mixed ...$args): void
        {
            (new ExternalOrigins())->exporting(...$args);
        }

        public function failed(mixed ...$args): void
        {
            throw new \RuntimeException('database is away');
        }
    };
    $this->fake->inject(Fault::refused('amount', 'is not valid'), 'POST', 'accounts/*/invoices/*/payments.json');
    $s['delivery']->payment($s['connection']->id(), fakturoidCaptured(['factId' => 'fact-1', 'entityId' => $this->finance]));
    $held = ($this->state)();
    $s['exportOrigins']['object'] = null;

    [$code] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\PollCommand(), [], $s['pollRequests'], $s['routingChanges'], $s['exportOriginsService'], $s['connections']);

    expect($held)->toBe(['attempt'])
        ->and($code)->toBe(0)
        ->and(($this->state)())->toBe(['failed']);
});

it('posts as before on an aFina without ExternalOrigins or before its table is made', function (bool $table) {
    ($this->issue)();
    $this->s['exportOrigins']['on'] = $table;

    if ($table) {
        Schema::drop(ExternalOrigins::TABLE);
    }

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->payments)())->toHaveCount(1)
        ->and($table ? false : DB::table(ExternalOrigins::TABLE)->exists())->toBeFalse();
})->with(['without ExternalOrigins' => false, 'without its table' => true]);

it('records nothing for a capture without a Finance payment', function () {
    ($this->issue)();

    $outcome = ($this->deliver)(['source' => 'shop', 'entityId' => 'order-1001-payment']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->payments)())->toHaveCount(1)
        ->and(($this->origins)())->toBe([]);
});
