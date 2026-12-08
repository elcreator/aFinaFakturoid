<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Inbound\InboundJob;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Elcreator\aFinaFakturoid\Testing\FakeResponse as FR;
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
    // What a webhook or a poll does: queue the document, then let the worker run.
    $this->sync = function (int $invoiceId): array {
        $id = $this->s['inboundQueue']->enqueue($this->connection, $invoiceId);
        fakturoidWork($this->s);
        $row = DB::table('afina_jobs')->where('id', $id->value)->first();

        return json_decode((string) $row->result, true) ?? [];
    };
    $this->state = fn (int $id) => $this->s['states']->find($this->connection->id(), $id);
    $this->reviews = fn (?string $code = null) => array_values(array_filter($this->s['reviews']->open($this->connection->id()),
        static fn ($r) => $code === null || $r->code === $code));
    $this->document = fn (string $id) => $this->s['queries']->find($id);
});

// ---- K44 statuses --------------------------------------------------------------------------------------------

it('reports a send in Fakturoid to K44 as delivery sent at Fakturoid\'s time, once', function () {
    $receipt = ($this->issue)();
    fakturoidTravel($this->fake, 3600);
    $this->fake->merchant()->send($receipt['invoice_id']);
    $sentAt = $this->fake->record('invoices', $receipt['invoice_id'])['sent_at'];
    fakturoidTravel($this->fake, 600);

    $first = ($this->sync)($receipt['invoice_id']);
    $again = ($this->sync)($receipt['invoice_id']);
    $document = ($this->document)($receipt['document_id']);
    $history = DB::table('afina_document_statuses')->where('document_id', DB::table('afina_documents')->where('uuid', $receipt['document_id'])->value('id'))
        ->where('dimension', DocumentStatus::DELIVERY)->get();

    expect($first['k44'])->toBe(['delivery:sent'])
        ->and($again['k44'])->toBe([])
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and($history)->toHaveCount(1)
        ->and(substr((string) $history[0]->status_at, 0, 19))->toBe((new DateTimeImmutable($sentAt))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
});

it('reports a cancellation in Fakturoid as lifecycle cancelled at its time, and a removed cancellation as a review only', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->cancel($receipt['invoice_id']);

    $cancelled = ($this->sync)($receipt['invoice_id']);
    $this->fake->merchant()->undoCancel($receipt['invoice_id']);
    $restored = ($this->sync)($receipt['invoice_id']);
    $again = ($this->sync)($receipt['invoice_id']);
    $review = ($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0] ?? null;

    expect($cancelled['k44'])->toBe(['lifecycle:cancelled'])
        ->and(($this->document)($receipt['document_id'])->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::CANCELLED)
        ->and($restored['reviews'])->toBe([ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE])
        ->and($again['reviews'])->toBe([])
        ->and($review->details)->toMatchArray(['reason' => 'cancellation_removed', 'invoice_id' => $receipt['invoice_id']])
        ->and($review->count)->toBe(1)
        ->and(($this->state)($receipt['invoice_id'])['status'])->toBe('open');
});

it('raises DOCUMENT_CHANGED_AFTER_ISSUE once for an edit of issued content and leaves K44 as issued', function () {
    $receipt = ($this->issue)();
    $before = ($this->document)($receipt['document_id']);
    $this->fake->merchant()->edit($receipt['invoice_id'], ['number' => '2026-9999', 'total' => 150.0]);

    $first = ($this->sync)($receipt['invoice_id']);
    $again = ($this->sync)($receipt['invoice_id']);
    $review = ($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0];
    $after = ($this->document)($receipt['document_id']);

    expect($first['reviews'])->toBe([ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE])
        ->and($again['reviews'])->toBe([])
        ->and($review->details['fields'])->toBe(['number', 'total'])
        ->and($review->subjectKey)->toBe('order:shop:1001')
        ->and([$after->number, $after->totals->total->amount_minor])->toBe([$before->number, $before->totals->total->amount_minor]);
});

