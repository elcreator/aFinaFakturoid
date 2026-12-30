<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Advances\CaptureRecorder;
use Elcreator\aFinaFakturoid\Advances\RemovedImports;
use Elcreator\aFinaFakturoid\Console\AdvancesCommand;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

// ACC-07fk-d: bank payments removed in Fakturoid before aFina could import them into its external money ledger.

const FAKTUROID_NO_IMPORT = 'this aFina cannot import captures made before the ledger';

function fakturoidLedgerImports(): bool
{
    return class_exists(ExternalMoneyLedger::class) && method_exists(ExternalMoneyLedger::class, 'adoptExisting');
}

beforeEach(function () {
    fakturoidBoot();
    ProformaTrigger::$supportOverride = null;
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->fake->switch('pairing_partial_amounts');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->imports = new RemovedImports($this->s['advances'], $this->s['repo'], $this->s['captures']);
    $this->sync = function (): void {
        $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
        fakturoidWork($this->s);
    };
    // Payments captured and removed while aFina had no ledger; it is on afterwards.
    $this->removedBefore = function (float ...$amounts): array {
        $receipt = $this->s['proformas']->issue($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['total' => 12100])), $this->s['client'],
            ProformaExporter::MANUAL, 'console');
        $this->proformaId = $receipt['proforma_id'];
        $ids = array_map(fn (float $amount) => $this->fake->merchant()->bankTransfer($receipt['variable_symbol'], $amount), $amounts);
        ($this->sync)();

        foreach ($ids as $id) {
            $this->fake->merchant()->removePayment($this->proformaId, $id);
        }

        ($this->sync)();
        $this->s['ledgerOn']['on'] = true;

        return $ids;
    };
    $this->rows = fn () => DB::table('fakturoid_advances')->orderBy('payment_id')->get()->all();
    $this->movements = fn () => DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get()->all();
    $this->events = fn () => DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->pluck('kind')->all();
    $this->removals = fn () => array_values(array_filter($this->s['reviews']->open($this->s['connection']->id()),
        static fn ($r) => $r->code === ReviewRequired::PAYMENT_REMOVED));
    // Fails while the ledger records the withdrawal, after the import.
    $this->failWithdrawal = function (\Throwable $e): ArrayObject {
        $fail = new ArrayObject(['on' => true]);
        DB::connection()->listen(static function (\Illuminate\Database\Events\QueryExecuted $query) use ($fail, $e): void {
            if ($fail['on'] && str_contains($query->sql, ExternalMoneyLedger::EVENTS) && in_array(ExternalMoneyLedger::REVERSED, $query->bindings, true)) {
                throw $e;
            }
        });

        return $fail;
    };
});

afterEach(function () {
    ProformaTrigger::$supportOverride = null;
});

