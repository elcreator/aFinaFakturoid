<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    Carbon::setTestNow('2026-12-08 10:00:00');
    $this->queue = new ReviewQueue();
    $this->conn = '11111111-2222-3333-4444-555555555555';
});

it('opens one item per connection, code and subject and counts the repeats on it', function () {
    $first = $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:1001', ['subject_ids' => [100001, 100002]]);
    Carbon::setTestNow('2026-12-08 11:00:00');
    $again = $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:1001', ['subject_ids' => [100001, 100002, 100003]]);
    $other = $this->queue->raise($this->conn, 'live', 'SUBJECT_ID_MISMATCH', 'order:shop:1001');

    expect($again->id)->toBe($first->id)
        ->and($again->count)->toBe(2)
        ->and($again->details)->toBe(['subject_ids' => [100001, 100002, 100003]])
        ->and($again->updatedAt)->toContain('11:00:00')
        ->and($other->id)->not->toBe($first->id)
        ->and(DB::table('fakturoid_reviews')->count())->toBe(2);
});

it('frees the slot when an item is resolved or dismissed, so the problem coming back opens a new item', function () {
    $item = $this->queue->raise($this->conn, 'live', 'PLAN_SUBJECT_LIMIT', 'order:shop:7');
    $resolved = $this->queue->resolve($item->id, 'manager:1', 'Upgraded the plan, redelivered.');
    $reopened = $this->queue->raise($this->conn, 'live', 'PLAN_SUBJECT_LIMIT', 'order:shop:7');
    $dismissed = $this->queue->dismiss($reopened->id, 'manager:1', 'Invoiced by hand.');

    expect($resolved->status)->toBe(ReviewItem::RESOLVED)
        ->and($resolved->resolvedBy)->toBe('manager:1')
        ->and($reopened->id)->not->toBe($item->id)
        ->and($reopened->count)->toBe(1)
        ->and($dismissed->status)->toBe(ReviewItem::DISMISSED)
        ->and($this->queue->findOpen($this->conn, 'PLAN_SUBJECT_LIMIT', 'order:shop:7'))->toBeNull()
        ->and(fn () => $this->queue->resolve($item->id, 'manager:1', 'again'))->toThrow(\RuntimeException::class, 'not open')
        ->and(fn () => $this->queue->dismiss($reopened->id, '', 'no actor'))->toThrow(\InvalidArgumentException::class);
});

it('resolves several items at once, skipping one closed meanwhile, and refuses a missing operator or reason', function () {
    $a = $this->queue->raise($this->conn, 'live', 'PAYMENT_REMOVED', 'fakturoid_payment:1');
    $b = $this->queue->raise($this->conn, 'live', 'PAYMENT_REMOVED', 'fakturoid_payment:2');
    $this->queue->dismiss($b->id, 'operator', 'Handled by hand.');

    $closed = $this->queue->resolveAll([$a->id => 'Back in Fakturoid.', $b->id => 'Back in Fakturoid.'], 'afinafakturoid');

    expect($closed)->toBe([$a->id])
        ->and($this->queue->find($a->id)?->status)->toBe(ReviewItem::RESOLVED)
        ->and($this->queue->find($a->id)?->reason)->toBe('Back in Fakturoid.')
        ->and($this->queue->find($b->id)?->status)->toBe(ReviewItem::DISMISSED)
        ->and($this->queue->resolveAll([], 'afinafakturoid'))->toBe([])
        ->and(fn () => $this->queue->resolveAll([$a->id => ' '], 'afinafakturoid'))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $this->queue->resolveAll([$a->id => 'x'], ''))->toThrow(\InvalidArgumentException::class);
});

