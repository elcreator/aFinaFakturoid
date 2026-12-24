<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Advances\CaptureRecorder;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

// ACC-07: bank payments met on a proforma go through aFina's external money ledger.

// ACC-07fk-c: aFina 0.1.84 imports captures made before the ledger, tells a movement's state and a payment's ledger kind.
const FAKTUROID_LEDGER_API = 'adoptExisting';

if (!class_exists(ExternalMoneyLedger::class)) {
    it('needs an aFina with the external money ledger')->skip('this aFina has no Finance\\External');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    ProformaTrigger::$supportOverride = null;
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], bool $ledger = true): void {
        $this->s = fakturoidInbound($this->fake, $package + ['invoice' => ['taxable_date' => 'issue_date']]);
        $this->s['ledgerOn']['on'] = $ledger;
    };
    ($this->setUp)();
    $this->issue = function (): void {
        $receipt = $this->s['proformas']->issue($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['total' => 12100])), $this->s['client'],
            ProformaExporter::MANUAL, 'console');
        $this->proformaId = $receipt['proforma_id'];
        $this->symbol = $receipt['variable_symbol'];
    };
    $this->sync = function (): void {
        $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
        fakturoidWork($this->s);
    };
    $this->bank = fn (float $amount, ?string $paidOn = null) => $this->fake->merchant()->bankTransfer($this->symbol, $amount, $paidOn);
    $this->rows = fn () => DB::table('fakturoid_advances')->orderBy('payment_id')->get()->all();
    $this->captures = fn () => DB::table('afina_payments')->where('provider', CaptureRecorder::SOURCE)->get()->all();
    $this->movements = fn () => DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get()->all();
    $this->events = fn () => DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->pluck('kind')->all();
    $this->reviews = fn (?string $code = null) => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
        static fn ($r) => $code === null || $r->code === $code));
    // A payment of the order recorded in Finance by another way (a cash desk), as the ledger reads Finance.
    $this->paidElsewhere = function (int $amount): void {
        $this->s['providers']->registerInternalSource('cash_desk');
        DB::transaction(fn () => $this->s['finance']->capture(new InternalCapture('cash_desk', 'desk-1', new Money($amount, 'CZK'), $this->s['connection']->environment(),
            'final', FAKTUROID_TEST_SOURCE, '1001', 'cash', 'order', '2026-12-08T09:00:00.000Z')));
    };
    $this->decide = function (string $action): void {
        $row = ($this->movements)()[0];
        $this->s['ledger']->decide((int) $row->id, (int) $row->revision, $action, 'manager:3', 'checked the bank statement',
            $action === ExternalMoneyLedger::ADOPT ? ['target' => FAKTUROID_TEST_SOURCE . ':order:1001'] : []);
    };
});

afterEach(function () {
    ProformaTrigger::$supportOverride = null;
});

it('adopts a bank transfer through the ledger once: one capture, one adopted movement, never exported back, nothing on a repeat', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    ($this->sync)();
    [$capture] = ($this->captures)();
    [$movement] = ($this->movements)();
    $row = ($this->rows)()[0];
    $reference = $this->s['references']->find(CaptureRecorder::captureQuery($this->s['connection'],
        $this->s['targets']->find($this->s['connection'], $this->proformaId), $paymentId));

    expect(($this->captures)())->toHaveCount(1)
        ->and((array) $capture)->toMatchArray(['amount_minor' => 12100, 'currency' => 'CZK', 'order_local_id' => '1001', 'ledger_kind' => 'final'])
        ->and((array) $movement)->toMatchArray(['source' => 'fakturoid', 'connection_id' => $this->s['connection']->id(), 'organization' => $this->s['connection']->accountKey(),
            'kind' => 'payment', 'remote_id' => (string) $paymentId, 'allocation_id' => '', 'state' => 'adopted', 'code' => null, 'payment_uuid' => $capture->uuid,
            'method_code' => 'bank_transfer'])
        ->and(($this->events)())->toBe(['adopted'])
        ->and($row)->toMatchArray(['origin' => 'bank', 'capture_status' => 'captured', 'capture_ref' => $capture->uuid, 'ledger_kind' => 'final',
            'ledger_movement' => $movement->uuid, 'hold_reason' => null])
        ->and($reference?->metadata['finance_payment_id'])->toBe($capture->uuid)
        ->and($this->s['origins']->mayExport($this->s['connection']->id(), $capture->uuid))->toBeFalse()
        ->and(($this->reviews)())->toBe([]);
});