it('raises a new review when the content changes again, but not for a change of what is not frozen', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->edit($receipt['invoice_id'], ['note' => 'Thank you', 'due_on' => '2027-01-31']);
    $untouched = ($this->sync)($receipt['invoice_id']);
    $this->fake->merchant()->edit($receipt['invoice_id'], ['number' => '2026-9998']);
    $first = ($this->sync)($receipt['invoice_id']);
    $this->fake->merchant()->edit($receipt['invoice_id'], ['number' => '2026-9997']);
    $second = ($this->sync)($receipt['invoice_id']);

    expect($untouched['reviews'])->toBe([])
        ->and($first['reviews'])->toBe([ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE])
        ->and($second['reviews'])->toBe([ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE])
        ->and(($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0]->count)->toBe(2);
});

it('raises a review once when Fakturoid no longer has the document', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->remove($receipt['invoice_id']);

    $first = ($this->sync)($receipt['invoice_id']);
    $again = ($this->sync)($receipt['invoice_id']);

    expect($first)->toMatchArray(['status' => 'removed', 'reviews' => [ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE]])
        ->and($again['reviews'])->toBe([])
        ->and(($this->reviews)(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)[0]->details)->toMatchArray(['removed' => true])
        ->and(($this->state)($receipt['invoice_id'])['status'])->toBe('removed');
});

it('changes nothing twice when events come late or out of order', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->send($receipt['invoice_id']);
    $this->fake->merchant()->cancel($receipt['invoice_id']);

    $first = ($this->sync)($receipt['invoice_id']);
    $late = ($this->sync)($receipt['invoice_id']);

    expect($first['k44'])->toEqualCanonicalizing(['lifecycle:cancelled', 'delivery:sent'])
        ->and($late['k44'])->toBe([])
        ->and($late['reviews'])->toBe([]);
});

it('skips a document the package does not reference, and retries while Fakturoid is limited', function () {
    $foreign = $this->s['client']->post('invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data;
    $skipped = ($this->sync)($foreign['id']);
    $receipt = ($this->issue)();
    $this->fake->inject(Fault::rateLimited(40), 'GET', "accounts/demo-shop/invoices/{$receipt['invoice_id']}.json");
    $this->s['inboundQueue']->enqueue($this->connection, $receipt['invoice_id']);
    $this->s['worker']->run(10);
    $job = DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->where('deduplication_key', 'doc:' . $receipt['invoice_id'])->first();

    expect($skipped)->toMatchArray(['skipped' => 'unknown_document'])
        ->and($job->status)->toBe('retry')
        ->and(strtotime((string) $job->available_at) - $this->fake->now()->getTimestamp())->toBeGreaterThanOrEqual(39);
});

it('refuses a snapshot older than the state, and one of the same version unless just read', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    $target = $this->s['targets']->find($this->connection, $invoiceId);
    $old = $this->fake->record('invoices', $invoiceId);
    fakturoidTravel($this->fake, 600);
    $this->fake->merchant()->send($invoiceId);
    $new = $this->fake->record('invoices', $invoiceId);

    $applied = $this->s['sync']->apply($this->connection, $target, $new);
    $older = $this->s['sync']->apply($this->connection, $target, $old, fresh: true);
    $same = $this->s['sync']->apply($this->connection, $target, $new);
    $reread = $this->s['sync']->apply($this->connection, $target, $new, fresh: true);
    $state = ($this->state)($invoiceId);

    expect($new['updated_at'])->not->toBe($old['updated_at'])
        ->and($applied['k44'])->toBe(['delivery:sent'])
        ->and($older)->toBe(['invoice_id' => $invoiceId, 'skipped' => 'stale'])
        ->and($same)->toBe(['invoice_id' => $invoiceId, 'skipped' => 'stale'])
        ->and($reread)->toHaveKey('k44')
        ->and($state['status'])->toBe('sent')
        ->and($state['sent_at'])->toBe($new['sent_at'])
        ->and($state['remote_updated_at'])->toBe($new['updated_at']);
});

