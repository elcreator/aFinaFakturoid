<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFinaFakturoid\Console\PollCommand;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Inbound\InboundJob;
use Elcreator\aFinaFakturoid\Inbound\InboundTarget;
use Elcreator\aFinaFakturoid\Inbound\Poller;
use Elcreator\aFinaFakturoid\Inbound\PollJob;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\FakeResponse as FR;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    $this->connection = $this->s['connection'];
    $this->issue = function (string $order = '1001', int $total = 12100): array {
        $snapshot = $this->s['orders']->put(fakturoidOrder(['localId' => $order, 'total' => $total]));

        return $this->s['exporter']->export($this->connection, $snapshot, $this->s['client'], InvoiceExporter::MANUAL, null, $this->fake->now());
    };
    $this->cursor = fn () => $this->s['checkpoints']->get(Poller::scope($this->connection))?->cursor ?? [];
    $this->inbound = fn () => DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->whereIn('status', ['queued', 'retry'])->pluck('deduplication_key')->sort()->values()->all();
    $this->gets = fn (string $path) => count($this->fake->calls('GET', "accounts/demo-shop/{$path}"));
});

it('starts a day back, reconciles on its first run and keeps Fakturoid\'s times in the cursor', function () {
    $receipt = ($this->issue)();

    $result = $this->s['poller']->run($this->connection);
    $cursor = ($this->cursor)();
    $updated = $this->fake->record('invoices', $receipt['invoice_id'])['updated_at'];

    expect($result['cursor_saved'])->toBeTrue()
        ->and($result['synced'])->toBe([$receipt['invoice_id']])
        ->and($cursor['scan'])->toBeNull()
        ->and($cursor['updated_since'])->toBe((new DateTimeImmutable($updated))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP'))
        ->and($cursor['reconciled_at'])->toBe('2026-12-08T10:00:00+00:00')
        ->and($cursor['next_at'])->toBe('2026-12-09T10:00:00+00:00')
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('open');
});

it('queues inbound jobs only for invoices of the package named by paid events, and skips the scan then', function () {
    $receipt = ($this->issue)();
    $foreign = $this->s['client']->post('invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data;
    $this->s['poller']->run($this->connection);
    fakturoidTravel($this->fake, 86400 - 600);
    $this->fake->merchant()->pay($receipt['invoice_id']);
    $this->fake->merchant()->pay($foreign['id']);
    fakturoidTravel($this->fake, 600);
    $scans = ($this->gets)('invoices.json');

    // Due for the daily reconcile only tomorrow: move it on so that events alone decide.
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['reconciled_at' => '2026-12-09T09:59:00+00:00'] + $c->cursor);
    $result = $this->s['poller']->run($this->connection);
    $paidAt = end($this->fake->state()->accounts['demo-shop']['events'])['created_at'];

    expect($result['events'])->toBe(2)
        ->and($result['queued'])->toBe([$receipt['invoice_id']])
        ->and(($this->inbound)())->toBe(['doc:' . $receipt['invoice_id']])
        ->and(($this->gets)('invoices.json'))->toBe($scans)
        ->and(($this->cursor)()['paid_since'])->toBe((new DateTimeImmutable($paidAt))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP'));
});

it('scans the index when events do not name their invoice (events_omit_related_objects)', function () {
    $receipt = ($this->issue)();
    $this->s['poller']->run($this->connection);
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['reconciled_at' => '2026-12-08T10:00:00+00:00'] + $c->cursor);
    $this->fake->switch('events_omit_related_objects');
    fakturoidTravel($this->fake, 300);
    $this->fake->merchant()->pay($receipt['invoice_id']);
    fakturoidTravel($this->fake, 60);

    $result = $this->s['poller']->run($this->connection);

    expect($result['queued'])->toBe([])
        ->and($result['synced'])->toBe([$receipt['invoice_id']])
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('paid');
});

it('queues a job instead of syncing from the index when its rows carry no payments (index_omits_payments), only for a change', function () {
    $this->fake->switch('index_omits_payments');
    $receipt = ($this->issue)();
    $first = $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    // A scan without the reconcile (which reads open documents anyway).
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['next_at' => null,
        'scan' => ['since' => '2026-12-07T10:00:00+00:00', 'page' => 1, 'max' => '2026-12-07T10:00:00+00:00', 'reconcile' => false]] + $c->cursor);
    $again = $this->s['poller']->run($this->connection);

    expect($first['queued'])->toBe([$receipt['invoice_id']])
        ->and($first['synced'])->toBe([])
        ->and($again['queued'])->toBe([])
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('open');
});