it('adopts partial bank payments by themselves through the ledger: deposit first, final when the total is reached', function () {
    $this->fake->switch('pairing_partial_amounts');
    ($this->issue)();
    ($this->bank)(21.00);
    ($this->sync)();
    ($this->bank)(100.00);
    ($this->sync)();

    expect(array_map(static fn ($r) => [$r->amount_minor, $r->ledger_kind, $r->capture_status], ($this->rows)()))->toBe([[2100, 'deposit', 'captured'], [10000, 'final', 'captured']])
        ->and(array_column(($this->movements)(), 'state'))->toBe(['adopted', 'adopted'])
        ->and(array_sum(array_map(static fn ($c) => $c->amount_minor, ($this->captures)())))->toBe(12100);
});

it('holds money beyond what the order owes in the ledger\'s review instead of POSSIBLE_DUPLICATE_PAYMENT; the decision there is taken on the next pass', function (string $action, string $status, int $captured) {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    ($this->bank)(121.00);
    ($this->sync)();
    $held = ($this->rows)()[0];
    $code = ($this->movements)()[0]->code;
    ($this->decide)($action);
    ($this->sync)();
    ($this->sync)();

    expect($held->capture_status)->toBe('held')
        ->and($held->hold_reason)->toBe('external_money')
        ->and($held->hold_review_id)->toBeNull()
        ->and($code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT))->toBe([])
        ->and(($this->rows)()[0]->capture_status)->toBe($status)
        // The kind of the payment a person adopted, as the ledger tells it.
        ->and(($this->rows)()[0]->ledger_kind)->toBe($captured === 1 && method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API) ? 'final' : null)
        ->and(($this->captures)())->toHaveCount($captured)
        ->and(($this->movements)())->toHaveCount(1);
})->with([[ExternalMoneyLedger::ADOPT, 'captured', 1], [ExternalMoneyLedger::DECLINE, 'not_captured', 0]]);

it('reports a changed amount, a removal and a return to the ledger as linked events, next to PAYMENT_CHANGED and PAYMENT_REMOVED', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00]);
    ($this->sync)();
    ($this->sync)();
    $changed = ($this->movements)()[0];
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    ($this->sync)();
    $removed = ($this->movements)()[0];
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);
    ($this->sync)();
    $back = ($this->movements)()[0];

    expect([$changed->state, $changed->code, (int) $changed->amount_minor])->toBe(['adopted', ExternalMoneyLedger::CASH_CHANGED, 12000])
        ->and([$removed->state, $removed->code])->toBe(['reversed', ExternalMoneyLedger::CASH_REVERSED])
        ->and([$back->state, $back->code, (int) $back->amount_minor])->toBe(['adopted', null, 12100])
        ->and(($this->events)())->toBe(['adopted', 'corrected', 'reversed', 'restored'])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toHaveCount(1)
        ->and(($this->rows)()[0]->capture_status)->toBe('captured')
        ->and(($this->captures)())->toHaveCount(1)
        ->and(($this->captures)()[0]->amount_minor)->toBe(12100);
});