it('reads the document again after a job when an event for it came while the job ran', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    $reads = 0;
    // The first read answers the document as it was, while a payment lands and its webhook queues the document again.
    $this->fake->route('GET', '/accounts/{slug}/invoices/{id}.json', function ($request) use (&$reads, $invoiceId) {
        $record = $this->fake->record('invoices', (int) $request->params['id']);

        if (++$reads === 1) {
            $this->fake->merchant()->pay($invoiceId);
            $this->s['inboundQueue']->enqueue($this->connection, $invoiceId);
        }

        return FR::json(200, $record);
    });

    $this->s['inboundQueue']->enqueue($this->connection, $invoiceId);
    fakturoidWork($this->s);

    expect($reads)->toBe(2)
        ->and(($this->state)($invoiceId)['status'])->toBe('paid')
        ->and(DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->whereIn('status', ['queued', 'running', 'retry'])->count())->toBe(0);
});

// ---- Payments (rule 3) ---------------------------------------------------------------------------------------

it('takes the package\'s own bound payment as its own, with no review', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured());

    $result = ($this->sync)($delivered->receipt['invoice_id']);

    expect($result['payments'])->toMatchArray(['own' => [$delivered->receipt['payment_id']], 'foreign' => [], 'ambiguous' => []])
        ->and($result['reviews'])->toBe([])
        ->and(($this->state)($delivered->receipt['invoice_id'])['status'])->toBe('paid');
});