it('goes on from the page it stopped at, and moves updated_since only once the scan is complete', function () {
    $subject = fakturoidSubject($this->fake);

    for ($i = 0; $i < Poller::PAGES_PER_RUN * Poller::PAGE_SIZE + 3; $i++) {
        $this->s['client']->post('invoices.json', fakturoidInvoiceBody($subject));
    }

    $start = '2026-12-07T10:00:00+00:00';
    $first = $this->s['poller']->run($this->connection);
    $middle = ($this->cursor)();
    $second = $this->s['poller']->run($this->connection);
    $done = ($this->cursor)();

    expect($first['pages'])->toBe(Poller::PAGES_PER_RUN)
        ->and($middle['scan']['page'])->toBe(Poller::PAGES_PER_RUN + 1)
        ->and($middle['updated_since'])->toBe($start)
        ->and($middle['next_at'])->toBe('2026-12-08T10:01:00+00:00')
        ->and($second['pages'])->toBe(1)
        ->and($done['scan'])->toBeNull()
        ->and($done['updated_since'])->toBe('2026-12-08T10:00:00+00:00');
});

it('paces itself by the quota while proformas wait, and daily otherwise or with a webhook', function () {
    $receipt = ($this->issue)();
    $daily = $this->s['poller']->interval($this->connection);
    $target = $this->s['targets']->find($this->connection, $receipt['invoice_id']);
    $this->s['states']->save(new InboundTarget($target->connectionId, $target->environment, 999, 'proforma', 'shop', '1002', null, null), ['status' => 'open']);
    $paced = $this->s['poller']->interval($this->connection);
    $expected = $this->s['quota']->pollInterval($this->connection);
    DB::table('fakturoid_quota')->update(['used' => 10000]);
    $exhausted = $this->s['poller']->interval($this->connection);
    $this->s['webhooks']->install($this->connection, 'https://shop.example/afina/webhooks/' . $this->connection->publicId());
    $hooked = $this->s['poller']->interval($this->s['repo']->get($this->connection->id()));

    expect($daily)->toBe(Poller::DAY_MINUTES)
        ->and($paced)->toBe($expected)
        ->and($paced)->toBeGreaterThanOrEqual(5)
        ->and($exhausted)->toBeGreaterThan($paced)
        ->and($hooked)->toBe(Poller::DAY_MINUTES);
});

it('waits out a rate limit in next_at and succeeds, with the rest of the cursor kept', function () {
    $this->s['poller']->run($this->connection);
    $before = ($this->cursor)();
    $this->fake->inject(Fault::rateLimited(45), 'GET', 'accounts/demo-shop/events/paid.json');

    $result = $this->s['poller']->run($this->connection);
    $after = ($this->cursor)();

    expect($result['rate_limited'])->toBeGreaterThanOrEqual(45)
        ->and($after['paid_since'])->toBe($before['paid_since'])
        ->and(strtotime($after['next_at']) - $this->fake->now()->getTimestamp())->toBeGreaterThanOrEqual(45);
});

it('leaves the cursor alone when another run moved it meanwhile', function () {
    $this->s['poller']->run($this->connection);
    // A second run saves while this one waits for Fakturoid.
    $this->fake->route('GET', '/accounts/{slug}/events/paid.json', function () {
        $this->s['checkpoints']->locked(Poller::scope($this->connection), static fn ($c) => ['paid_since' => '2030-01-01T00:00:00+00:00'] + $c->cursor);

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, []);
    });

    $result = $this->s['poller']->run($this->connection);

    expect($result['cursor_saved'])->toBeFalse()
        ->and(($this->cursor)()['paid_since'])->toBe('2030-01-01T00:00:00+00:00');
});