it('never reports a payment captured before the ledger, even when it changes, is removed and comes back', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->s['ledgerOn']['on'] = true;
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00]);
    ($this->sync)();
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);
    ($this->sync)();

    expect(($this->captures)())->toHaveCount(1)
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(($this->movements)())->toBe([])
        ->and(($this->rows)()[0]->ledger_movement)->toBeNull()
        ->and(($this->rows)()[0]->capture_status)->toBe('captured')
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toHaveCount(1)
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toBe([]);
})->skip(fn () => method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina imports captures made before the ledger');

it('never reports a payment whose capture reference is there, even when its row is gone', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    $capture = ($this->captures)()[0];
    DB::table('fakturoid_advances')->delete();
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and(($this->movements)())->toBe([])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'capture_ref' => $capture->uuid, 'ledger_movement' => null]);
})->skip(fn () => method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina imports captures made before the ledger');

it('does not schedule a withdrawal retry for a removed capture on a kernel that cannot import it', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->s['ledgerOn']['on'] = true;
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    ($this->sync)();

    expect(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'ledger_movement' => null, 'hold_reason' => null])
        ->and(($this->movements)())->toBe([])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
})->skip(fn () => method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina imports captures made before the ledger');

it('imports a payment captured before the ledger once as adopted, then withdraws it as reversed when Fakturoid removes it', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    [$capture] = ($this->captures)();
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();
    ($this->sync)();
    $imported = ($this->movements)();
    $row = ($this->rows)()[0];
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    ($this->sync)();
    [$removed] = ($this->movements)();

    expect($imported)->toHaveCount(1)
        ->and((array) $imported[0])->toMatchArray(['source' => 'fakturoid', 'remote_id' => (string) $paymentId, 'state' => 'adopted', 'code' => null,
            'payment_uuid' => $capture->uuid, 'amount_minor' => 12100, 'order_local_id' => '1001'])
        ->and($row)->toMatchArray(['capture_status' => 'captured', 'capture_ref' => $capture->uuid, 'ledger_movement' => $imported[0]->uuid, 'ledger_kind' => 'final'])
        ->and([$removed->state, $removed->code])->toBe(['reversed', ExternalMoneyLedger::CASH_REVERSED])
        ->and(($this->events)())->toBe(['existing', 'reversed'])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(($this->rows)()[0]->capture_status)->toBe('removed')
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('imports a payment captured before the ledger and removed since the last sync first, then withdraws it as reversed', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->s['ledgerOn']['on'] = true;
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    [$movement] = ($this->movements)();

    expect([$movement->state, $movement->code])->toBe(['reversed', ExternalMoneyLedger::CASH_REVERSED])
        ->and(($this->events)())->toBe(['existing', 'reversed'])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'ledger_movement' => $movement->uuid, 'hold_reason' => null])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('imports a changed payment captured before the ledger with what Finance captured and reports the new amount after it, once', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->s['ledgerOn']['on'] = true;
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['amount' => 120.00]);
    ($this->sync)();
    ($this->sync)();
    [$movement] = ($this->movements)();

    expect([$movement->state, $movement->code, (int) $movement->amount_minor])->toBe(['adopted', ExternalMoneyLedger::CASH_CHANGED, 12000])
        ->and(($this->events)())->toBe(['existing', 'corrected'])
        ->and(($this->captures)())->toHaveCount(1)
        ->and(($this->captures)()[0]->amount_minor)->toBe(12100)
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toHaveCount(1);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('imports a capture whose row is gone once its row is back, from the capture reference', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    $capture = ($this->captures)()[0];
    DB::table('fakturoid_advances')->delete();
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();
    ($this->sync)();

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and(array_column(($this->movements)(), 'state'))->toBe(['adopted'])
        ->and(($this->events)())->toBe(['existing'])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'capture_ref' => $capture->uuid, 'ledger_movement' => ($this->movements)()[0]->uuid]);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('keeps a capture made before the ledger on its old path when the ledger refuses the import, and asks again on the next pass', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    $capture = ($this->captures)()[0];
    // Finance holds another amount than the row: the ledger refuses it (EXTERNAL_MONEY_EXISTING_DIFFERS).
    DB::table('afina_payments')->where('uuid', $capture->uuid)->update(['captured_minor' => 12000]);
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();
    $refused = [($this->movements)(), ($this->rows)()[0]->ledger_movement];
    DB::table('afina_payments')->where('uuid', $capture->uuid)->update(['captured_minor' => 12100]);
    ($this->sync)();

    expect($refused)->toBe([[], null])
        ->and(array_column(($this->movements)(), 'state'))->toBe(['adopted'])
        ->and(($this->rows)()[0]->ledger_movement)->toBe(($this->movements)()[0]->uuid);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('wakes deliveries parked on the order when a capture made before the ledger gets its row back', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    DB::table('fakturoid_advances')->delete();
    $this->s['ledgerOn']['on'] = true;
    $id = (string) \Illuminate\Support\Str::uuid();
    DB::table('afina_deliveries')->insert(['id' => $id, 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'consumer_id' => 'fakturoid.orders', 'status' => 'parked',
        'next_at' => '2026-12-09 10:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'updated_at' => '2026-12-08 10:00:00.000']);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => \Elcreator\aFina\Delivery\Subject::of(['source' => FAKTUROID_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])->key(),
        'delivery_id' => $id]);
    ($this->sync)();

    expect(($this->rows)()[0]->capture_status)->toBe('captured')
        ->and(substr((string) DB::table('afina_deliveries')->where('id', $id)->value('next_at'), 0, 16))->toBe('2026-12-08 10:00');
});