it('binds a pending own payment met before the answer, and the poster then sends nothing again', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    // The answer to the payment is lost: the intent stays pending while the payment exists in Fakturoid.
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/demo-shop/invoices/*/payments.json');
    $first = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000e1']));
    $invoice = array_values(array_filter($this->fake->records('invoices'), static fn ($i) => $i['document_type'] === 'invoice'))[0];
    $pending = DB::table(PaymentIntents::TABLE)->value('status');
    $early = ($this->sync)($invoice['id']);
    // Bound only once the send window has passed: until then our write and another may both still land.
    fakturoidTravel($this->fake, 151);

    $synced = ($this->sync)($invoice['id']);
    $posts = count($this->fake->calls('POST', "accounts/demo-shop/invoices/{$invoice['id']}/payments.json"));
    $again = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['eventId' => '0192a4f0-0000-7000-8000-0000000000e1']));

    expect($pending)->toBe('pending')
        ->and($early['payments']['pending'])->toBe([$invoice['payments'][0]['id']])
        ->and($early['reviews'])->toBe([])
        ->and($synced['payments']['own'])->toBe([$invoice['payments'][0]['id']])
        ->and($synced['reviews'])->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->get()->map(fn ($r) => [$r->status, (int) $r->payment_id])->all())->toBe([['posted', $invoice['payments'][0]['id']]])
        ->and($again->receipt['payment_id'] ?? null)->toBe($invoice['payments'][0]['id'])
        ->and(count($this->fake->calls('POST', "accounts/demo-shop/invoices/{$invoice['id']}/payments.json")))->toBe($posts)
        ->and(count($this->fake->record('invoices', $invoice['id'])['payments']))->toBe(1);
});

it('binds nothing when payments of the same amount and day cannot be told apart, and asks a person', function () {
    $receipt = ($this->issue)();
    DB::table(PaymentIntents::TABLE)->insert(['connection_id' => $this->connection->id(), 'environment' => 'live', 'document_id' => $receipt['invoice_id'], 'amount_minor' => 6050,
        'currency' => 'CZK', 'paid_on' => '2026-12-08', 'fact_ref' => 'fact-x', 'operation_key' => 'op-x', 'status' => 'pending',
        'first_sent_at' => now(), 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->fake->merchant()->pay($receipt['invoice_id'], 60.5);
    $this->fake->merchant()->pay($receipt['invoice_id'], 60.5);
    fakturoidTravel($this->fake, 600);

    $result = ($this->sync)($receipt['invoice_id']);
    $again = ($this->sync)($receipt['invoice_id']);

    expect(count($result['payments']['ambiguous']))->toBe(2)
        ->and($result['payments']['own'])->toBe([])
        ->and($result['reviews'])->toBe([ReviewRequired::IN_DOUBT_AMBIGUOUS])
        ->and($again['reviews'])->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->value('payment_id'))->toBeNull();
});

it('keeps an equal payment made before our send foreign, and the poster still posts its own', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    // Paid by hand for half the order, the amount and day our capture will have.
    $foreign = $this->fake->merchant()->pay($invoiceId, 60.5);
    fakturoidTravel($this->fake, 300);
    $during = null;
    $ours = null;
    // While our payment is on its way, a webhook sync meets the earlier payment and our pending, sent intent.
    $this->fake->route('POST', '/accounts/{slug}/invoices/{id}/payments.json', function ($request) use (&$during, &$ours, $invoiceId) {
        $target = $this->s['targets']->find($this->connection, $invoiceId);
        $during = $this->s['sync']->apply($this->connection, $target, $this->fake->record('invoices', $invoiceId), fresh: true);
        $ours = $this->fake->merchant()->pay($invoiceId, 60.5);

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(201, ['id' => $ours]);
    });

    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['amount' => 6050]));
    fakturoidTravel($this->fake, 600);
    $after = ($this->sync)($invoiceId);

    expect($during['payments']['foreign'])->toBe([$foreign])
        ->and($during['payments']['own'])->toBe([])
        ->and($delivered->receipt['payment_id'] ?? null)->toBe($ours)
        ->and(count($this->fake->calls('POST', "accounts/demo-shop/invoices/{$invoiceId}/payments.json")))->toBe(1)
        ->and(DB::table(PaymentIntents::TABLE)->get()->map(fn ($r) => [$r->status, (int) $r->payment_id])->all())->toBe([['posted', $ours]])
        ->and($after['payments'])->toMatchArray(['own' => [$ours], 'foreign' => [$foreign], 'ambiguous' => []]);
});

it('forgets the send of an attempt that did not leave, so an equal payment made meanwhile stays foreign', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    $this->fake->inject(Fault::rateLimited(), 'POST', 'accounts/demo-shop/invoices/*/payments.json', 1);
    $first = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['amount' => 6050, 'eventId' => '0192a4f0-0000-7000-8000-0000000000e2']));
    $marks = DB::table(PaymentIntents::TABLE)->first(['status', 'first_sent_at', 'sent_at']);
    $foreign = $this->fake->merchant()->pay($invoiceId, 60.5);
    fakturoidTravel($this->fake, 600);

    $synced = ($this->sync)($invoiceId);
    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['amount' => 6050, 'eventId' => '0192a4f0-0000-7000-8000-0000000000e2']));
    $ours = $delivered->receipt['payment_id'] ?? null;

    expect($first->receipt['payment_id'] ?? null)->toBeNull()
        ->and([$marks->status, $marks->first_sent_at, $marks->sent_at])->toBe(['pending', null, null])
        ->and($synced['payments']['foreign'])->toBe([$foreign])
        ->and($synced['payments']['own'])->toBe([])
        ->and($ours)->not->toBeNull()
        ->and($ours)->not->toBe($foreign)
        ->and(DB::table(PaymentIntents::TABLE)->get()->map(fn ($r) => [$r->status, (int) $r->payment_id])->all())->toBe([['posted', $ours]]);
});

