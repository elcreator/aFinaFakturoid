<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;

beforeEach(function () {
    fakturoidBoot();
    Carbon::setTestNow('2026-12-08 10:00:00');
    $this->queue = new ReviewQueue();
    $this->source = new FakturoidReviewSource(fn () => $this->queue, fn () => new ReviewActions($this->queue, new RefundLog()));
    $this->conn = '11111111-2222-3333-4444-555555555555';
});

it('lists the open items of all connections oldest first, by page and code, with the title and remedy of lang/en', function () {
    $first = $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:1001', ['subject_ids' => [100001, 100002], 'customer_email' => 'a@b.cz']);
    $this->queue->raise($this->conn, 'live', 'SUBJECT_AMBIGUOUS', 'order:shop:1001', ['subject_ids' => [100001, 100002], 'customer_email' => 'a@b.cz']);
    $closed = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:1002');
    $this->queue->resolve($closed->id, 'admin', 'done');
    $this->queue->raise('99999999-2222-3333-4444-555555555555', 'test', 'SOMETHING_NEW', 'order:shop:1003');

    $all = $this->source->open(1);
    $item = $all[0]->toArray();

    expect($this->source->key())->toBe('fakturoid')
        ->and(array_map(fn ($i) => $i->code, $all))->toBe(['SUBJECT_AMBIGUOUS', 'SOMETHING_NEW'])
        ->and($item)->toMatchArray(['id' => (string) $first->id, 'subject' => 'order:shop:1001', 'created_at' => '2026-12-08T10:00:00Z'])
        ->and($item['title'])->not->toContain('error_')
        ->and($item['remedy'])->toContain('duplicate contacts')
        ->and($item['details'])->toBe(['connection_id' => $this->conn, 'count' => '2', 'subject_ids' => '100001, 100002'])
        ->and($all[1]->title)->toBe('Fakturoid review SOMETHING_NEW')
        ->and($all[1]->remedy)->not->toBe('')
        ->and(array_map(fn ($i) => $i->code, $this->source->open(1, ['code' => 'SOMETHING_NEW'])))->toBe(['SOMETHING_NEW'])
        ->and($this->source->open(1, ['code' => 'bad code']))->toBe([])
        ->and($this->source->open(2))->toBe([]);
});

it('pages by ReviewSource::PAGE_SIZE and counts open items since a time', function () {
    foreach (range(1, ReviewSource::PAGE_SIZE + 1) as $n) {
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00')->addMinutes($n));
        $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', "order:shop:{$n}");
    }

    expect($this->source->open(1))->toHaveCount(ReviewSource::PAGE_SIZE)
        ->and(array_map(fn ($i) => $i->subject, $this->source->open(2)))->toBe(['order:shop:' . (ReviewSource::PAGE_SIZE + 1)])
        ->and($this->source->openCount())->toBe(ReviewSource::PAGE_SIZE + 1)
        ->and($this->source->openCount(new DateTimeImmutable('2026-12-08 10:50:00')))->toBe(2);
});

it('resolves and dismisses with the actor and reason, and refuses unknown, closed and malformed ids as ReviewException', function () {
    $a = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:1');
    $b = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:2');

    $this->source->resolve((string) $a->id, 'manager:3', 'downloaded');
    $this->source->dismiss((string) $b->id, 'manager:3', 'not needed');

    expect([$this->queue->find($a->id)->status, $this->queue->find($a->id)->resolvedBy, $this->queue->find($a->id)->reason])->toBe(['resolved', 'manager:3', 'downloaded'])
        ->and($this->queue->find($b->id)->status)->toBe('dismissed')
        ->and(fn () => $this->source->resolve((string) $a->id, 'manager:3', 'again'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->dismiss('999', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->resolve('1 OR 1', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->resolve('01', 'manager:3', 'x'))->toThrow(ReviewException::class);

    $c = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:3');
    expect(fn () => $this->source->resolve((string) $c->id, 'manager:3', '  '))->toThrow(ReviewException::class)
        ->and($this->queue->find($c->id)->isOpen())->toBeTrue();
});

it('lets a database error through instead of reporting the item as closed', function () {
    $a = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:1');
    \Illuminate\Support\Facades\DB::statement('CREATE TRIGGER fail_close BEFORE UPDATE ON fakturoid_reviews BEGIN SELECT RAISE(ABORT, \'disk full\'); END');

    expect(fn () => $this->source->resolve((string) $a->id, 'manager:3', 'downloaded'))->toThrow(\Illuminate\Database\QueryException::class);
});

it('finds an open item as open() lists it, with no decisions for an ordinary code, and null for unknown, closed and malformed ids', function () {
    $a = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:1');
    $b = $this->queue->raise($this->conn, 'live', 'PDF_NOT_READY', 'order:shop:2');
    $this->queue->dismiss($b->id, 'admin', 'not needed');

    expect($this->source->find((string) $a->id)->toArray())->toBe($this->source->open(1)[0]->toArray())
        ->and($this->source->find((string) $a->id)->toArray())->toMatchArray(['actions' => [], 'closable_by' => 'any'])
        ->and($this->source->find((string) $b->id))->toBeNull()
        ->and($this->source->find('999'))->toBeNull()
        ->and($this->source->find('1 OR 1'))->toBeNull()
        ->and(fn () => $this->source->resolveWith((string) $a->id, 'duplicate', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->resolveWith('01', 'duplicate', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and($this->queue->find($a->id)->isOpen())->toBeTrue();
});