it('hands a duplicate held before the ledger over to its review, closing the package\'s own', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    ($this->bank)(121.00);
    ($this->sync)();
    $duplicate = ($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT);
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();
    $row = ($this->rows)()[0];

    expect($duplicate)->toHaveCount(1)
        ->and($this->s['reviews']->find($duplicate[0]->id)?->status)->toBe('resolved')
        ->and($row)->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'external_money', 'hold_review_id' => null])
        ->and(($this->movements)()[0]->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(($this->captures)())->toBe([]);
});

it('closes the ledger\'s open choice when the held payment is removed, and asks again when it comes back', function () {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $saved = $this->fake->record('invoices', $this->proformaId)['payments'];
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    $removed = ($this->movements)()[0];
    $this->fake->merchant()->edit($this->proformaId, ['payments' => $saved]);
    ($this->sync)();
    $back = ($this->movements)()[0];

    expect([$removed->state, $removed->code])->toBe(['reversed', null])
        ->and([$back->state, $back->code])->toBe(['review', ExternalMoneyLedger::EXCESS])
        ->and(($this->rows)()[0]->capture_status)->toBe('held')
        ->and(($this->captures)())->toBe([]);
});

it('keeps a row waiting in the ledger\'s review held when its order is cancelled, until the review is decided', function (string $action, string $status, int $captured) {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [5]]]);
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    ($this->bank)(121.00);
    ($this->sync)();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 5]));
    ($this->sync)();
    $waiting = ($this->rows)()[0];
    $questions = ($this->reviews)(CaptureRecorder::PAYMENT_NOT_CAPTURED);
    ($this->decide)($action);
    ($this->sync)();
    $row = ($this->rows)()[0];

    expect($waiting)->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'external_money', 'hold_review_id' => null])
        ->and($questions)->toBe([])
        ->and($row->capture_status)->toBe($status)
        ->and(($this->captures)())->toHaveCount($captured)
        ->and($row->capture_ref)->toBe($captured === 1 ? ($this->captures)()[0]->uuid : null)
        ->and($row->ledger_kind)->toBe($captured === 1 ? 'final' : null)
        ->and(($this->reviews)(CaptureRecorder::PAYMENT_NOT_CAPTURED))->toBe([]);
})->with([[ExternalMoneyLedger::ADOPT, 'captured', 1], [ExternalMoneyLedger::DECLINE, 'not_captured', 0]])
    ->skip(fn () => !method_exists(ExternalMoneyLedger::class, 'find'), 'this aFina cannot tell a movement\'s state');

it('says captured for a row a dismissed package hold marked not captured while a person adopted it in the ledger\'s review', function () {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    ($this->bank)(121.00);
    ($this->sync)();
    // As a pass before ACC-07fk-c left it: the package's own hold dismissed, the ledger's review still open.
    DB::table('fakturoid_advances')->update(['capture_status' => 'not_captured', 'hold_reason' => 'order_refused']);
    ($this->sync)();
    $waiting = ($this->rows)()[0];
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    ($this->sync)();

    expect($waiting)->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'external_money'])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'capture_ref' => ($this->captures)()[0]->uuid, 'hold_reason' => null])
        ->and(($this->captures)())->toHaveCount(1);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, 'find'), 'this aFina cannot tell a movement\'s state');