it('keeps the send window in the default timezone, whatever the clock\'s', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Prague');

    try {
        DB::table(PaymentIntents::TABLE)->insert(['connection_id' => 'c3', 'environment' => 'live', 'document_id' => 9, 'amount_minor' => 100, 'currency' => 'CZK',
            'paid_on' => '2026-12-08', 'fact_ref' => 'tz', 'operation_key' => 'tz', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->s['intents']->markSent($this->s['intents']->find('c3', 'tz'), new DateTimeImmutable('2026-12-08T09:00:00Z'));
        $classes = $this->s['intents']->classify('c3', 9, 'CZK', [['id' => 31, 'amount_minor' => 100, 'paid_on' => '2026-12-08', 'created_at' => '2026-12-08T10:00:20+01:00']],
            150, new DateTimeImmutable('2026-12-08T09:10:00Z'));
    } finally {
        date_default_timezone_set($zone);
    }

    expect($classes['own'])->toBe([31]);
});

it('records payments made by others, and flags them when the document holds more than its total', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured());
    $invoiceId = $delivered->receipt['invoice_id'];
    // Fakturoid would refuse a payment through the API on a paid invoice; the bank pairing does not ask.
    $extra = $this->fake->merchant()->pay($invoiceId, 121.0);

    $result = ($this->sync)($invoiceId);
    $again = ($this->sync)($invoiceId);
    $review = ($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)[0];

    expect($result['payments'])->toMatchArray(['own' => [$delivered->receipt['payment_id']], 'foreign' => [$extra]])
        ->and($result['reviews'])->toBe([ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT])
        ->and($again['reviews'])->toBe([])
        ->and($review->details)->toMatchArray(['payment_ids' => [$extra], 'total_minor' => 12100, 'paid_minor' => 24200]);
});

it('flags an overpayment when our payment pushes a foreign one over the total, once per overpaid sum', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    $foreign = $this->fake->merchant()->pay($invoiceId, 100.0);
    $below = ($this->sync)($invoiceId);

    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured());
    $over = ($this->sync)($invoiceId);
    $again = ($this->sync)($invoiceId);
    $review = ($this->reviews)(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT)[0];

    expect($below['payments']['foreign'])->toBe([$foreign])
        ->and($below['reviews'])->toBe([])
        ->and($over['payments'])->toMatchArray(['own' => [$delivered->receipt['payment_id']], 'foreign' => [$foreign], 'overpaid' => [22100]])
        ->and($over['reviews'])->toBe([ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT])
        ->and($again['reviews'])->toBe([])
        ->and($review->details)->toMatchArray(['payment_ids' => [$foreign], 'total_minor' => 12100, 'paid_minor' => 22100]);
});

it('flags an own payment removed or changed in Fakturoid', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured());
    $invoiceId = $delivered->receipt['invoice_id'];
    $paymentId = $delivered->receipt['payment_id'];

    $this->fake->merchant()->changePayment($invoiceId, $paymentId, ['paid_on' => '2026-12-01']);
    $changed = ($this->sync)($invoiceId);
    $this->fake->merchant()->removePayment($invoiceId, $paymentId);
    $removed = ($this->sync)($invoiceId);

    expect($changed['payments']['changed'])->toBe([$paymentId])
        ->and($changed['reviews'])->toBe([ReviewRequired::PAYMENT_CHANGED])
        ->and($removed['payments']['removed'])->toBe([$paymentId])
        ->and($removed['reviews'])->toBe([ReviewRequired::PAYMENT_REMOVED])
        ->and(($this->state)($invoiceId)['status'])->toBe('open');
});

it('classifies pairs by amount, currency and day, oldest first, under the intent lock', function () {
    $insert = fn (string $key, int $amount, string $day, string $sent) => DB::table(PaymentIntents::TABLE)->insert(['connection_id' => 'c1', 'environment' => 'live', 'document_id' => 7,
        'amount_minor' => $amount, 'currency' => 'CZK', 'paid_on' => $day, 'fact_ref' => $key, 'operation_key' => $key, 'status' => 'pending',
        'first_sent_at' => $sent, 'sent_at' => $sent, 'created_at' => '2026-12-08 09:00:00', 'updated_at' => now()]);
    $insert('a', 100, '2026-12-08', '2026-12-08 09:00:00');
    $insert('b', 100, '2026-12-08', '2026-12-08 09:30:00');
    $insert('c', 300, '2026-12-08', '2026-12-08 09:00:00');

    $classes = $this->s['intents']->classify('c1', 7, 'CZK', [
        ['id' => 12, 'amount_minor' => 100, 'paid_on' => '2026-12-08', 'created_at' => '2026-12-08T09:30:05+00:00'],
        ['id' => 11, 'amount_minor' => 100, 'paid_on' => '2026-12-08', 'created_at' => '2026-12-08T09:00:05+00:00'],
        ['id' => 13, 'amount_minor' => 300, 'paid_on' => '2026-12-09', 'created_at' => '2026-12-08T09:00:05+00:00'],
        ['id' => 14, 'amount_minor' => null, 'paid_on' => '2026-12-08', 'created_at' => '2026-12-08T09:00:05+00:00'],
    ], 150, new DateTimeImmutable('2026-12-08T10:00:00Z'));

    expect($classes)->toBe(['own' => [11, 12], 'foreign' => [13], 'ambiguous' => [14], 'pending' => [], 'changed' => [], 'removed' => []])
        ->and(DB::table(PaymentIntents::TABLE)->orderBy('id')->pluck('payment_id')->all())->toBe([11, 12, null]);
});

