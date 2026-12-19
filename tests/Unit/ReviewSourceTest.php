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

it('offers each code\'s decisions as actions only, with labels and the warnings of lang/en', function (string $code, string $subject, array $details, array $actions, array $confirmed) {
    $item = $this->queue->raise($this->conn, 'live', $code, $subject, $details);
    $found = $this->source->find((string) $item->id)->toArray();

    expect(array_column($found['actions'], 'key'))->toBe($actions)
        ->and($found['closable_by'])->toBe('actions_only')
        ->and($this->source->open(1)[0]->toArray()['actions'])->toBe($found['actions'])
        ->and(array_filter(array_column($found['actions'], 'label'), fn ($l) => str_starts_with($l, 'review_action_')))->toBe([])
        ->and(array_column(array_filter($found['actions'], fn ($a) => $a['confirm'] !== ''), 'key'))->toBe($confirmed)
        ->and($found['remedy'])->toContain('"' . explode(':', $found['actions'][0]['label'])[0] . '"');
})->with([
    'capture hold' => ['POSSIBLE_DUPLICATE_PAYMENT', 'fakturoid_payment:7001', ['reason' => 'duplicate', 'payment_id' => 7001], ['real_payment', 'duplicate'], ['real_payment']],
    'correction total' => ['CORRECTION_TOTAL_MISMATCH', 'order:shop:1001', ['correction_id' => 5, 'total_minor' => -1000], ['accept_total', 'no_refund_payment'], ['accept_total']],
    'proforma change' => ['PROFORMA_ORDER_CHANGED', 'order:shop:1001', ['fields' => ['payload']], ['accept_change'], ['accept_change']],
]);

it('labels a duplicate payment apart from a duplicate refund', function () {
    $item = $this->queue->raise($this->conn, 'live', 'POSSIBLE_DUPLICATE_PAYMENT', 'fakturoid_payment:7001', ['reason' => 'duplicate']);
    $duplicate = $this->source->find((string) $item->id)->toArray()['actions'][1];

    expect($duplicate['key'])->toBe('duplicate')
        ->and($duplicate['label'])->toContain('never record')
        ->and($duplicate['label'])->not->toBe(\Elcreator\aFinaFakturoid\Support\Lang::get('review_action_duplicate'));
});

it('offers no actions on a POSSIBLE_DUPLICATE_PAYMENT the capture did not hold', function (string $subject, array $details) {
    $item = $this->queue->raise($this->conn, 'live', 'POSSIBLE_DUPLICATE_PAYMENT', $subject, $details);

    expect($this->source->find((string) $item->id)->toArray())->toMatchArray(['actions' => [], 'closable_by' => 'any'])
        ->and(fn () => $this->source->resolveWith((string) $item->id, 'real_payment', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and($this->queue->find($item->id)->isOpen())->toBeTrue();
})->with([
    'inbound document' => ['fakturoid_invoice:12', ['invoice_id' => 12, 'payment_ids' => [1, 2]]],
    'payment poster' => ['order:shop:1001', ['invoice_id' => 12, 'legacy_ref' => 'x']],
    'other capture hold' => ['fakturoid_payment:7001', ['reason' => 'over_total']],
]);

it('closes by each action as the resolve or dismiss it stands for, with the actor and a NULL reason when none is given', function (string $code, string $subject, array $details, string $action, string $status) {
    $item = $this->queue->raise($this->conn, 'live', $code, $subject, $details);
    $this->source->resolveWith((string) $item->id, $action, 'mcp:agent', '');
    $closed = $this->queue->find($item->id);

    expect([$closed->status, $closed->resolvedBy, $closed->reason])->toBe([$status, 'mcp:agent', null])
        ->and(fn () => $this->source->resolveWith((string) $item->id, $action, 'mcp:agent', ''))->toThrow(ReviewException::class);
})->with([
    ['POSSIBLE_DUPLICATE_PAYMENT', 'fakturoid_payment:7001', ['reason' => 'duplicate'], 'real_payment', 'resolved'],
    ['POSSIBLE_DUPLICATE_PAYMENT', 'fakturoid_payment:7001', ['reason' => 'duplicate'], 'duplicate', 'dismissed'],
    ['CORRECTION_TOTAL_MISMATCH', 'order:shop:1001', ['correction_id' => 5], 'accept_total', 'resolved'],
    ['CORRECTION_TOTAL_MISMATCH', 'order:shop:1001', ['correction_id' => 5], 'no_refund_payment', 'dismissed'],
    ['PROFORMA_ORDER_CHANGED', 'order:shop:1001', ['fields' => ['payload']], 'accept_change', 'resolved'],
]);

it('refuses another code\'s action and an unknown one, leaving the item open', function () {
    $total = $this->queue->raise($this->conn, 'live', 'CORRECTION_TOTAL_MISMATCH', 'order:shop:1001', ['correction_id' => 5]);
    $change = $this->queue->raise($this->conn, 'live', 'PROFORMA_ORDER_CHANGED', 'order:shop:1001', ['fields' => ['payload']]);

    foreach ([[$total, 'accept_change'], [$total, 'duplicate'], [$total, 'resolve'], [$change, 'accept_total'], [$change, 'dismiss']] as [$item, $action]) {
        expect(fn () => $this->source->resolveWith((string) $item->id, $action, 'manager:3', 'x'))->toThrow(ReviewException::class);
    }

    expect($this->queue->find($total->id)->isOpen())->toBeTrue()->and($this->queue->find($change->id)->isOpen())->toBeTrue();
});

it('decides the new codes in the console and answers plain resolve and dismiss with their decisions', function () {
    $actions = new ReviewActions($this->queue, new RefundLog());
    $run = fn (array $input) => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ReviewsCommand(), $input, $this->queue, $actions);
    $change = (string) $this->queue->raise($this->conn, 'live', 'PROFORMA_ORDER_CHANGED', 'order:shop:1001', ['fields' => ['payload']])->id;
    $payment = (string) $this->queue->raise($this->conn, 'live', 'POSSIBLE_DUPLICATE_PAYMENT', 'fakturoid_payment:7001', ['reason' => 'duplicate'])->id;

    [$dismiss, $dismissOut] = $run(['--dismiss' => $change, '--reason' => 'x']);
    [$resolve, $resolveOut] = $run(['--resolve' => $payment, '--reason' => 'x']);
    [$bothReal] = $run(['--resolve' => $payment, '--both-real' => true, '--reason' => 'x']);
    [$done, $doneOut] = $run(['--decide' => $change, '--action' => 'accept_change', '--reason' => 'checked']);
    [$dup] = $run(['--decide' => $payment, '--action' => 'duplicate', '--reason' => 'bank sent it twice']);

    expect([$dismiss, $resolve, $bothReal, $done, $dup])->toBe([1, 1, 1, 0, 0])
        ->and($dismissOut)->toContain('--action=<decision>')->toContain('accept_change (Accept the change)')
        ->and($resolveOut)->toContain('real_payment (')->toContain('duplicate (Duplicate: never record it)')
        ->and($doneOut)->toContain('resolved')
        ->and($this->queue->find((int) $change)->status)->toBe('resolved')
        ->and($this->queue->find((int) $payment)->status)->toBe('dismissed');
});
