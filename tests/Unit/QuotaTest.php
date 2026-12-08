<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Quota\ConnectionGuard;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->boot = function (array $package = []) {
        $this->s = fakturoidServices($this->fake, $package);
        $this->connection = fakturoidConnection($this->s);
        $this->fake->clearJournal();
    };
    $this->current = fn () => $this->s['repo']->get($this->connection->id());
    $this->setUsed = fn (int $used) => DB::table('fakturoid_quota')->where('connection_id', $this->connection->id())->where('month', $this->s['quota']->month(($this->current)()))->update(['used' => $used, 'local_used' => $used]);
});

it('counts each answered request, errors and the 401 before a renewal included', function () {
    ($this->boot)();
    $before = $this->s['quota']->used(($this->current)());
    $client = $this->s['clients']->forConnection(($this->current)());

    $client->get('invoices.json');
    $this->fake->expireTokens();
    $client->get('invoices.json');
    fakturoidCatch(fn () => $client->get('invoices/999.json'));

    expect($this->s['quota']->used(($this->current)()) - $before)->toBe(4);
});

it('keeps an exact count when two processes count on the same database', function () {
    ($this->boot)();
    $clock = new Clock(fn () => $this->fake->now());
    $a = new QuotaBudget(new Settings(fakturoidPackage()), $clock);
    $b = new QuotaBudget(new Settings(fakturoidPackage()), $clock);
    ($this->setUsed)(0);

    for ($i = 0; $i < 50; $i++) {
        $a->record(($this->current)());
        $b->record(($this->current)());
    }

    expect($a->used(($this->current)()))->toBe(100)
        ->and(DB::table('fakturoid_quota')->where('connection_id', $this->connection->id())->count())->toBe(1);
});

it('starts a new month at midnight in fakturoid.timezone, not in UTC', function () {
    ($this->boot)();
    fakturoidFreeze($this->fake, '2026-12-31T22:59:00Z');
    $quota = $this->s['quota'];

    $quota->record(($this->current)());
    $december = $quota->month(($this->current)());
    fakturoidTravel($this->fake, 120);
    $quota->record(($this->current)());

    expect($december)->toBe('2026-12')
        ->and($quota->month(($this->current)()))->toBe('2027-01')
        ->and($quota->used(($this->current)()))->toBe(1)
        ->and(DB::table('fakturoid_quota')->where('connection_id', $this->connection->id())->orderBy('month')->pluck('month')->all())->toBe(['2026-12', '2027-01']);
});

it('only raises the count to Fakturoid\'s, and ignores Fakturoid\'s count early in a month', function () {
    ($this->boot)();
    $quota = $this->s['quota'];
    ($this->setUsed)(40);

    $quota->sync(($this->current)(), 10, 3000);
    $lower = $quota->used(($this->current)());
    $quota->sync(($this->current)(), 120, 3000);
    $raised = $quota->used(($this->current)());
    fakturoidFreeze($this->fake, '2026-12-31T23:30:00Z');
    $quota->sync(($this->current)(), 2900, 3000);

    expect([$lower, $raised])->toBe([40, 120])
        ->and($quota->used(($this->current)()))->toBe(0)
        ->and($quota->syncedAt(($this->current)())?->format('Y-m-d H:i'))->toBe('2026-12-31 23:30');
});

it('adds the requests of the hour before a sync to Fakturoid\'s count, which may lag by up to an hour', function () {
    ($this->boot)();
    $quota = $this->s['quota'];
    $quota->sync(($this->current)(), 90, 3000);

    for ($i = 0; $i < 10; $i++) {
        $quota->record(($this->current)());
    }

    $local = $quota->used(($this->current)());
    // Fakturoid's 100 may predate the ten requests: at least 110 have been made.
    $quota->sync(($this->current)(), 100, 3000);
    $afterLagging = $quota->used(($this->current)());
    $quota->record(($this->current)());
    $quota->sync(($this->current)(), 112, 3000);

    expect($local)->toBe(100)
        ->and($afterLagging)->toBe(110)
        ->and($quota->used(($this->current)()))->toBe(113);
});

it('never counts fewer than the requests this package sent itself this month', function () {
    ($this->boot)();
    $quota = $this->s['quota'];
    ($this->setUsed)(40);

    $quota->sync(($this->current)(), 5, 3000);

    expect($quota->used(($this->current)()))->toBe(40);
});

