<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use Elcreator\aFinaFakturoid\Inbound\InboundJob;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// ACC-07e-fk: a person's decision in aFina's external money ledger is taken over at once.

const FAKTUROID_DECIDED = 'afina.ExternalMoneyDecided.fakturoid';

/** The package's provider on the container, with an event dispatcher; without console commands. */
function fakturoidDecisionsProvider(bool $enabled = true): Dispatcher
{
    $app = Container::getInstance();
    $settings = (array) $app['config']->get('cms.settings', []);
    $settings['aFinaFakturoid'] = ['enabled' => $enabled] + (array) ($settings['aFinaFakturoid'] ?? []);
    $app['config']->set('cms.settings', $settings);
    $app->instance('events', $events = new Dispatcher($app));
    $provider = new class ($app) extends aFinaFakturoidServiceProvider {
        public function commands($commands)
        {
        }
    };
    $provider->register();
    $provider->boot();

    return $events;
}

it('listens only on an aFina that tells of decisions, and only while the package is enabled', function () {
    fakturoidBoot(migrate: false);
    $on = fakturoidDecisionsProvider()->hasListeners(FAKTUROID_DECIDED);
    fakturoidBoot(migrate: false);
    $off = fakturoidDecisionsProvider(false)->hasListeners(FAKTUROID_DECIDED);

    expect($on)->toBe(defined(SoftEvents::class . '::EXTERNAL_MONEY_DECIDED'))->and($off)->toBeFalse();
});

if (!defined(SoftEvents::class . '::EXTERNAL_MONEY_DECIDED')) {
    it('takes a decision over at once')->skip('this aFina does not tell of decisions on external money');

    return;
}

beforeEach(function () {
    fakturoidBoot();
    ProformaTrigger::$supportOverride = null;
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date'], 'advance' => ['scenario' => 'tax_document']]);
    $this->s['ledgerOn']['on'] = true;
    $app = Container::getInstance();
    $app->instance(TaskQueue::class, $this->s['queue']);
    $app->instance(InternalPayments::class, $this->s['finance']);
    $app->instance(ExternalMoneyLedger::class, $this->s['ledger']);

    // Partly paid, so Fakturoid issues no tax document by itself.
    $this->fake->switch('pairing_partial_amounts');
    // An order paid at a cash desk already: its bank payment waits in the ledger's review.
    $this->proformaId = $this->s['proformas']->issue($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['total' => 12100])), $this->s['client'],
        ProformaExporter::MANUAL, 'console')['proforma_id'];
    $this->s['providers']->registerInternalSource('cash_desk');
    DB::transaction(fn () => $this->s['finance']->capture(new InternalCapture('cash_desk', 'desk-1', new Money(12100, 'CZK'), $this->s['connection']->environment(),
        'final', FAKTUROID_TEST_SOURCE, '1001', 'cash', 'order', '2026-12-08T09:00:00.000Z')));
    $this->paymentId = $this->fake->merchant()->bankTransfer((string) $this->fake->record('invoices', $this->proformaId)['variable_symbol'], 21.00);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
    fakturoidWork($this->s);

    $this->row = fn (): object => $this->s['advances']->find($this->s['connection']->id(), $this->paymentId);
    $this->decide = function (string $action): void {
        $movement = DB::table(ExternalMoneyLedger::TABLE)->first();
        $this->s['ledger']->decide((int) $movement->id, (int) $movement->revision, $action, 'manager:3', '',
            $action === ExternalMoneyLedger::ADOPT ? ['target' => FAKTUROID_TEST_SOURCE . ':order:1001'] : []);
    };
    $this->queued = fn (): int => DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->whereNotNull('active_key')->count();
    $this->posts = fn (): int => count($this->fake->calls('POST', 'accounts/*/invoices/*/payments/*/create_tax_document.json'));
    $this->event = fn (array $o = []): array => $o + ['source' => 'fakturoid', 'connection_id' => $this->s['connection']->id(), 'kind' => 'payment',
        'remote_id' => (string) $this->paymentId, 'decision' => 'adopt', 'state' => 'adopted'];
    // A delivery parked on the order until the next day.
    $this->delivery = (string) Str::uuid();
    DB::table('afina_deliveries')->insert(['id' => $this->delivery, 'event_id' => (string) Str::uuid(), 'consumer_id' => 'fakturoid.orders', 'status' => 'parked',
        'next_at' => '2026-12-09 10:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'updated_at' => '2026-12-08 10:00:00.000']);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => Subject::of(['source' => FAKTUROID_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])->key(),
        'delivery_id' => $this->delivery]);
    $this->nextAt = fn (): string => substr((string) DB::table('afina_deliveries')->where('id', $this->delivery)->value('next_at'), 0, 10);
});