it('does not poll a connection the hosted service polls', function () {
    $hosted = new Connection($this->connection->id(), 'fakturoid', 'invoicing', 'live', 'demo-shop', 'active', $this->connection->config(), 1, 1, null, false,
        pollingOwner: Connection::POLL_SERVICE);

    expect($this->s['poller']->run($hosted))->toBe(['skipped' => 'polled_elsewhere'])
        ->and($this->s['poller']->due($hosted))->toBeFalse();
});

it('queues a poll from the tick only when next_at has come, and always with --now', function () {
    $command = new PollCommand();
    $run = fn (array $input = []) => fakturoidRun($command, $input, $this->s['connections'], $this->s['poller'], $this->s['queue'], new \Elcreator\aFinaFakturoid\Review\ReviewQueue());
    $polls = fn () => DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count();

    [$code, $out] = $run();
    $queuedFirst = $polls();
    fakturoidWork($this->s);
    $run();
    $notDue = $polls();
    $run(['--now' => true, 'connection' => 'demo-shop']);
    fakturoidTravel($this->fake, 86400);
    $run();

    expect($code)->toBe(0)
        ->and($out)->toContain('1')
        ->and($queuedFirst)->toBe(1)
        ->and($notDue)->toBe(1)
        ->and($polls())->toBeGreaterThanOrEqual(2)
        ->and(DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->value('deduplication_key'))->toBe('poll');
});

it('runs a poll job to success and skips an unusable connection', function () {
    $request = PollJob::request($this->connection);
    $runtime = new class implements \Elcreator\aFina\Jobs\JobRuntime {
        public function jobId(): \Elcreator\aFina\Jobs\JobId
        {
            return new \Elcreator\aFina\Jobs\JobId('0192a4f0-0000-7000-8000-000000000001');
        }

        public function attempt(): int
        {
            return 1;
        }

        public function cancellationRequested(): bool
        {
            return false;
        }

        public function heartbeat(): bool
        {
            return true;
        }

        public function progress(string $message, ?int $percent = null): bool
        {
            return true;
        }
    };

    $ok = $this->s['pollJob']->execute($request, $runtime);
    $this->s['repo']->transitionStatus($this->connection->id(), 'disabled');
    $skipped = $this->s['pollJob']->execute($request, $runtime);

    expect($ok->kind)->toBe('succeeded')
        ->and($skipped->result)->toBe(['skipped' => 'connection_disabled']);
});

it('backs off after a failed run instead of asking Fakturoid every minute', function () {
    $this->s['poller']->run($this->connection);
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['next_at' => null] + $c->cursor);
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/demo-shop/events/paid.json', 100);
    $before = ($this->gets)('events/paid.json');
    $command = new PollCommand();

    for ($minute = 0; $minute < 10; $minute++) {
        fakturoidRun($command, [], $this->s['connections'], $this->s['poller'], $this->s['queue'], new \Elcreator\aFinaFakturoid\Review\ReviewQueue());
        fakturoidWork($this->s);
        fakturoidTravel($this->fake, 60);
    }

    $job = DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->first();

    expect(($this->gets)('events/paid.json') - $before)->toBeLessThanOrEqual(4)
        ->and(strtotime(($this->cursor)()['next_at']))->toBeGreaterThan($this->fake->now()->getTimestamp())
        ->and($job->status)->toBe('succeeded');
});

it('skips a queued poll that is not due unless it was forced', function () {
    $this->s['poller']->run($this->connection);
    $calls = count($this->fake->calls());

    $skipped = $this->s['pollJob']->execute(PollJob::request($this->connection), fakturoidPollRuntime());
    $forced = $this->s['pollJob']->execute(PollJob::request($this->connection, true), fakturoidPollRuntime());

    expect($skipped->result)->toBe(['skipped' => 'not_due'])
        ->and($forced->result['cursor_saved'])->toBeTrue()
        ->and(count($this->fake->calls()))->toBeGreaterThan($calls);
});