it('closes a package hold left open from before while the payment waits in the ledger\'s review, and declines it there', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [5]]]);
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    // As a pass before ACC-07fk-c left it: the cancelled order's own review raised next to the ledger's.
    $item = $this->s['reviews']->raise($this->s['connection']->id(), $this->s['connection']->environment(), CaptureRecorder::PAYMENT_NOT_CAPTURED,
        'fakturoid_payment:' . $paymentId, ['reason' => 'order_refused']);
    DB::table('fakturoid_advances')->update(['hold_reason' => 'order_refused', 'hold_review_id' => $item->id, 'held_fingerprint' => 'before']);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 5]));
    ($this->sync)();
    $waiting = ($this->rows)()[0];
    ($this->decide)(ExternalMoneyLedger::DECLINE);
    ($this->sync)();

    expect($this->s['reviews']->find($item->id)?->status)->toBe('resolved')
        ->and($waiting)->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'external_money', 'hold_review_id' => null, 'held_fingerprint' => null])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'not_captured', 'hold_review_id' => null])
        ->and(($this->reviews)(CaptureRecorder::PAYMENT_NOT_CAPTURED))->toBe([]);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, 'find'), 'this aFina cannot tell a movement\'s state');

it('keeps the holds only the package knows ahead of the ledger: nothing is reported for a cancelled order', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => [5]]]);
    ($this->issue)();
    $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'status' => 5]));
    ($this->bank)(121.00);
    ($this->sync)();

    expect(($this->movements)())->toBe([])
        ->and(($this->rows)()[0]->hold_reason)->toBe('order_refused');
});

it('captures straight into Finance as before while aFina\'s migrations have not made the ledger\'s tables', function () {
    foreach ([ExternalMoneyLedger::EVENTS, ExternalMoneyLedger::TABLE] as $table) {
        \Illuminate\Support\Facades\Schema::drop($table);
    }

    ($this->issue)();
    ($this->bank)(121.00);
    ($this->sync)();
    ($this->sync)();

    expect(($this->captures)())->toHaveCount(1)
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'ledger_movement' => null, 'ledger_kind' => 'final']);
});

it('holds a duplicate as POSSIBLE_DUPLICATE_PAYMENT before capturing straight into Finance while the ledger\'s tables are missing', function () {
    foreach ([ExternalMoneyLedger::EVENTS, ExternalMoneyLedger::TABLE] as $table) {
        \Illuminate\Support\Facades\Schema::drop($table);
    }

    ($this->issue)();
    ($this->paidElsewhere)(12100);
    ($this->bank)(121.00);
    ($this->sync)();
    ($this->sync)();

    expect(($this->captures)())->toBe([])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'duplicate', 'ledger_movement' => null])
        ->and(($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT))->toHaveCount(1);
});

it('asks the ledger again on the next pass and the hourly re-read when Finance refused to withdraw a removed payment', function () {
    $refuse = new ArrayObject(['on' => false]);
    DB::connection()->listen(static function (\Illuminate\Database\Events\QueryExecuted $query) use ($refuse): void {
        if ($refuse['on'] && str_contains($query->sql, ExternalMoneyLedger::EVENTS) && in_array(ExternalMoneyLedger::REVERSED, $query->bindings, true)) {
            throw new \Elcreator\aFina\Finance\FinanceException('The ledger refused the withdrawal.');
        }
    });
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    $refuse['on'] = true;
    ($this->sync)();
    $refused = [($this->rows)()[0], ($this->movements)()[0]->state, count($this->s['advances']->held(0, 10))];
    $refuse['on'] = false;
    ($this->sync)();
    ($this->sync)();

    expect($refused[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => 'ledger_withdraw'])
        ->and($refused[1])->toBe('adopted')
        ->and($refused[2])->toBe(1)
        ->and($this->s['advances']->held(0, 10))->toBe([])
        ->and(($this->movements)()[0]->state)->toBe('reversed')
        ->and(($this->events)())->toBe(['adopted', 'reversed'])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => null])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
});

it('keeps the withdrawal pending when an adopted payment disappears while the ledger is unavailable, and withdraws it once it is back', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    $this->s['ledgerOn']['on'] = false;
    ($this->sync)();
    $unavailable = [($this->rows)()[0], ($this->movements)()[0]->state];
    $this->s['ledgerOn']['on'] = true;
    ($this->sync)();
    ($this->sync)();

    expect($unavailable[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => 'ledger_withdraw'])
        ->and($unavailable[1])->toBe('adopted')
        ->and(($this->movements)()[0]->state)->toBe('reversed')
        ->and(($this->events)())->toBe(['adopted', 'reversed'])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => null])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
});