afterEach(function () {
    ProformaTrigger::$supportOverride = null;
});

it('queues the read of the proforma when a person counts the payment: one tax document, the parked delivery woken, no request in the listener', function () {
    $events = fakturoidDecisionsProvider();
    $held = ($this->row)()->capture_status;
    $calls = count($this->fake->calls());
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    $events->dispatch(FAKTUROID_DECIDED, [($this->event)()]);
    $after = [count($this->fake->calls()), ($this->queued)(), ($this->row)()->capture_status, ($this->nextAt)()];
    fakturoidWork($this->s);
    $documented = ($this->row)();
    $events->dispatch(FAKTUROID_DECIDED, [($this->event)()]);

    expect($held)->toBe('held')
        ->and($after)->toBe([$calls, 1, 'held', '2026-12-09'])
        ->and($documented->capture_status)->toBe('captured')
        ->and($documented->tax_document_id)->not->toBeNull()
        ->and(($this->posts)())->toBe(1)
        ->and(($this->nextAt)())->toBe('2026-12-08')
        // Repeated after the row has the decision: nothing to do.
        ->and(($this->queued)())->toBe(0);
});

it('takes a declined payment over at once and issues nothing for it', function () {
    fakturoidDecisionsProvider();
    ($this->decide)(ExternalMoneyLedger::DECLINE);
    $queued = ($this->queued)();
    fakturoidWork($this->s);

    expect($queued)->toBe(1)
        ->and(($this->row)()->capture_status)->toBe('not_captured')
        ->and(($this->posts)())->toBe(0);
});

it('reads the proforma once more when a person decides while its read is already running', function () {
    fakturoidDecisionsProvider();
    // Stands in for the queued job: the person decides after the real read is over, before the job settles.
    $job = new class ($this->s['inboundJob'], fn () => ($this->decide)(ExternalMoneyLedger::ADOPT), $this->posts) implements JobHandlerInterface {
        /** @var list<array{0: string, 1: int}> the payment and the tax documents at the end of each read */
        public array $reads = [];

        /** @var list<mixed> the job row right after the decision */
        public array $during = [];

        public function __construct(private readonly InboundJob $inner, private readonly Closure $decide, private readonly Closure $posts)
        {
        }

        public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
        {
            $outcome = $this->inner->execute($request, $runtime);

            if ($this->reads === []) {
                ($this->decide)();
                $row = DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->whereNotNull('active_key')->sole();
                $this->during = [$row->status, $row->pending_generation > $row->generation];
            }

            $this->reads[] = [(string) DB::table('fakturoid_advances')->value('capture_status'), ($this->posts)()];

            return $outcome;
        }
    };
    $this->s['jobs']->register(InboundJob::TYPE, $job);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
    fakturoidWork($this->s);

    expect($job->during)->toBe(['running', true])
        // The second read is the pending generation: no tax document yet whose job would queue one.
        ->and(array_slice($job->reads, 0, 2))->toBe([['held', 0], ['captured', 0]])
        ->and(($this->posts)())->toBe(1)
        ->and(($this->nextAt)())->toBe('2026-12-08')
        ->and(($this->queued)())->toBe(0);
});