it('reads open documents again on the daily reconcile, for what the index cannot show (payments_keep_updated_at)', function () {
    $this->fake->switch('payments_keep_updated_at');
    $this->fake->switch('events_omit_related_objects');
    $receipt = ($this->issue)();
    $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    fakturoidTravel($this->fake, 3600);
    $this->fake->merchant()->pay($receipt['invoice_id'], 50.0);
    fakturoidTravel($this->fake, 86400);
    // Later changes of other documents moved updated_since past this invoice, which the payment did not touch.
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['updated_since' => '2026-12-09T09:00:00+00:00'] + $c->cursor);

    $result = $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    $state = $this->s['states']->find($this->connection->id(), $receipt['invoice_id']);

    expect($result['queued'])->toContain($receipt['invoice_id'])
        ->and($state['payments']['foreign'])->toHaveCount(1);
});

it('polls nothing and syncs nothing while the package is disabled', function () {
    $receipt = ($this->issue)();
    $s = fakturoidInbound($this->fake, ['enabled' => false, 'invoice' => ['taxable_date' => 'issue_date']]);
    $calls = count($this->fake->calls());

    $run = $s['poller']->run($this->connection);
    $s['inboundQueue']->enqueue($this->connection, $receipt['invoice_id']);
    fakturoidWork($s);
    $job = DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->first();

    expect($run)->toBe(['skipped' => 'disabled'])
        ->and($s['poller']->due($this->connection))->toBeFalse()
        ->and(json_decode((string) $job->result, true))->toMatchArray(['skipped' => 'disabled'])
        ->and(count($this->fake->calls()))->toBe($calls);
});

it('seeds documents issued before polling began once, so the daily reconcile reads them', function () {
    $this->fake->switch('index_omits_payments');
    $this->fake->switch('payments_keep_updated_at');
    $receipt = ($this->issue)();
    // Polling starts three days later: updated_since (a day back) no longer finds the invoice.
    fakturoidTravel($this->fake, 3 * 86400);

    $first = $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    $cursor = ($this->cursor)();
    $this->fake->merchant()->pay($receipt['invoice_id'], 50.0);
    fakturoidTravel($this->fake, 86400 + 60);
    $next = $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    $state = $this->s['states']->find($this->connection->id(), $receipt['invoice_id']);

    expect($first['seeded'])->toBe([$receipt['invoice_id']])
        ->and($cursor['seed'])->toBeNull()
        ->and($cursor['seeded_at'])->toBe('2026-12-11T10:00:00+00:00')
        ->and($next['seeded'])->toBe([])
        ->and($next['queued'])->toContain($receipt['invoice_id'])
        ->and($state['status'])->toBe('open')
        ->and($state['payments']['foreign'])->toHaveCount(1);
});

it('seeds from the whole index when Fakturoid refuses the status filter, keeping only unsettled documents', function () {
    $receipt = ($this->issue)();
    $paid = ($this->issue)('1002');
    $this->fake->merchant()->pay($paid['invoice_id']);
    $this->fake->route('GET', '/accounts/{slug}/invoices.json', fn ($r) => isset($r->query['status']) ? FR::invalid('status', 'is not a filter')
        : FR::json(200, !isset($r->query['updated_since']) && (int) ($r->query['page'] ?? 1) === 1 ? $this->fake->records('invoices') : []));

    $result = $this->s['poller']->run($this->connection);
    $cursor = ($this->cursor)();

    expect($result['seed_unfiltered'])->toBeString()
        ->and($result['seeded'])->toBe([$receipt['invoice_id']])
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('open')
        ->and($this->s['states']->find($this->connection->id(), $paid['invoice_id']))->toBeNull()
        ->and($result['cursor_saved'])->toBeTrue()
        ->and($cursor['seed'])->toBeNull()
        ->and($cursor['seeded_at'])->toBe('2026-12-08T10:00:00+00:00');
});