// ACC-07fk-b: the payment's variable symbol is the movement's reference.
it('links a bank payment to the receipt a person recorded in the shop with its variable symbol, and holds one with another reference', function (bool $same) {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $desk = (string) DB::table('afina_payments')->where('provider', 'cash_desk')->value('uuid');
    $this->s['ledger']->recognise(fn (string $uuid): ?string => $uuid === $desk ? ($same ? $this->symbol : 'another-reference') : null);
    ($this->bank)(121.00);
    ($this->sync)();
    [$movement] = ($this->movements)();

    expect([$movement->state, $movement->code])->toBe($same ? ['adopted', null] : ['review', ExternalMoneyLedger::RECORDED])
        ->and($movement->payment_uuid)->toBe($same ? $desk : null)
        ->and(($this->captures)())->toBe([])
        ->and(($this->rows)()[0]->capture_status)->toBe($same ? 'captured' : 'held')
        // The kind of the receipt it was linked to, as the ledger tells it.
        ->and(($this->rows)()[0]->ledger_kind)->toBe($same && property_exists(\Elcreator\aFina\Finance\External\AdoptionResult::class, 'ledgerKind') ? 'final' : null)
        ->and($this->s['origins']->mayExport($this->s['connection']->id(), $desk))->toBe(!$same);
})->with(['the same symbol' => true, 'another reference' => false]);

it('refunds by hand a bank payment the ledger linked to a cash-desk receipt', function () {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $desk = (string) DB::table('afina_payments')->where('provider', 'cash_desk')->value('uuid');
    $this->s['ledger']->recognise(fn (string $uuid): ?string => $uuid === $desk ? $this->symbol : null);
    ($this->bank)(121.00);
    ($this->sync)();
    $this->s['financeHolder']['finance'] = [];
    [$code, $out] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\RefundCommand(), ['order' => '1001', '--amount' => '24.20', '--refunded-on' => '2026-12-08',
        '--reason' => 'sent back by bank'], $this->s['reader'], $this->s['connections'], $this->s['orderRefs'], $this->s['clients'], $this->s['refunds'], $this->s['reviews'],
        $this->s['settings']);

    expect(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'capture_ref' => $desk])
        ->and($out)->not->toContain(\Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_NOT_BANK)
        ->and($out)->not->toContain(\Elcreator\aFinaFakturoid\Exceptions\OrderRefused::REFUND_EXCEEDS_BANK)
        ->and(DB::table('fakturoid_refunds')->count())->toBe(1)
        ->and($code)->toBe(0)
        ->and(array_column(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'correction'), 'total'))->toBe([-24.2])
        ->and(($this->reviews)(ReviewRequired::REFUND_NOT_IN_SHOP))->toHaveCount(1);
});

it('keeps an adopted movement as it is when the payment\'s variable symbol changes in Fakturoid', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $before = ($this->movements)();
    $invoice = &$this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $this->proformaId];
    $invoice['payments'][0]['variable_symbol'] = '99999999';
    unset($invoice);
    ($this->sync)();

    expect(($this->movements)())->toEqual($before)
        ->and($before[0]->remote_id)->toBe((string) $paymentId)
        ->and(($this->events)())->toBe(['adopted']);
});

it('takes a variable symbol of 1 to 191 bytes of UTF-8 as the reference, anything else as none', function (mixed $symbol, ?string $reference) {
    expect(CaptureRecorder::symbol($symbol))->toBe($reference);
})->with([
    ['2026001', '2026001'], [2026001, '2026001'], ['', null], [null, null], [str_repeat('7', 191), str_repeat('7', 191)],
    [str_repeat('7', 192), null], [str_repeat('ř', 96), null], ["\xC3", null], [['2026001'], null],
]);

