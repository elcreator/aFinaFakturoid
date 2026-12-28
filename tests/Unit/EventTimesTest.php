<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFinaFakturoid\Console\AdvancesCommand;
use Elcreator\aFinaFakturoid\Console\ReviewsCommand;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Refunds\CancellationWaits;
use Elcreator\aFinaFakturoid\Refunds\Corrections;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const FAKTUROID_TIMES_MIGRATION = 'database/migrations/2026_12_28_100001_add_fakturoid_event_times.php';

beforeEach(function () {
    $this->zoneBefore = date_default_timezone_get();

    if (!class_exists(EventTime::class)) {
        $this->markTestSkipped('Needs aFina 0.1.89.');
    }

    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake);
    // EVO runs PHP in the website's time zone.
    $this->site = function (string $zone): void {
        date_default_timezone_set($zone);
        FakturoidTestCore::$config['site_timezone'] = $zone;
    };
    $this->utc = static fn (string $at) => Carbon::parse($at, 'UTC');
    $this->waits = new CancellationWaits($this->s['settings']);
    $this->intent = fn () => $this->s['intents']->open($this->s['connection'], 7, 100, 'CZK', '2026-10-25', 'pay-1', 'key-1');
    $this->classify = fn (string $created, string $now) => $this->s['intents']->classify($this->s['connection']->id(), 7, 'CZK',
        [['id' => 21, 'amount_minor' => 100, 'paid_on' => '2026-10-25', 'created_at' => $created]], 150, new DateTimeImmutable($now));
    $this->refund = function (array $values = []): int {
        return DB::table(RefundLog::TABLE)->insertGetId($values + ['connection_id' => $this->s['connection']->id(), 'environment' => 'test', 'order_source' => 'shop',
            'order_local_id' => '1001', 'fact_ref' => uniqid('', true), 'refund_id' => 'r1', 'amount_minor' => 100, 'currency' => 'CZK', 'refunded_on' => '2026-12-08',
            'status' => RefundLog::REVIEW, 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);
    };
});

afterEach(fn () => date_default_timezone_set($this->zoneBefore));

it('reads when a correction was sent in UTC, as it is written', function (string $zone) {
    ($this->site)($zone);
    $order = $this->s['orders']->put(fakturoidOrder());
    $connection = $this->s['connection'];
    $intent = $this->s['issueIntents']->open($connection, $order, InvoiceIssuer::CORRECTION, Corrections::operationKey($connection, $order, Corrections::CANCEL), 'c-1', 'cancel');
    // 1 January 00:30 in Prague.
    $this->s['issueIntents']->claim($intent, [], static function (): void {
    }, new DateTimeImmutable('2026-12-31T23:30:00Z'));

    $sent = $this->s['cancellations']->correctionSentAt($connection, $order);

    expect($sent->getTimestamp())->toBe(($this->utc)('2026-12-31 23:30:00')->getTimestamp())
        ->and($sent->copy()->setTimezone('Europe/Prague')->format('Y-m-d'))->toBe('2027-01-01');
})->with(['Europe/Bratislava', 'America/New_York', 'Pacific/Auckland']);

it('takes a payment sent in the repeated hour for its own, not for a bank payment', function (string $zone, string $sent) {
    ($this->site)($zone);
    $at = ($this->utc)($sent);
    $this->s['intents']->markSent(($this->intent)(), $at);

    $classes = ($this->classify)($at->copy()->addSeconds(5)->toIso8601String(), $at->copy()->addHours(3)->toIso8601String());

    expect($classes['own'])->toBe([21])
        ->and($classes['foreign'])->toBe([]);
})->with([
    'Bratislava, first' => ['Europe/Bratislava', '2026-10-25 00:30:00'],
    'Bratislava, second' => ['Europe/Bratislava', '2026-10-25 01:30:00'],
    'New York, first' => ['America/New_York', '2026-11-01 05:30:00'],
    'New York, second' => ['America/New_York', '2026-11-01 06:30:00'],
    'Auckland, second' => ['Pacific/Auckland', '2026-04-04 14:30:00'],
]);