it('ends the same through the hourly pass when the event is lost', function () {
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    $queued = ($this->queued)();
    (new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'], $this->s['clock']))->run();
    fakturoidWork($this->s);

    expect($queued)->toBe(0)
        ->and(($this->row)()->capture_status)->toBe('captured')
        ->and(($this->posts)())->toBe(1)
        ->and(($this->nextAt)())->toBe('2026-12-08');
});

it('believes the ledger, not the event: nothing is queued while the review is open or for a payment it does not know', function (array $event) {
    fakturoidDecisionsProvider()->dispatch(FAKTUROID_DECIDED, [($this->event)($event)]);

    expect(($this->queued)())->toBe(0)->and(($this->row)()->capture_status)->toBe('held');
})->with([
    'still in review' => [[]],
    'another payment' => [['remote_id' => '999999']],
    'another connection' => [['connection_id' => '00000000-0000-4000-8000-000000000000']],
    'another kind' => [['kind' => 'refund']],
    'no id' => [['remote_id' => null]],
]);

it('queues nothing for a connection that is not connected', function () {
    fakturoidDecisionsProvider();
    DB::table('afina_connections')->where('id', $this->s['connection']->id())->update(['status' => 'disabled']);
    ($this->decide)(ExternalMoneyLedger::ADOPT);

    expect(($this->queued)())->toBe(0);
});

it('keeps the decision and logs the error class when the read cannot be queued', function () {
    $app = Container::getInstance();
    $app->instance('log', $log = fakturoidLogger());
    $app->bind(TaskQueue::class, static fn () => throw new RuntimeException('secret detail'));
    fakturoidDecisionsProvider();
    ($this->decide)(ExternalMoneyLedger::ADOPT);

    expect(DB::table(ExternalMoneyLedger::TABLE)->value('state'))->toBe('adopted')
        ->and(json_encode($log))->toContain('RuntimeException')->not->toContain('secret detail');
});

it('queues a read only while the row still waits for what the ledger says', function (array $row, bool $queued) {
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    DB::table('fakturoid_advances')->where('payment_id', $this->paymentId)->update($row);
    fakturoidDecisionsProvider()->dispatch(FAKTUROID_DECIDED, [($this->event)(['decision' => 'take_out', 'state' => 'deallocated'])]);

    expect(($this->queued)())->toBe($queued ? 1 : 0);
})->with([
    'captured already' => [['capture_status' => 'captured', 'hold_reason' => null], false],
    'marked not captured before' => [['capture_status' => 'not_captured', 'hold_reason' => null], true],
    'removed, its withdrawal due' => [['capture_status' => 'removed', 'hold_reason' => 'ledger_withdraw'], true],
    'removed and withdrawn' => [['capture_status' => 'removed', 'hold_reason' => null], false],
    'not in the ledger' => [['ledger_movement' => null], false],
    'another movement' => [['ledger_movement' => '00000000-0000-4000-8000-000000000000'], false],
]);

it('reads the proforma again when a person settles a changed day, which wakes the final invoice waiting on the order', function () {
    ($this->decide)(ExternalMoneyLedger::ADOPT);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
    fakturoidWork($this->s);
    $this->fake->merchant()->changePayment($this->proformaId, $this->paymentId, ['paid_on' => '2026-12-06']);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
    fakturoidWork($this->s);
    // Parked again, on aFina's question about the day.
    DB::table('afina_deliveries')->where('id', $this->delivery)->update(['status' => 'parked', 'next_at' => '2026-12-09 10:00:00.000']);
    DB::table('afina_delivery_wakes')->updateOrInsert(['subject_key' => Subject::of(['source' => FAKTUROID_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])->key(),
        'delivery_id' => $this->delivery]);
    $this->s['inboundQueue']->enqueue($this->s['connection'], $this->proformaId);
    fakturoidWork($this->s);
    $waiting = [DB::table(ExternalMoneyLedger::TABLE)->value('code'), ($this->nextAt)()];

    fakturoidDecisionsProvider();
    ($this->decide)(ExternalMoneyLedger::SETTLED);
    $queued = ($this->queued)();
    fakturoidWork($this->s);

    expect($waiting)->toBe([ExternalMoneyLedger::CASH_REDATED, '2026-12-09'])
        ->and($queued)->toBe(1)
        ->and(($this->nextAt)())->toBe('2026-12-08');
});