it('enforces what a failed hourly refresh found out before the business request goes out', function (string $kind) {
    ($this->boot)();
    fakturoidTravel($this->fake, 3601);
    $tokens = null;

    if ($kind === 'long 429') {
        $this->fake->inject(Fault::rateLimited(3600), 'GET', 'accounts/*/account.json');
    } else {
        // Grants the API never accepts: the refresh's 401 survives the renewal.
        $tokens = new \Elcreator\aFinaFakturoid\Http\StaticTokenProvider('fake-access-never-valid-1', 'fake-access-never-valid-2');
    }

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)(), $tokens)->get('invoices.json'));

    expect($e)->toBeInstanceOf($kind === 'long 429' ? RateLimited::class : \Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive::class)
        ->and($this->fake->calls('GET', 'accounts/*/invoices.json'))->toBe([])
        ->and(($this->current)()->status())->toBe($kind === 'long 429' ? 'active' : 'needs_reauth');
})->with(['long 429', 'second 401']);

it('refreshes the account at most once an hour from the guard: Fakturoid\'s count plus the requests since the last sync', function () {
    ($this->boot)();
    $client = $this->s['clients']->forConnection(($this->current)());
    $accountReads = fn () => count($this->fake->calls('GET', 'accounts/*/account.json'));

    $client->get('invoices.json');
    $client->get('invoices.json');
    $withinHour = $accountReads();
    fakturoidTravel($this->fake, 3601);
    $this->fake->setApiCallsUsed(FakeFakturoid::ACCOUNT, 700);
    $client->get('invoices.json');
    $client->get('invoices.json');

    expect($withinHour)->toBe(0)
        ->and($accountReads())->toBe(1)
        ->and($this->s['quota']->used(($this->current)()))->toBe(706);
});

it('goes on under continue when the quota is used up, logging it once a day', function () {
    ($this->boot)();
    ($this->setUsed)(3000);
    $client = $this->s['clients']->forConnection(($this->current)());
    $warnings = fn () => count(array_filter($this->s['logger']->records, fn ($r) => $r['message'] === 'afinafakturoid.quota_exhausted'));

    $client->get('invoices.json');
    $client->get('invoices.json');
    $sameDay = $warnings();
    fakturoidTravel($this->fake, 86400);
    $client->get('invoices.json');

    expect($sameDay)->toBe(1)
        ->and($warnings())->toBe(2)
        ->and(count($this->fake->calls('GET', 'accounts/*/invoices.json')))->toBe(3)
        ->and(($this->current)()->isThrottled($this->fake->now()))->toBeFalse();
});

it('throttles until the first day of next month 00:05 under defer, sending nothing but health', function () {
    ($this->boot)(['quota' => ['on_exhausted' => 'defer']]);
    ($this->setUsed)(3000);
    $client = $this->s['clients']->forConnection(($this->current)());

    $e = fakturoidCatch(fn () => $client->get('invoices.json'));
    $again = fakturoidCatch(fn () => $client->post('invoices.json', ['x' => 1]));
    $health = $this->s['manager']->test($this->connection->id());

    expect($e)->toBeInstanceOf(RateLimited::class)
        ->and($e->errorCode)->toBe('QUOTA_EXHAUSTED')
        ->and($e->retryAfterSeconds)->toBe((new DateTimeImmutable('2026-12-31T23:05:00Z'))->getTimestamp() - $this->fake->now()->getTimestamp())
        ->and((new OutcomeMapper())->map($e)->code)->toBe('deferred')
        ->and($again)->toBeInstanceOf(RateLimited::class)
        ->and(($this->current)()->throttledUntil()?->format('Y-m-d H:i:s'))->toBe('2026-12-31 23:05:00')
        ->and($this->fake->calls('GET', 'accounts/*/invoices.json'))->toBe([])
        ->and($this->fake->writes())->toBe([])
        ->and($health->connection->status())->toBe('degraded')
        ->and($health->check->checks['codes'])->toBe('quota_low,quota_exhausted')
        ->and(count($this->fake->calls('GET', 'accounts/*/account.json')))->toBe(1);
});

it('lifts the quota throttle once a higher limit or continue no longer holds requests back', function (array $package) {
    ($this->boot)(['quota' => ['on_exhausted' => 'defer']]);
    ($this->setUsed)(3000);
    fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('invoices.json'));
    $throttled = ($this->current)()->isThrottled($this->fake->now());
    $s = fakturoidServices($this->fake, $package);

    $response = $s['clients']->forConnection(($this->current)())->get('invoices.json');

    expect($throttled)->toBeTrue()
        ->and($response->status)->toBe(200)
        ->and(($this->current)()->throttledUntil())->toBeNull();
})->with([
    'higher limit' => [['quota' => ['monthly' => 5000, 'on_exhausted' => 'defer']]],
    'continue' => [['quota' => ['on_exhausted' => 'continue']]],
]);