it('seeds in one pass when Fakturoid ignores the status filter, keeping only unsettled documents', function () {
    $receipt = ($this->issue)();
    $paid = ($this->issue)('1002');
    $this->fake->merchant()->pay($paid['invoice_id']);
    $this->fake->route('GET', '/accounts/{slug}/invoices.json', fn ($r) => FR::json(200,
        isset($r->query['status']) && (int) ($r->query['page'] ?? 1) === 1 ? $this->fake->records('invoices') : []));

    $result = $this->s['poller']->run($this->connection);
    $filtered = array_filter($this->fake->calls('GET', 'accounts/demo-shop/invoices.json'), static fn ($c) => isset($c->query['status']));

    expect($result['seeded'])->toBe([$receipt['invoice_id']])
        ->and($filtered)->toHaveCount(1)
        ->and(($this->cursor)()['seeded_at'])->toBe('2026-12-08T10:00:00+00:00');
});

it('finds a settled document deleted in Fakturoid on a later daily pass', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->pay($receipt['invoice_id']);
    $this->s['poller']->run($this->connection);
    $paid = $this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'];
    $this->fake->merchant()->remove($receipt['invoice_id']);
    fakturoidTravel($this->fake, 86400 + 60);

    $daily = $this->s['poller']->run($this->connection);
    fakturoidWork($this->s);
    $review = ($this->s['reviews']->open($this->connection->id()))[0] ?? null;

    expect($paid)->toBe('paid')
        ->and($daily['queued'])->toBe([$receipt['invoice_id']])
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('removed')
        ->and($review?->code)->toBe(\Elcreator\aFinaFakturoid\Exceptions\ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)
        ->and($review?->details)->toMatchArray(['invoice_id' => $receipt['invoice_id'], 'removed' => true]);
});

it('moves updated_since to the start of a scan, so a row updated onto a page already read is found next time', function () {
    $receipt = ($this->issue)();
    $subject = fakturoidSubject($this->fake);
    $last = null;

    for ($i = 0; $i < Poller::PAGES_PER_RUN * Poller::PAGE_SIZE + 3; $i++) {
        $last = $this->s['client']->post('invoices.json', fakturoidInvoiceBody($subject))->data['id'];
    }

    $this->s['poller']->run($this->connection);
    // Our invoice (page 1, read) changes, then one on the last page, after more than the overlap.
    fakturoidTravel($this->fake, 600);
    $this->fake->merchant()->send($receipt['invoice_id']);
    fakturoidTravel($this->fake, 600);
    $this->fake->merchant()->edit($last, ['note' => 'later']);
    $second = $this->s['poller']->run($this->connection);
    $since = ($this->cursor)()['updated_since'];
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['scan' => ['since' => $since, 'page' => 1, 'started' => '2026-12-08T10:20:00+00:00', 'reconcile' => false]] + $c->cursor);
    $third = $this->s['poller']->run($this->connection);

    expect($second['synced'])->not->toContain($receipt['invoice_id'])
        ->and($since)->toBe('2026-12-08T10:00:00+00:00')
        ->and($third['synced'])->toContain($receipt['invoice_id'])
        ->and($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['status'])->toBe('sent');
});

it('reads every page of paid events sharing one time over successive runs, from the page it stopped at', function () {
    $receipt = ($this->issue)();
    $count = (Poller::PAGES_PER_RUN + 1) * Poller::PAGE_SIZE + 5;

    // All at the same second; only the last names an invoice of the package.
    for ($i = 1; $i < $count; $i++) {
        $this->fake->webhooks()->emit('demo-shop', 'invoice_paid', ['id' => 900000 + $i, 'number' => 'X' . $i]);
    }

    $this->fake->webhooks()->emit('demo-shop', 'invoice_paid', ['id' => $receipt['invoice_id'], 'number' => 'ours']);
    $first = $this->s['poller']->run($this->connection);
    $middle = ($this->cursor)();
    $second = $this->s['poller']->run($this->connection);
    $done = ($this->cursor)();

    expect($first['events'])->toBe(Poller::PAGES_PER_RUN * Poller::PAGE_SIZE)
        ->and($first['queued'])->not->toContain($receipt['invoice_id'])
        ->and($middle['paid_scan']['page'])->toBe(Poller::PAGES_PER_RUN + 1)
        ->and($middle['paid_since'])->toBe('2026-12-07T10:00:00+00:00')
        ->and($middle['next_at'])->toBe('2026-12-08T10:01:00+00:00')
        ->and($second['events'])->toBe($count - Poller::PAGES_PER_RUN * Poller::PAGE_SIZE)
        ->and($second['queued'])->toContain($receipt['invoice_id'])
        ->and($done['paid_scan'])->toBeNull()
        ->and($done['paid_since'])->toBe('2026-12-08T10:00:00+00:00');
});