it('keeps personal data out of the details and the reason', function () {
    $item = $this->queue->raise($this->conn, 'live', 'SUBJECT_ID_MISMATCH', 'order:shop:9', [
        'subject_id' => 100004,
        'fields' => ['registration_no', 'vat_no'],
        'email' => 'jana@example.test',
        'customer_name' => 'Jana Example',
        'billing_street' => 'Ukázková 1',
        'note' => 'written by jana@example.test',
        'nested' => ['a' => ['b' => 1]],
        'long' => str_repeat('x', 300),
    ]);
    $closed = $this->queue->resolve($item->id, 'manager:1', 'Called jana@example.test');

    expect(array_keys($item->details))->toBe(['subject_id', 'fields', 'note', 'long'])
        ->and($item->details['note'])->not->toContain('jana@example.test')
        ->and(mb_strlen($item->details['long']))->toBeLessThanOrEqual(200)
        ->and($closed->reason)->not->toContain('jana@example.test')
        ->and((string) DB::table('fakturoid_reviews')->value('details'))->not->toContain('Jana');
});

it('pages open items by connection and code, and lists those of one subject', function () {
    $a = $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:1');
    $b = $this->queue->raise($this->conn, 'live', 'PLAN_SUBJECT_LIMIT', 'order:shop:1');
    $this->queue->raise('99999999-2222-3333-4444-555555555555', 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:2');
    $this->queue->resolve($b->id, 'manager:1', 'done');
    $c = $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:3');

    expect(array_map(fn (ReviewItem $i) => $i->id, $this->queue->open($this->conn)))->toBe([$a->id, $c->id])
        ->and(array_map(fn (ReviewItem $i) => $i->id, $this->queue->open($this->conn, 'SUBJECT_AMBIGUOUS', 1, $a->id)))->toBe([$c->id])
        ->and($this->queue->open(null, 'SUBJECT_AMBIGUOUS'))->toHaveCount(3)
        ->and(array_map(fn (ReviewItem $i) => $i->code, $this->queue->openFor($this->conn, 'order:shop:1')))->toBe(['SUBJECT_AMBIGUOUS']);
});

it('refuses malformed codes and subject keys', function () {
    expect(fn () => $this->queue->raise($this->conn, 'live', 'lower', 'order:1'))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', str_repeat('k', 129)))->toThrow(\InvalidArgumentException::class);
});

it('settles a delivery that needs a review as succeeded with the code; without the queue it is permanent with the remedy', function () {
    $connection = new Connection($this->conn, 'fakturoid', 'invoicing', 'live', 'demo-shop', 'active', [], 1, 1, null, true);
    $error = new ReviewRequired(ReviewRequired::PLAN_SUBJECT_LIMIT, 'The plan allows no more contacts.', 'order:shop:5', ['plan' => 'zdarma']);

    $outcome = $this->queue->settle($error, $connection);
    $this->queue->settle($error, $connection);
    $fallback = (new OutcomeMapper())->map($error);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['review' => 'PLAN_SUBJECT_LIMIT'])
        ->and($this->queue->findOpen($this->conn, 'PLAN_SUBJECT_LIMIT', 'order:shop:5')->count)->toBe(2)
        ->and($fallback->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($fallback->remedy)->toBe('aFinaFakturoid::global.remedy_plan_subject_limit');
});

it('leaves a wake signal for the subject when it closes an item, so a park later in a running delivery is due at once', function () {
    $signals = fn (int $id) => DB::table('afina_wake_signals')->where('subject_key', \Elcreator\aFina\Delivery\Subject::of(ReviewQueue::subject($id))->key())->count();
    $item = $this->queue->raise($this->conn, 'live', 'PAYMENT_CHANGED', 'fakturoid_payment:1');
    $other = $this->queue->raise($this->conn, 'live', 'PAYMENT_CHANGED', 'fakturoid_payment:2');

    $this->queue->dismiss($item->id, 'manager:1', 'Refund confirmed.');

    expect(fn () => $this->queue->resolve($item->id, 'manager:1', 'Again.'))->toThrow(\RuntimeException::class)
        ->and($signals($item->id))->toBe(1)
        ->and($signals($other->id))->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});