// A kernel gap (aFina 0.1.83): ExternalOrigins::crossed() counts a failed export, so a receipt Fakturoid refused is
// never linked by its reference; a person decides in the ledger's review. Counted once either way.
it('leaves a receipt Fakturoid refused because a bank payment of another day paid the proforma to a person', function () {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $desk = (string) DB::table('afina_payments')->where('provider', 'cash_desk')->value('uuid');
    $this->s['ledger']->recognise(fn (string $uuid): ?string => $uuid === $desk ? $this->symbol : null);
    ($this->bank)(121.00, '2026-12-07');
    $refused = $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['provider' => 'cash_desk', 'entityId' => $desk, 'factId' => 'desk-1']));
    ($this->sync)();
    [$movement] = ($this->movements)();

    expect($refused->receipt['review'] ?? null)->toBe(ReviewRequired::ALREADY_PAID)
        ->and(DB::table('afina_finance_external_origins')->where('local_ref', $desk)->pluck('state')->all())->toBe(['failed'])
        // EXCESS today; linked to the receipt once the kernel's crossed() leaves failed exports out.
        ->and([$movement->state, $movement->code, $movement->payment_uuid])->toBeIn([['review', ExternalMoneyLedger::EXCESS, null], ['adopted', null, $desk]])
        ->and(($this->captures)())->toBe([]);
});

// ACC-07fk-c review round 1.
it('asks for the import again after the pass that saw the removal when the ledger refused it, then withdraws the payment', function () {
    ($this->setUp)([], false);
    ($this->issue)();
    $paymentId = ($this->bank)(121.00);
    ($this->sync)();
    $capture = ($this->captures)()[0];
    DB::table('afina_payments')->where('uuid', $capture->uuid)->update(['captured_minor' => 12000]);
    $this->s['ledgerOn']['on'] = true;
    $this->fake->merchant()->removePayment($this->proformaId, $paymentId);
    ($this->sync)();
    $refused = [($this->rows)()[0], ($this->movements)()];
    DB::table('afina_payments')->where('uuid', $capture->uuid)->update(['captured_minor' => 12100]);
    ($this->sync)();
    ($this->sync)();
    [$movement] = ($this->movements)();

    expect($refused[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => 'ledger_withdraw', 'ledger_movement' => null])
        ->and($refused[1])->toBe([])
        ->and([$movement->state, $movement->code])->toBe(['reversed', ExternalMoneyLedger::CASH_REVERSED])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'hold_reason' => null, 'ledger_movement' => $movement->uuid])
        ->and(($this->reviews)(ReviewRequired::PAYMENT_REMOVED))->toHaveCount(1);
})->skip(fn () => !method_exists(ExternalMoneyLedger::class, FAKTUROID_LEDGER_API), 'this aFina cannot import captures made before the ledger');

it('raises PAYMENT_CHANGED for a day Fakturoid changed while the ledger\'s review was open, once a person adopted the payment', function (bool $syncedBeforeDecision) {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-08']);

    if ($syncedBeforeDecision) {
        ($this->sync)();
    }

    ($this->decide)(ExternalMoneyLedger::ADOPT);
    ($this->sync)();
    ($this->sync)();

    expect(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured'])
        ->and(substr((string) ($this->rows)()[0]->received_on, 0, 10))->toBe('2026-12-07')
        ->and(($this->reviews)(ReviewRequired::PAYMENT_CHANGED))->toHaveCount(1);
})->with([[false], [true]])->skip(fn () => !method_exists(ExternalMoneyLedger::class, 'find'), 'this aFina cannot tell a movement\'s state');

// ACC-07fk-e: the day told to the ledger never depends on when the payment is read.

// A ledger review of the day, as aFina 0.1.86 opens it.
const FAKTUROID_CASH_REDATED = ExternalMoneyLedger::class . '::CASH_REDATED';

it('dates a payment of today on its own day, waiting while that day has not begun in UTC, without a review', function () {
    ($this->issue)();
    fakturoidFreeze($this->fake, '2026-12-08T23:30:00Z');
    ($this->bank)(121.00, '2026-12-09');
    ($this->sync)();

    expect(($this->captures)())->toBe([])
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'day_ahead', 'hold_review_id' => null])
        ->and(($this->reviews)())->toBe([]);

    fakturoidFreeze($this->fake, '2026-12-09T00:30:00Z');
    ($this->sync)();
    fakturoidFreeze($this->fake, '2026-12-10T12:00:00Z');
    ($this->sync)();

    expect(($this->captures)())->toHaveCount(1)
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured', 'hold_reason' => null])
        ->and(substr((string) DB::table('afina_transactions')->value('occurred_at'), 0, 10))->toBe('2026-12-09')
        ->and(($this->reviews)())->toBe([]);
});