it('imports a payment removed before the ledger as adopted for its own capture and withdraws it, asking Fakturoid nothing', function () {
    [$paymentId] = ($this->removedBefore)(121.00);
    $before = [($this->rows)()[0], ($this->movements)()];
    $capture = DB::table('afina_payments')->first();
    $calls = count($this->fake->calls());
    $result = $this->imports->run();
    $asked = count($this->fake->calls()) - $calls;
    [$movement] = ($this->movements)();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'reversed')->first();

    expect($before[0])->toMatchArray(['capture_status' => 'removed', 'ledger_movement' => null, 'hold_reason' => null])
        ->and($before[1])->toBe([])
        ->and($result)->toBe(['withdrawn' => 1, 'refused' => 0])
        ->and($asked)->toBe(0)
        ->and((array) $movement)->toMatchArray(['remote_id' => (string) $paymentId, 'state' => 'reversed', 'code' => ExternalMoneyLedger::CASH_REVERSED,
            'payment_uuid' => $capture->uuid, 'amount_minor' => 12100, 'order_local_id' => '1001'])
        ->and(($this->events)())->toBe(['existing', 'reversed'])
        ->and($event->evidence)->toBe('fakturoid_payment_removed')
        ->and(($this->rows)()[0])->toMatchArray(['capture_status' => 'removed', 'ledger_movement' => $movement->uuid, 'hold_reason' => null])
        // Nothing is captured or refunded, and the package asks no second time.
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(0)
        ->and(($this->removals)())->toHaveCount(1)
        ->and(($this->removals)()[0]->count)->toBe(1);
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('does nothing on a repeat or a later sync, and goes through every row in batches', function () {
    ($this->removedBefore)(21.00, 40.00, 60.00);
    $first = $this->imports->run(1);
    $second = $this->imports->run(1);
    ($this->sync)();

    expect($first)->toBe(['withdrawn' => 3, 'refused' => 0])
        ->and($second)->toBe(['withdrawn' => 0, 'refused' => 0])
        ->and(array_column(($this->movements)(), 'state'))->toBe(['reversed', 'reversed', 'reversed'])
        ->and(($this->events)())->toBe(['existing', 'reversed', 'existing', 'reversed', 'existing', 'reversed'])
        ->and($this->s['advances']->held(0, 10))->toBe([])
        ->and(($this->removals)())->toHaveCount(3);
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('does not ask again about a removal a person settled in the package', function (string $close) {
    [$settled, $open] = ($this->removedBefore)(21.00, 100.00);
    $review = $this->s['reviews']->findOpen($this->s['connection']->id(), ReviewRequired::PAYMENT_REMOVED, 'fakturoid_payment:' . $settled);
    $this->s['reviews']->{$close}($review->id, 'manager:3', 'sent back to the customer');
    $result = $this->imports->run();
    $this->imports->run();

    expect($result)->toBe(['withdrawn' => 1, 'refused' => 0])
        ->and(array_column(($this->movements)(), 'remote_id'))->toBe([(string) $open])
        ->and(($this->rows)()[0])->toMatchArray(['payment_id' => $settled, 'capture_status' => 'removed', 'ledger_movement' => null, 'hold_reason' => null])
        ->and(($this->removals)())->toHaveCount(1);
})->with(['resolve', 'dismiss'])->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('writes neither the import nor the withdrawal when the run breaks between them, and does both on the next run', function () {
    ($this->removedBefore)(21.00, 100.00);
    $fail = ($this->failWithdrawal)(new RuntimeException('The worker died.'));

    expect(fn () => $this->imports->run())->toThrow(RuntimeException::class, 'The worker died.');
    $broken = [($this->movements)(), ($this->events)(), array_column(($this->rows)(), 'ledger_movement')];
    $fail['on'] = false;

    expect($broken)->toBe([[], [], [null, null]])
        ->and($this->imports->run())->toBe(['withdrawn' => 2, 'refused' => 0])
        ->and(($this->events)())->toBe(['existing', 'reversed', 'existing', 'reversed'])
        ->and(DB::table('afina_payments')->count())->toBe(2);
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('takes over an import the ledger holds already when only the row does not name it', function () {
    ($this->removedBefore)(121.00);
    $this->imports->run();
    // As if the import had been written and nothing after it.
    DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'reversed')->delete();
    DB::table(ExternalMoneyLedger::TABLE)->update(['state' => 'adopted', 'code' => null, 'opened_at' => null]);
    DB::table('fakturoid_advances')->update(['ledger_movement' => null]);

    expect($this->imports->run())->toBe(['withdrawn' => 1, 'refused' => 0])
        ->and(($this->events)())->toBe(['existing', 'reversed'])
        ->and(($this->movements)()[0]->state)->toBe('reversed')
        ->and(($this->rows)()[0]->ledger_movement)->toBe(($this->movements)()[0]->uuid);
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('counts what the ledger refuses and tries it again on the next run', function (bool $import) {
    ($this->removedBefore)(121.00);
    $fail = null;

    if ($import) {
        // Finance holds another amount than the row: the import is refused (EXTERNAL_MONEY_EXISTING_DIFFERS).
        DB::table('afina_payments')->update(['captured_minor' => 12000]);
    } else {
        $fail = ($this->failWithdrawal)(new FinanceException('The ledger refused the withdrawal.'));
    }

    $refused = [$this->imports->run(), ($this->movements)(), ($this->rows)()[0]->ledger_movement, ($this->rows)()[0]->hold_reason];
    DB::table('afina_payments')->update(['captured_minor' => 12100]);
    $fail === null || $fail['on'] = false;

    expect($refused)->toBe([['withdrawn' => 0, 'refused' => 1], [], null, null])
        ->and($this->imports->run())->toBe(['withdrawn' => 1, 'refused' => 0])
        ->and(($this->events)())->toBe(['existing', 'reversed']);
})->with(['the import' => true, 'the withdrawal' => false])->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('names each refused import with its connection, payment and aFina\'s code in the hourly run', function (bool $import, string $code) {
    [$paymentId] = ($this->removedBefore)(121.00);
    $import ? DB::table('afina_payments')->update(['captured_minor' => 12000]) : ($this->failWithdrawal)(new FinanceException('The ledger refused the withdrawal.'));
    $deadlines = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'], $this->s['clock']);
    [$exit, $output] = fakturoidRun(new AdvancesCommand(), [], $deadlines, $this->s['refundDeadlines'], $this->imports);

    expect($exit)->toBe(0)
        ->and($output)->toContain("connection {$this->s['connection']->id()}, Fakturoid payment {$paymentId}, code {$code}.")
        ->and($output)->toContain('0 withdrawn in aFina for review, 1 refused')
        ->and($output)->not->toContain('Only the first');
})->with(['the import' => [true, 'EXTERNAL_MONEY_EXISTING_DIFFERS'], 'the withdrawal' => [false, 'finance_refused']])->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('names a bounded number of refused imports and says how many more there are', function () {
    [$paymentId] = ($this->removedBefore)(121.00);
    DB::table('afina_payments')->update(['captured_minor' => 12000]);
    $row = (array) DB::table('fakturoid_advances')->first();

    for ($i = 1; $i <= AdvancesCommand::REFUSED_SHOWN + 1; $i++) {
        DB::table('fakturoid_advances')->insert(['id' => $row['id'] + $i, 'payment_id' => $paymentId + $i] + $row);
    }

    $deadlines = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'], $this->s['clock']);
    [, $output] = fakturoidRun(new AdvancesCommand(), [], $deadlines, $this->s['refundDeadlines'], $this->imports);

    expect(substr_count($output, 'aFina refused the ledger import'))->toBe(AdvancesCommand::REFUSED_SHOWN)
        ->and($output)->toContain('Only the first 20 refused imports are named; 2 more were refused.')
        ->and($output)->toContain('22 refused');
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);

it('leaves the rows alone without a ledger that can import', function () {
    ($this->removedBefore)(121.00);
    // On an aFina that can import, the ledger is switched off; an older one has none or one without adoptExisting().
    $this->s['ledgerOn']['on'] = !fakturoidLedgerImports() && class_exists(ExternalMoneyLedger::class);
    $row = ($this->rows)()[0];

    expect($this->s['captures']->importsExisting())->toBeFalse()
        ->and($this->imports->run())->toBe(['withdrawn' => 0, 'refused' => 0])
        ->and($this->s['captures']->importRemoved($this->s['connection'], (int) $row->payment_id))->toBeNull()
        ->and(($this->rows)()[0])->toEqual($row);

    if (class_exists(ExternalMoneyLedger::class)) {
        expect(($this->movements)())->toBe([]);
    }
});

it('runs with the hourly fakturoid:advances, which says what it did only when there was something', function () {
    ($this->removedBefore)(121.00);
    $deadlines = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'], $this->s['clock']);
    $run = fn () => fakturoidRun(new AdvancesCommand(), [], $deadlines, $this->s['refundDeadlines'], $this->imports);
    [$code, $first] = $run();
    [, $second] = $run();

    expect($code)->toBe(0)
        ->and($first)->toContain('1 withdrawn in aFina for review, 0 refused')
        ->and($second)->not->toContain('withdrawn in aFina')
        ->and(array_column(($this->movements)(), 'state'))->toBe(['reversed']);
})->skip(fn () => !fakturoidLedgerImports(), FAKTUROID_NO_IMPORT);