it('binds a payment only to an intent that was sent, within its send window, as the sole candidate', function () {
    $insert = fn (string $key, ?string $sent) => DB::table(PaymentIntents::TABLE)->insert(['connection_id' => 'c2', 'environment' => 'live', 'document_id' => 8,
        'amount_minor' => 100, 'currency' => 'CZK', 'paid_on' => '2026-12-08', 'fact_ref' => $key, 'operation_key' => $key, 'status' => 'pending',
        'first_sent_at' => $sent, 'sent_at' => $sent, 'created_at' => '2026-12-08 09:00:00', 'updated_at' => now()]);
    $payment = fn (int $id, ?string $at) => ['id' => $id, 'amount_minor' => 100, 'paid_on' => '2026-12-08', 'created_at' => $at];
    $classify = fn (array $payments, string $now = '2026-12-08T10:00:00Z') => $this->s['intents']->classify('c2', 8, 'CZK', $payments, 150, new DateTimeImmutable($now));
    $insert('never', null);

    $unsent = $classify([$payment(21, '2026-12-08T09:10:00+00:00')]);
    DB::table(PaymentIntents::TABLE)->where('operation_key', 'never')->update(['first_sent_at' => '2026-12-08 09:20:00', 'sent_at' => '2026-12-08 09:20:00']);
    $before = $classify([$payment(21, '2026-12-08T09:10:00+00:00')]);
    $after = $classify([$payment(22, '2026-12-08T09:24:00+00:00')]);
    $open = $classify([$payment(23, '2026-12-08T09:20:10+00:00')], '2026-12-08T09:21:00Z');
    $twice = $classify([$payment(23, '2026-12-08T09:20:10+00:00'), $payment(24, '2026-12-08T09:21:00+00:00')]);
    $unknown = $classify([$payment(25, null)]);

    expect($unsent['foreign'])->toBe([21])
        ->and($before['foreign'])->toBe([21])
        ->and($after['foreign'])->toBe([22])
        ->and($open['pending'])->toBe([23])
        ->and($twice['ambiguous'])->toBe([23, 24])
        ->and($unknown['ambiguous'])->toBe([25])
        ->and(DB::table(PaymentIntents::TABLE)->where('document_id', 8)->value('payment_id'))->toBeNull();
});

it('takes a payment bound by the inbound side between the check and a 403 already_paid as its own', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $paid = null;
    // While our payment is on its way, the merchant pays by hand and a webhook binds that payment to our intent.
    $this->fake->route('POST', '/accounts/{slug}/invoices/{id}/payments.json', function ($request) use (&$paid) {
        $id = (int) $request->params['id'];
        $paid = $this->fake->merchant()->pay($id);
        $this->s['intents']->classify($this->connection->id(), $id, 'CZK', [['id' => $paid, 'amount_minor' => 12100, 'paid_on' => '2026-12-08']]);

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::error(403, 'already_paid', 'The invoice is already paid.');
    });

    $delivered = $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured());

    expect($delivered->receipt['payment_id'] ?? null)->toBe($paid)
        ->and(($this->reviews)())->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->get()->map(fn ($r) => [$r->status, (int) $r->payment_id])->all())->toBe([['posted', $paid]]);
});