it('keeps a 429 throttle that the quota did not set', function () {
    ($this->boot)();
    $this->fake->inject(Fault::rateLimited(3600), 'GET', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('invoices.json'));

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('invoices.json'));

    expect($e)->toBeInstanceOf(RateLimited::class)
        ->and(($this->current)()->throttledUntil())->not->toBeNull();
});

it('sends no business request for a connection that is not usable, even with a fresh grant', function (string $status, bool $checkMayRead) {
    ($this->boot)();
    $this->s['repo']->transitionStatus($this->connection->id(), $status, 'test');

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('invoices.json'));
    try {
        $health = $this->s['clients']->forConnection(($this->current)(), $this->s['clients']->tokens(($this->current)(), true), true, true)->get('account.json')->status;
    } catch (\Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive) {
        $health = 'inactive';
    }

    expect($e)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive::class)
        ->and($this->fake->calls('GET', 'accounts/*/invoices.json'))->toBe([])
        ->and($this->fake->calls('POST', 'oauth/token'))->toBe([])
        ->and($health)->toBe($checkMayRead ? 200 : 'inactive');
})->with([
    'disabled' => ['disabled', false],
    'paused' => ['paused', false],
    'needs_reauth' => ['needs_reauth', true],
    'error' => ['error', true],
    'pending_auth' => ['pending_auth', true],
]);

it('throttles the connection on a 429 that resets in more than 15 minutes and sends nothing until then', function () {
    ($this->boot)();
    $client = $this->s['clients']->forConnection(($this->current)());
    $this->fake->inject(Fault::rateLimited(3600), 'GET', 'accounts/*/invoices.json');

    $first = fakturoidCatch(fn () => $client->get('invoices.json'));
    $waiting = fakturoidCatch(fn () => $client->get('subjects.json'));
    $sentWhileWaiting = count($this->fake->calls('GET', 'accounts/*/subjects.json'));
    $health = $this->s['clients']->forConnection(($this->current)(), null, true, true)->get('account.json');
    $ordinaryHealth = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('account.json'));
    fakturoidTravel($this->fake, 3601);
    $later = $client->get('subjects.json');

    expect($first)->toBeInstanceOf(RateLimited::class)
        ->and(($this->current)()->throttledUntil()?->format('Y-m-d H:i:s'))->toBe('2026-12-08 11:00:00')
        ->and($waiting)->toBeInstanceOf(RateLimited::class)
        ->and($waiting->retryAfterSeconds)->toBe(3600)
        ->and($sentWhileWaiting)->toBe(0)
        ->and($health->status)->toBe(200)
        ->and($ordinaryHealth)->toBeInstanceOf(RateLimited::class)
        ->and($later->status)->toBe(200);
});

it('leaves a short 429 to the delivery wait without throttling the connection', function () {
    ($this->boot)();
    $this->fake->inject(Fault::rateLimited(120), 'GET', 'accounts/*/invoices.json');

    fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('invoices.json'));

    expect(($this->current)()->throttledUntil())->toBeNull();
});

it('spreads the polling budget over the rest of the month', function (int $limit, int $used, int $minutes) {
    fakturoidFreeze($this->fake, '2026-12-16T23:00:00Z');
    ($this->boot)(['quota' => ['monthly' => $limit]]);
    ($this->setUsed)($used);

    expect($this->s['quota']->pollInterval(($this->current)()))->toBe($minutes);
})->with([
    '1 500, nothing used' => [1500, 0, 72],
    '1 500, half used' => [1500, 750, 144],
    '1 500, used up: the rest of the month' => [1500, 1500, 21600],
    '3 000, nothing used' => [3000, 0, 36],
    '3 000, 75 % used' => [3000, 2250, 144],
    '20 000, nothing used' => [20000, 0, 6],
    '20 000, half used' => [20000, 10000, 11],
]);

it('keeps poll.min_minutes as the floor and uses poll.budget_share', function () {
    fakturoidFreeze($this->fake, '2026-12-31T12:00:00Z');
    ($this->boot)(['quota' => ['monthly' => 20000], 'poll' => ['min_minutes' => 15, 'budget_share' => 0.5]]);

    expect($this->s['quota']->pollInterval(($this->current)()))->toBe(15);
});