it('tracks a newly issued proforma and pulls the next poll forward to the quota pace, unless a webhook tells', function () {
    ($this->issue)();
    $this->s['poller']->run($this->connection);
    $daily = ($this->cursor)()['next_at'];
    $snapshot = $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $proforma = $this->s['client']->post('invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake), ['document_type' => 'proforma', 'custom_id' => 'p-1002']))->data;
    $this->s['references']->attach(new ReferenceBinding($this->s['orderRefs']->query($this->connection, $snapshot, OrderReferences::ROLE_PROFORMA), (string) $proforma['id'], []));

    $this->s['poller']->openDocumentCreated($this->connection, $proforma['id']);
    $pulled = ($this->cursor)()['next_at'];
    $this->s['poller']->openDocumentCreated($this->connection, $proforma['id']);
    $again = ($this->cursor)()['next_at'];
    $expected = $this->fake->now()->modify('+' . $this->s['quota']->pollInterval($this->connection) . ' minutes')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    $state = $this->s['states']->find($this->connection->id(), $proforma['id']);
    $this->s['checkpoints']->locked(Poller::scope($this->connection), fn ($c) => ['next_at' => $daily] + $c->cursor);
    $this->s['webhooks']->install($this->connection, 'https://shop.example/afina/webhooks/' . $this->connection->publicId());
    $this->s['poller']->openDocumentCreated($this->s['repo']->get($this->connection->id()), $proforma['id']);

    expect($daily)->toBe('2026-12-09T10:00:00+00:00')
        ->and($state)->toMatchArray(['role' => 'proforma', 'status' => 'open'])
        ->and($pulled)->toBe($expected)
        ->and($again)->toBe($pulled)
        ->and(($this->cursor)()['next_at'])->toBe($daily);
});

function fakturoidPollRuntime(): \Elcreator\aFina\Jobs\JobRuntime
{
    return new class implements \Elcreator\aFina\Jobs\JobRuntime {
        public function jobId(): \Elcreator\aFina\Jobs\JobId
        {
            return new \Elcreator\aFina\Jobs\JobId('0192a4f0-0000-7000-8000-000000000002');
        }

        public function attempt(): int
        {
            return 1;
        }

        public function cancellationRequested(): bool
        {
            return false;
        }

        public function heartbeat(): bool
        {
            return true;
        }

        public function progress(string $message, ?int $percent = null): bool
        {
            return true;
        }
    };
}

it('wakes deliveries parked on a review closed in the last minutes on every tick, polling on or off', function () {
    $queue = new \Elcreator\aFinaFakturoid\Review\ReviewQueue();
    $item = $queue->raise($this->connection->id(), 'live', 'PAYMENT_CHANGED', 'fakturoid_payment:9');
    $queue->resolve($item->id, 'manager:1', 'Refund confirmed.');
    $id = (string) \Illuminate\Support\Str::uuid();
    DB::table('afina_deliveries')->insert(['id' => $id, 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'consumer_id' => 'fakturoid.orders', 'status' => 'parked',
        'next_at' => \Carbon\Carbon::now()->addHours(6), 'created_at' => \Carbon\Carbon::now(), 'updated_at' => \Carbon\Carbon::now()]);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => \Elcreator\aFina\Delivery\Subject::of($queue->subject($item->id))->key(), 'delivery_id' => $id]);

    fakturoidRun(new PollCommand(), [], $this->s['connections'], $this->s['poller'], $this->s['queue'], $queue);

    expect(\Carbon\Carbon::parse(DB::table('afina_deliveries')->where('id', $id)->value('next_at'))->lessThanOrEqualTo(\Carbon\Carbon::now()))->toBeTrue();
});