it('keeps the window of a payment when the website\'s time zone changes', function () {
    ($this->site)('Europe/Bratislava');
    $this->s['intents']->markSent(($this->intent)(), ($this->utc)('2026-10-20 10:00:00'));
    ($this->site)('America/New_York');

    // The older column reads as another moment now, so the window is the wider one: never a bank payment.
    expect(($this->classify)('2026-10-20T10:00:05Z', '2026-10-21T10:00:00Z')['foreign'])->toBe([]);
});

it('takes the wider window for an older row in the repeated hour, and for one an older worker sent again', function (array $row, string $created) {
    ($this->site)('Europe/Bratislava');
    ($this->intent)();
    DB::table(PaymentIntents::TABLE)->update($row);

    expect(($this->classify)($created, '2026-10-26T00:00:00Z')['own'])->toBe([21]);
})->with([
    'first' => [['first_sent_at' => '2026-10-25 02:30:00', 'sent_at' => '2026-10-25 02:30:00'], '2026-10-25T00:30:05Z'],
    'second' => [['first_sent_at' => '2026-10-25 02:30:00', 'sent_at' => '2026-10-25 02:30:00'], '2026-10-25T01:30:05Z'],
    'sent again by an older worker' => [['first_sent_at' => '2026-10-25 10:00:00', 'first_sent_ts' => 1792918800, 'sent_at' => '2026-10-25 12:00:00', 'sent_ts' => 1792918800], '2026-10-25T11:00:05Z'],
]);

it('gives back both columns of a send that did not leave', function () {
    $intent = ($this->intent)();
    $first = $this->s['intents']->markSent($intent, ($this->utc)('2026-12-08 10:00:00'));
    $second = $this->s['intents']->markSent($intent, ($this->utc)('2026-12-08 11:00:00'));
    $columns = ['first_sent_at', 'first_sent_ts', 'sent_at', 'sent_ts'];
    $sent = (array) DB::table(PaymentIntents::TABLE)->first($columns);
    $this->s['intents']->restoreSent($intent, $second);
    $once = (array) DB::table(PaymentIntents::TABLE)->first($columns);
    $this->s['intents']->restoreSent($intent, $first);

    expect([$sent['first_sent_ts'], $sent['sent_ts']])->toBe([1796724000, 1796727600])
        ->and([$once['first_sent_ts'], $once['sent_ts']])->toBe([1796724000, 1796724000])
        ->and(array_filter((array) DB::table(PaymentIntents::TABLE)->first($columns)))->toBe([]);
});