it('keeps one hold for a payment dated days ahead on every reading, then records it on its own day from the hourly check', function () {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-11');
    ($this->sync)();
    $first = ($this->reviews)();
    fakturoidFreeze($this->fake, '2026-12-09T15:00:00Z');
    ($this->sync)();

    expect($first)->toHaveCount(1)
        ->and(array_column(($this->reviews)(), 'id'))->toBe(array_column($first, 'id'))
        ->and(($this->movements)())->toBe([]);

    $hourly = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'],
        $this->s['settings'], $this->s['clock']);
    $pass = function (string $at) use ($hourly): void {
        fakturoidFreeze($this->fake, $at);
        $hourly->run();
        fakturoidWork($this->s);
    };
    $pass('2026-12-10T23:30:00Z');

    expect(($this->rows)()[0])->toMatchArray(['capture_status' => 'held', 'hold_reason' => 'day_ahead', 'hold_review_id' => null])
        ->and(($this->reviews)())->toBe([]);

    $pass('2026-12-11T00:30:00Z');

    expect(($this->rows)()[0])->toMatchArray(['capture_status' => 'captured'])
        ->and(substr((string) DB::table('afina_transactions')->value('occurred_at'), 0, 10))->toBe('2026-12-11')
        ->and(($this->reviews)())->toBe([])
        ->and(($this->events)())->toBe(['adopted']);
});

it('opens no review for a payment of today read before noon and again on a later day', function () {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-08');
    ($this->sync)();
    fakturoidFreeze($this->fake, '2026-12-09T15:00:00Z');
    ($this->sync)();

    expect(($this->captures)())->toHaveCount(1)
        ->and(($this->reviews)())->toBe([])
        ->and(($this->events)())->toBe(['adopted']);
});

it('opens aFina\'s review exactly once for a day a person changed, also to a day ahead, and closes it when the day is back', function () {
    ($this->issue)();
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-20']);
    ($this->sync)();
    $first = ($this->movements)()[0];
    fakturoidFreeze($this->fake, '2026-12-11T15:00:00Z');
    ($this->sync)();
    $second = ($this->movements)()[0];

    expect($first->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and([$second->code, $second->revision])->toBe([$first->code, $first->revision])
        ->and(array_count_values(($this->events)())['redated'])->toBe(1);

    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-07']);
    ($this->sync)();

    expect(($this->movements)()[0]->code)->toBeNull();
})->skip(fn () => !defined(FAKTUROID_CASH_REDATED), 'this aFina does not review a changed day');

it('opens no review after the upgrade for a payment adopted with the day it was first read on', function () {
    ($this->issue)();
    ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    // As the former clamp left it: the ledger holds the day before the bank's.
    DB::table(ExternalMoneyLedger::TABLE)->update(['occurred_at' => '2026-12-06 23:30:00.000']);
    ($this->sync)();

    expect(($this->movements)()[0]->code)->toBeNull()
        ->and(($this->events)())->toBe(['adopted']);
})->skip(fn () => !defined(FAKTUROID_CASH_REDATED), 'this aFina does not review a changed day');

it('asks about a day changed back after a person adopted the payment with the changed day', function () {
    ($this->issue)();
    ($this->paidElsewhere)(12100);
    $paymentId = ($this->bank)(121.00, '2026-12-07');
    ($this->sync)();
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-08']);
    ($this->sync)();
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    ($this->sync)();
    $adopted = ($this->movements)()[0]->code;
    $this->fake->merchant()->changePayment($this->proformaId, $paymentId, ['paid_on' => '2026-12-07']);
    ($this->sync)();

    expect($adopted)->toBeNull()
        ->and(($this->movements)()[0]->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
})->skip(fn () => !defined(FAKTUROID_CASH_REDATED), 'this aFina does not review a changed day');