it('estimates the MVP orders left this month from the requests left', function () {
    ($this->boot)();
    ($this->setUsed)(300);

    expect($this->s['quota']->estimateOrdersLeft(($this->current)()))->toBe(300)
        ->and($this->s['quota']->usage(($this->current)()))->toMatchArray(['used' => 300, 'limit' => 3000, 'share' => 0.1, 'orders_left' => 300])
        ->and(QuotaBudget::REQUESTS_PER_ORDER)->toBe(9);
});

it('takes the limit from quota.monthly, the account, or the plan table', function () {
    ($this->boot)();
    $connection = ($this->current)();
    $numeric = new QuotaBudget(new Settings(fakturoidPackage(['quota' => ['monthly' => '5000']])));
    $fromPlan = $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', 'demo-shop', $connection->status(),
        array_replace($connection->config(), ['account' => ['plan' => 'Na maximum'] + $connection->config()['account']]), $connection->configRevision()));
    $fromPlan = $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', 'demo-shop', $fromPlan->status(),
        array_replace_recursive($fromPlan->config(), ['account' => ['api_calls_limit' => null]]), $fromPlan->configRevision()));

    expect($this->s['quota']->limit($connection))->toBe(3000)
        ->and($numeric->limit($connection))->toBe(5000)
        ->and($this->s['quota']->limit($fromPlan))->toBe(20000);
});

it('treats only GET of the check\'s exact reads as health reads', function (string $method, string $path, bool $exempt) {
    expect(ConnectionGuard::health($method, $path))->toBe($exempt);
})->with([
    ['GET', '/user.json', true],
    ['GET', '/accounts/demo-shop/account.json', true],
    ['GET', '/accounts/demo-shop/bank_accounts.json', true],
    ['GET', '/accounts/demo-shop/number_formats/invoices.json', true],
    ['POST', '/accounts/demo-shop/account.json', false],
    ['PATCH', '/accounts/demo-shop/bank_accounts.json', false],
    ['GET', '/accounts/demo-shop/subjects/user.json', false],
    ['GET', '/accounts/demo-shop/invoices/1/account.json', false],
    ['GET', '/accounts/demo-shop/invoices.json', false],
    ['GET', '/accounts/demo-shop/subjects.json', false],
]);

it('sends nothing for a paused or disabled connection, not even a health read, while a grant is cached', function (string $status, bool $checking) {
    ($this->boot)();
    $this->s['repo']->transitionStatus($this->connection->id(), $status, 'test');

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)(), $this->s['clients']->tokens(($this->current)(), true), true, $checking)->get('account.json'));

    expect($e)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive::class)
        ->and($this->fake->calls())->toBe([]);
})->with([
    'paused' => ['paused', false],
    'disabled' => ['disabled', false],
    'paused, check client' => ['paused', true],
    'disabled, check client' => ['disabled', true],
]);

it('lets only the check client read health for a connection that needs to be connected again', function () {
    ($this->boot)();
    $this->s['repo']->transitionStatus($this->connection->id(), 'needs_reauth', 'test');

    $ordinary = fakturoidCatch(fn () => $this->s['clients']->forConnection(($this->current)())->get('account.json'));
    $sentByOrdinary = $this->fake->calls();
    $checked = $this->s['clients']->forConnection(($this->current)(), $this->s['clients']->tokens(($this->current)(), true), true, true)->get('account.json');

    expect($ordinary)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive::class)
        ->and($sentByOrdinary)->toBe([])
        ->and($checked->status)->toBe(200);
});

it('hands out no cached grant for a connection that may not send', function (string $status) {
    ($this->boot)();
    $this->s['repo']->transitionStatus($this->connection->id(), $status, 'test');

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens(($this->current)())->token());

    expect($e)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive::class);
})->with(['paused', 'disabled', 'needs_reauth']);

it('returns a write Fakturoid accepted even when counting it fails, and logs the failure', function () {
    ($this->boot)();
    $client = $this->s['clients']->forConnection(($this->current)());
    $client->get('invoices.json');
    DB::statement("CREATE TRIGGER fakturoid_quota_broken BEFORE UPDATE OF used ON fakturoid_quota BEGIN SELECT RAISE(ABORT, 'quota store down'); END");

    $created = $client->post('subjects.json', ['name' => 'Jana Example']);

    expect($created->status)->toBe(201)
        ->and(count($this->fake->writes('accounts/*/subjects.json')))->toBe(1)
        ->and(array_column($this->s['logger']->records, 'message'))->toContain('afinafakturoid.quota_record_failed')
        ->and(json_encode($this->s['logger']->records))->not->toContain('quota store down');
});