it('keeps the moment and the zone of a cancellation when the website\'s time zone changes', function () {
    ($this->site)('Europe/Bratislava');
    // 1 January 00:30 in Bratislava.
    $at = ($this->utc)('2026-12-31 23:30:00');
    Carbon::setTestNow(($this->utc)('2027-01-01 08:00:00'));
    $this->waits->begin($this->s['connection'], 'shop', '1001', $at);
    $this->waits->wait($this->s['connection'], 'shop', '1001');
    ($this->site)('America/New_York');
    $this->waits->begin($this->s['connection'], 'shop', '1001', $at);
    $row = DB::table(CancellationWaits::TABLE)->first();

    expect($this->waits->cancelledAt($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe($at->getTimestamp())
        ->and($this->waits->since($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe(($this->utc)('2027-01-01 08:00:00')->getTimestamp())
        ->and([$row->day_zone, $row->day_zone_from, $row->cancelled_at])->toBe(['Europe/Bratislava', 'recorded', '2027-01-01 00:30:00']);
});

it('starts a wait on time after the website moved since the cancellation', function (string $before, string $after) {
    ($this->site)($before);
    Carbon::setTestNow(($this->utc)('2027-01-01 08:00:00'));
    $this->waits->begin($this->s['connection'], 'shop', '1001', ($this->utc)('2026-12-31 23:30:00'));
    ($this->site)($after);
    Carbon::setTestNow(($this->utc)('2027-01-01 09:00:00'));
    $this->waits->wait($this->s['connection'], 'shop', '1001');

    expect($this->waits->since($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe(($this->utc)('2027-01-01 09:00:00')->getTimestamp());
})->with([['America/New_York', 'Pacific/Auckland'], ['Pacific/Auckland', 'America/New_York']]);

it('counts older reviews without seconds by the moment in their own zone', function () {
    ($this->site)('Pacific/Auckland');
    Carbon::setTestNow(($this->utc)('2026-12-31 11:30:00'));
    $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'SUBJECT_AMBIGUOUS', 'order:1');
    DB::table(ReviewQueue::TABLE)->update(['created_ts' => null]);

    foreach (['Pacific/Auckland', 'America/New_York'] as $zone) {
        ($this->site)($zone);
        expect($this->s['reviews']->openCount(($this->utc)('2026-12-31 11:30:00')))->toBe(1)
            ->and($this->s['reviews']->openCount(($this->utc)('2026-12-31 11:30:01')))->toBe(0);
    }

    // 02:30 happened twice; the later one counts.
    DB::table(ReviewQueue::TABLE)->update(['created_at' => '2026-10-25 02:30:00', 'day_zone' => 'Europe/Bratislava']);
    expect($this->s['reviews']->openCount(($this->utc)('2026-10-25 01:00:00')))->toBe(1);
});

it('keeps when a review was raised and changed after the website moved', function (bool $older) {
    ($this->site)('Pacific/Auckland');
    Carbon::setTestNow(($this->utc)('2026-12-31 11:30:00'));
    $raise = fn () => $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'SUBJECT_AMBIGUOUS', 'order:1');
    $id = $raise()->id;
    $older && DB::table(ReviewQueue::TABLE)->update(['created_ts' => null]);
    ($this->site)('America/New_York');
    Carbon::setTestNow(($this->utc)('2027-01-01 08:00:00'));
    $again = $raise();
    Carbon::setTestNow(($this->utc)('2027-01-01 09:00:00'));
    $closed = $this->s['reviews']->resolve($id, 'alice', 'done');

    expect($again->id)->toBe($id)->and($again->count)->toBe(2)
        ->and($again->changed()->getTimestamp())->toBe(($this->utc)('2027-01-01 08:00:00')->getTimestamp())
        ->and($closed->raised()->getTimestamp())->toBe(($this->utc)('2026-12-31 11:30:00')->getTimestamp())
        ->and($closed->changed()->getTimestamp())->toBe(($this->utc)('2027-01-01 09:00:00')->getTimestamp())
        ->and($closed->dayZone)->toBe($older ? 'Pacific/Auckland' : 'America/New_York');
})->with(['with seconds' => [false], 'older, without' => [true]]);

it('starts the wait anew for a cancellation an hour later at the same local time', function () {
    ($this->site)('Europe/Bratislava');
    $begin = fn (string $at) => $this->waits->begin($this->s['connection'], 'shop', '1001', ($this->utc)($at));
    $begin('2026-10-25 00:30:00');
    $this->waits->wait($this->s['connection'], 'shop', '1001');
    $begin('2026-10-25 00:30:00');
    $kept = $this->waits->since($this->s['connection'], 'shop', '1001');
    $begin('2026-10-25 01:30:00');

    expect($kept)->not->toBeNull()
        ->and($this->waits->since($this->s['connection'], 'shop', '1001'))->toBeNull()
        ->and($this->waits->cancelledAt($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe(($this->utc)('2026-10-25 01:30:00')->getTimestamp());
});

it('follows a cancellation an older worker began, and keeps its wait', function () {
    ($this->site)('Europe/Bratislava');
    $this->waits->begin($this->s['connection'], 'shop', '1001', ($this->utc)('2026-12-01 10:00:00'));
    DB::table(CancellationWaits::TABLE)->update(['cancelled_at' => '2026-12-05 11:00:00', 'waiting_since' => '2026-12-05 11:01:00']);
    $this->waits->begin($this->s['connection'], 'shop', '1001', ($this->utc)('2026-12-05 10:00:00'));

    expect($this->waits->cancelledAt($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe(($this->utc)('2026-12-05 10:00:00')->getTimestamp())
        ->and($this->waits->since($this->s['connection'], 'shop', '1001')->getTimestamp())->toBe(($this->utc)('2026-12-05 10:01:00')->getTimestamp());
});

it('keeps when and in which zone a refund was resolved, and names the zone in the console', function () {
    ($this->site)('America/New_York');
    $id = ($this->refund)();
    (new RefundLog())->resolve($id, null, 'by hand', 'alice', new DateTimeImmutable('2026-12-31T23:30:00Z'));
    $row = DB::table(RefundLog::TABLE)->first();
    $advances = new \Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'],
        $this->s['queue'], $this->s['settings'], $this->s['clock']);
    ($this->site)('Europe/Bratislava');
    [, $out] = fakturoidRun(new AdvancesCommand(), ['--resolve-refund' => (string) $id, '--reason' => 'again'], $advances, $this->s['refundDeadlines']);

    // The older column stays in UTC, as it was written before.
    expect([$row->resolved_at, (int) $row->resolved_ts, $row->resolved_zone, $row->resolved_zone_from])
        ->toBe(['2026-12-31 23:30:00', ($this->utc)('2026-12-31 23:30:00')->getTimestamp(), 'America/New_York', 'recorded'])
        ->and($out)->toContain('2026-12-31 18:30:00 America/New_York');
});

it('reads an older resolution in the zone its writer used', function (?string $decision, string $expected) {
    ($this->site)('Europe/Bratislava');
    ($this->refund)(['status' => RefundLog::RESOLVED, 'decision' => $decision, 'resolved_at' => '2026-12-08 12:00:00']);
    $read = fn () => RefundLog::resolvedAt(DB::table(RefundLog::TABLE)->first())->utc()->format('Y-m-d H:i:s');
    $before = $read();
    (require fakturoidPath(FAKTUROID_TIMES_MIGRATION))->up();

    expect([$before, $read()])->toBe([$expected, $expected]);
})->with(['no correction due: local' => [RefundLog::NOT_DUE, '2026-12-08 11:00:00'], 'resolved in the console: UTC' => [null, '2026-12-08 12:00:00'],
    'both real, resolved later: UTC' => [RefundLog::BOTH_REAL, '2026-12-08 12:00:00']]);

it('keeps when a review was raised and closed, and tells it in its zone', function () {
    ($this->site)('Pacific/Auckland');
    Carbon::setTestNow(($this->utc)('2026-12-31 11:30:00')); // 1 January 00:30 there
    $item = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'SUBJECT_AMBIGUOUS', 'order:1');
    ($this->site)('Europe/Bratislava');
    $actions = new ReviewActions($this->s['reviews'], $this->s['refundLog']);
    [, $out] = fakturoidRun(new ReviewsCommand(), [], $this->s['reviews'], $actions, $this->s['allocations']);
    $shown = FakturoidReviewSource::item($this->s['reviews']->find($item->id));
    $counts = [$this->s['reviews']->openCount(($this->utc)('2026-12-31 11:30:00')), $this->s['reviews']->openCount(($this->utc)('2026-12-31 11:30:01'))];
    Carbon::setTestNow(($this->utc)('2027-01-01 12:00:00'));
    $closed = $this->s['reviews']->resolve($item->id, 'alice', 'done');

    expect($out)->toContain('2027-01-01 00:30:00 Pacific/Auckland')
        ->and($item->createdAt)->toBe('2027-01-01 00:30:00')
        ->and($shown->createdAt->getTimestamp())->toBe(($this->utc)('2026-12-31 11:30:00')->getTimestamp())
        ->and($counts)->toBe([1, 0])
        ->and($closed->changed()->getTimestamp())->toBe(($this->utc)('2027-01-01 12:00:00')->getTimestamp())
        ->and($closed->raised()->getTimestamp())->toBe(($this->utc)('2026-12-31 11:30:00')->getTimestamp())
        ->and([$closed->dayZone, $closed->dayZoneFrom])->toBe(['Europe/Bratislava', 'recorded']);
});

it('tells the reviews of a cancellation from those raised at the same local time an hour before', function () {
    ($this->site)('Europe/Bratislava');
    Carbon::setTestNow(($this->utc)('2026-10-25 00:30:00'));
    $item = $this->s['reviews']->raise('c1', 'test', 'CANCEL_UNCONFIRMED', 'order:1');
    // Carbon's frozen clock always tells the second of the two hours; the real one does not.
    DB::table(ReviewQueue::TABLE)->update(['created_ts' => ($this->utc)('2026-10-25 00:30:00')->getTimestamp()]);
    $since = fn (?string $at) => $this->s['reviews']->idsSince('c1', 'CANCEL_UNCONFIRMED', 'order:1', $at === null ? null : ($this->utc)($at));
    $known = [$since('2026-10-25 00:30:00'), $since('2026-10-25 01:00:00'), $since(null)];
    DB::table(ReviewQueue::TABLE)->update(['created_ts' => null]);

    expect($known)->toBe([[$item->id], [], [$item->id]])
        // Not known which hour: counted as raised, so nobody is asked twice.
        ->and($since('2026-10-25 01:00:00'))->toBe([$item->id]);
});

it('migrates older rows once, leaves the repeated hour open and names it in the log', function () {
    ($this->site)('Europe/Bratislava');
    $logger = fakturoidLogger();
    \Illuminate\Container\Container::getInstance()->instance(\Psr\Log\LoggerInterface::class, $logger);
    $migration = require fakturoidPath(FAKTUROID_TIMES_MIGRATION);
    $migration->down();
    $down = Schema::hasColumn(PaymentIntents::TABLE, 'sent_ts') || Schema::hasColumn(ReviewQueue::TABLE, 'day_zone') || Schema::hasColumn(RefundLog::TABLE, 'resolved_zone');
    // Before the migration the package works as it did.
    $this->s['intents']->markSent(($this->intent)(), ($this->utc)('2026-10-20 10:00:00'));
    $item = $this->s['reviews']->raise('c1', 'test', 'SUBJECT_AMBIGUOUS', 'order:1');
    $this->waits->begin($this->s['connection'], 'shop', '1001', ($this->utc)('2026-12-08 09:00:00'));
    $wait = fn (string $order, string $at) => DB::table(CancellationWaits::TABLE)->insertGetId(['connection_id' => 'c1', 'order_source' => 'shop', 'order_local_id' => $order, 'cancelled_at' => $at]);
    $unclear = $wait('1002', '2026-10-25 02:30:00');
    // A run that stopped halfway.
    Schema::table(CancellationWaits::TABLE, static fn ($t) => $t->bigInteger('cancelled_ts')->nullable());
    $migration->up();
    $rows = fn () => [DB::table(CancellationWaits::TABLE)->orderBy('id')->get()->all(), DB::table(PaymentIntents::TABLE)->get()->all(), DB::table(ReviewQueue::TABLE)->get()->all()];
    $first = $rows();
    ($this->site)('America/New_York');
    $migration->up();

    expect($down)->toBeFalse()
        ->and($item->isOpen())->toBeTrue()
        ->and($rows())->toEqual($first)
        ->and((int) $first[0][0]->cancelled_ts)->toBe(($this->utc)('2026-12-08 09:00:00')->getTimestamp())
        ->and($first[0][0]->cancelled_at)->toBe('2026-12-08 10:00:00')
        ->and([$first[0][0]->day_zone, $first[0][0]->day_zone_from])->toBe(['Europe/Bratislava', 'assumed'])
        ->and($first[0][1]->cancelled_ts)->toBeNull()
        ->and((int) $first[1][0]->sent_ts)->toBe(($this->utc)('2026-10-20 10:00:00')->getTimestamp())
        ->and((int) $first[2][0]->created_ts)->toBe(($this->utc)('2026-12-08 10:00:00')->getTimestamp())
        ->and(json_encode($logger->records))->toContain('fakturoid_cancellation_waits.cancelled_at')->toContain("[{$unclear}]");
});
