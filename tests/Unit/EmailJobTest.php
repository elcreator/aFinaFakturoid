<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFinaFakturoid\Documents\EmailJob;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

/*
 * FKMAIL: Fakturoid emails a document to its contact once, only when it was issued with its setting on; a refusal is
 * named and final, a lost answer is never repeated.
 */

const FAKTUROID_BUYER_EMAIL = 'buyer.fkmail@example.test';

beforeEach(function () {
    fakturoidBoot();
    $this->fake = new FakeFakturoid();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');

    $this->boot = function (array $package = []): void {
        $this->s = fakturoidInbound($this->fake, array_replace_recursive(['invoice' => ['taxable_date' => 'issue_date']], $package));
    };
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100, 'customer' => fakturoidCustomer(['email' => FAKTUROID_BUYER_EMAIL])]));
    $this->issue = fn (array $o = []) => $this->s['exporter']->export($this->s['connection'], ($this->order)($o), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->rows = fn () => DB::table('afina_jobs')->where('job_type', EmailJob::TYPE)->orderBy('created_at')->get()->all();
    $this->run = function (int $attempt = 1, int $row = 0): JobOutcome {
        $payload = json_decode((($this->rows)()[$row])->payload, true);

        return $this->s['emailJob']->execute(new JobRequest(EmailJob::TYPE, 1, $payload, new \Elcreator\aFina\Jobs\ExecutionContext('afinafakturoid', $this->s['connection']->id(), 'live'),
            '', '', new \Elcreator\aFina\Jobs\RetryPolicy(EmailJob::ATTEMPTS, 60, 3600)), fakturoidRuntime($attempt));
    };
    $this->sent = fn (): array => array_column($this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['messages'] ?? [], 'invoice_id');
    $this->invoice = function (int $id, array $values): void {
        $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id] = $values + $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id];
    };
    $this->manual = ['invoice' => ['email' => true, 'trigger' => 'manual']];
    $this->reviews = fn (): array => $this->s['reviews']->open($this->s['connection']->id(), 'EMAIL_UNCONFIRMED');
    /** Everything the kernel and the package keep about the emails, without the shop's and Fakturoid's own data. */
    $this->kept = fn (): string => json_encode([DB::table('afina_jobs')->get(), DB::table('afina_operations')->where('scope', EmailJob::SCOPE)->get(), DB::table('fakturoid_reviews')->get()]);
});

it('emails nothing by default, nor for a setting that says off as text', function (array $package) {
    ($this->boot)($package);
    ($this->issue)();

    expect(($this->rows)())->toBe([])->and(($this->sent)())->toBe([]);
})->with([[[]], [['invoice' => ['email' => 'false']]], [['proforma' => ['email' => true], 'refunds' => ['email' => true]]]]);

it('emails a new invoice once, also when it is delivered and run again', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $first = ($this->run)();
    ($this->issue)();
    DB::table('afina_jobs')->where('job_type', EmailJob::TYPE)->update(['status' => 'succeeded']);
    ($this->issue)();
    $again = ($this->run)();
    $post = array_values(array_filter($this->fake->calls(), static fn ($c) => str_ends_with($c->path, '/message.json')));

    expect($first)->toEqual(JobOutcome::succeeded(['emailed' => $id]))
        ->and($again)->toEqual($first)
        ->and(($this->rows)())->toHaveCount(1)
        ->and(($this->sent)())->toBe([$id])
        ->and($post)->toHaveCount(1)
        ->and(($this->kept)())->not->toContain(FAKTUROID_BUYER_EMAIL);
});

it('sends no email for an invoice issued before the setting was on', function () {
    ($this->boot)();
    ($this->issue)();
    ($this->boot)($this->manual);
    ($this->issue)();

    expect($this->s['emails']->on($this->s['connection'], 'invoice'))->toBeTrue()
        ->and(($this->rows)())->toBe([]);
});

it('sends no email for an invoice found in Fakturoid: after a lost answer, or by its custom_id', function () {
    ($this->boot)($this->manual);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 600);

    $found = ($this->issue)();

    // Another database that knows nothing of the order: the lookup before the create finds the invoice.
    foreach (['afina_operations', 'fakturoid_issue_intents', 'afina_external_refs', 'afina_documents'] as $table) {
        DB::table($table)->delete();
    }

    $adopted = ($this->issue)();

    expect($adopted['adopted'] ?? null)->toBeTrue()
        ->and($adopted['invoice_id'])->toBe($found['invoice_id'])
        ->and(($this->rows)())->toBe([]);
});

it('emails nothing for history: a backfill event or one of more than a week ago', function (bool $backfill, string $at, int $jobs) {
    ($this->boot)(['invoice' => ['email' => true]]);
    ($this->order)();
    $event = fakturoidCaptured(['occurredAt' => $at, 'capturedAt' => $at]);

    if ($backfill) {
        $event = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null, $event->occurred_at,
            $event->recorded_at, $event->correlation_id, null, ['backfill' => true] + $event->payload);
    }

    $outcome = $this->s['delivery']->payment($this->s['connection']->id(), $event);

    expect($outcome->receipt)->toHaveKey('invoice_id')->and(($this->rows)())->toHaveCount($jobs);
})->with([[true, '2026-12-08T09:30:00.000Z', 0], [false, '2026-11-30T09:30:00.000Z', 0], [false, '2026-12-05T09:30:00.000Z', 1]]);

it('lets the event marker of history through the consumers\' allowlists', function () {
    expect(\Elcreator\aFinaFakturoid\Delivery\Consumers::PAYMENTS_ALLOW)->toContain('/backfill')
        ->and(\Elcreator\aFinaFakturoid\Delivery\Consumers::REFUNDS_ALLOW)->toContain('/backfill')
        ->and(\Elcreator\aFinaFakturoid\Delivery\Consumers::ORDERS_ALLOW)->toContain('/backfill');
});

it('never repeats an email whose answer was lost: a person is asked', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '**/message.json');

    $lost = ($this->run)();
    $early = ($this->run)(2);
    fakturoidTravel($this->fake, 200);
    $asked = ($this->run)(3);
    $later = ($this->run)(4);
    $reviews = ($this->reviews)();

    expect($lost->kind)->toBe(JobOutcome::RETRY)->and($lost->retryAfterSeconds)->toBe(151)
        ->and($early->kind)->toBe(JobOutcome::RETRY)
        ->and($asked->result['review'] ?? null)->toBe('EMAIL_UNCONFIRMED')
        ->and($later->result['review_id'] ?? null)->toBe($asked->result['review_id'])
        ->and($reviews)->toHaveCount(1)
        ->and($reviews[0]->details)->toMatchArray(['invoice_id' => $id, 'document_type' => 'invoice'])
        ->and(($this->sent)())->toBe([$id])
        ->and(($this->kept)())->not->toContain(FAKTUROID_BUYER_EMAIL);

    // Closing the item sends nothing either.
    $this->s['reviews']->resolve($reviews[0]->id, 'manager:7', 'Seen in Fakturoid');
    expect(($this->sent)())->toBe([$id]);
});

it('asks a person too when the lost request may never have arrived, or the document cannot be read', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $this->fake->inject(Fault::serverError(500), 'POST', '**/message.json');
    ($this->run)();
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/invoices/*.json', 20);
    fakturoidTravel($this->fake, 200);

    expect(($this->run)(2)->kind)->toBe(JobOutcome::RETRY)
        ->and(($this->run)(EmailJob::ATTEMPTS)->result['review'] ?? null)->toBe('EMAIL_UNCONFIRMED')
        ->and(($this->sent)())->toBe([]);
});

it('takes sent_at as the proof of a lost answer', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $this->fake->switch('message_sets_sent_at', true)->inject(Fault::timeoutAfterWrite(), 'POST', '**/message.json');
    ($this->run)();

    expect(($this->run)(2))->toEqual(JobOutcome::succeeded(['emailed' => $id, 'confirmed_by' => 'sent_at']))
        ->and(($this->sent)())->toBe([$id])->and(($this->reviews)())->toBe([]);
});

it('names each refusal, keeps it final and leaves the connection and the invoice alone', function (string $error, string $code) {
    ($this->boot)($this->manual);
    ($this->issue)();
    $this->fake->inject(Fault::forbidden($error), 'POST', '**/message.json');
    $refused = ($this->run)();
    $again = ($this->run)(2);

    expect($refused->kind)->toBe(JobOutcome::PERMANENT)
        ->and($refused->error)->toStartWith($code . ':')
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has($refused->remedy))->toBeTrue()
        ->and($again)->toEqual($refused)
        ->and(($this->sent)())->toBe([])
        ->and($this->s['repo']->get($this->s['connection']->id())->status())->toBe('active')
        ->and(($this->reviews)())->toBe([]);
})->with([['upgrade_required', 'EMAIL_PLAN_REQUIRED'], ['email_delivery_disabled', 'EMAIL_DELIVERY_DISABLED'], ['something_new', 'EMAIL_REFUSED']]);

it('keeps the address out of a refusal that repeats it', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $this->fake->inject(Fault::refused('email', FAKTUROID_BUYER_EMAIL . ' is invalid'), 'POST', '**/message.json');

    expect(($this->run)()->error)->toBe('EMAIL_REFUSED: Fakturoid refused to email the document (VALIDATION_EMAIL, HTTP 422).')
        ->and(($this->kept)())->not->toContain(FAKTUROID_BUYER_EMAIL);
});

it('keeps the address out of a failure that repeats it, before and after the send', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $this->fake->inject(Fault::serverError(503, FAKTUROID_BUYER_EMAIL . ' is busy'), 'GET', 'accounts/*/invoices/*.json');
    $before = ($this->run)();
    $this->fake->inject(Fault::serverError(500, FAKTUROID_BUYER_EMAIL . ' is broken'), 'POST', '**/message.json');
    $after = ($this->run)();
    $operation = DB::table('afina_operations')->where('scope', EmailJob::SCOPE)->first();

    expect($before->kind)->toBe(JobOutcome::DEFERRED)
        ->and($before->error)->toBe('Fakturoid could not be asked (TRANSIENT, HTTP 503); the email is tried again.')
        ->and($after->kind)->toBe(JobOutcome::RETRY)
        ->and($operation->state)->toBe('unknown')
        ->and(json_encode($operation))->toContain('(TRANSIENT, HTTP 500)')
        ->and(json_encode([$before, $after]) . ($this->kept)())->not->toContain(FAKTUROID_BUYER_EMAIL);
});

it('tries again the next day when the daily quota is used up, for three days at most', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $this->fake->inject(Fault::forbidden('quota_exhausted'), 'POST', '**/message.json', 3);
    $first = ($this->run)();
    // 10:00 UTC is 11:00 in Prague; the next try is at 00:10 there.
    fakturoidTravel($this->fake, $first->retryAfterSeconds);
    $second = ($this->run)();
    fakturoidTravel($this->fake, $second->retryAfterSeconds);
    $third = ($this->run)();
    fakturoidTravel($this->fake, $third->retryAfterSeconds);
    $sent = ($this->run)();

    expect([$first->kind, $second->kind, $third->kind])->toBe(array_fill(0, 3, JobOutcome::DEFERRED))
        ->and($first->retryAfterSeconds)->toBe(13 * 3600 + 600)
        ->and($first->error)->toStartWith('EMAIL_QUOTA_EXHAUSTED:')
        ->and($sent)->toEqual(JobOutcome::succeeded(['emailed' => $id]));
});

it('gives up a quota that stays used up, and an email that waited too long', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    ($this->issue)(['localId' => '1002', 'number' => '1002']);
    $this->fake->inject(Fault::forbidden('quota_exhausted'), 'POST', '**/message.json', 1);
    fakturoidTravel($this->fake, (int) (2.8 * 86400));
    $quota = ($this->run)();
    fakturoidTravel($this->fake, 86400);
    $late = ($this->run)(1, 1);

    expect($quota->kind)->toBe(JobOutcome::PERMANENT)->and($quota->error)->toStartWith('EMAIL_QUOTA_EXHAUSTED:')
        ->and($late->kind)->toBe(JobOutcome::PERMANENT)->and($late->error)->toStartWith('EMAIL_TOO_LATE:')
        ->and(($this->sent)())->toBe([]);
});

it('refuses a contact without an address and the contact all private buyers share', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $subject = (string) $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id]['subject_id'];
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['subjects'][$subject]['email'] = '';
    $none = ($this->run)();

    ($this->boot)(['invoice' => ['email' => true, 'trigger' => 'manual'], 'subjects' => ['catch_all_subject_id' => (int) $subject]]);
    ($this->issue)(['localId' => '1002', 'number' => '1002']);
    $shared = ($this->run)(1, 1);

    expect($none->error)->toStartWith('EMAIL_NO_ADDRESS:')->and($none->kind)->toBe(JobOutcome::PERMANENT)
        ->and($shared->error)->toStartWith('EMAIL_SHARED_CONTACT:')
        ->and(($this->sent)())->toBe([]);
});

it('skips a cancelled or already sent invoice and a setting switched off meanwhile', function (array $change, string $skipped) {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    ($this->invoice)($id, $change);

    if ($skipped === 'off') {
        ($this->boot)();
    }

    expect(($this->run)())->toEqual(JobOutcome::succeeded(['skipped' => $skipped]))->and(($this->sent)())->toBe([]);
})->with([[['status' => 'cancelled', 'cancelled_at' => '2026-12-08T10:01:00Z'], 'cancelled'], [['sent_at' => '2026-12-08T10:01:00Z'], 'already_sent'], [[], 'off']]);

it('waits for an outage and a connection to fix, and sends once afterwards', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/invoices/*.json');
    $outage = ($this->run)();
    $this->fake->inject(Fault::timeout(), 'POST', '**/message.json');
    $unsent = ($this->run)();
    $this->s['repo']->transitionStatus($this->s['connection']->id(), 'paused', 'test', ['active']);
    $paused = ($this->run)();
    $this->s['repo']->transitionStatus($this->s['connection']->id(), 'active', 'test', ['paused']);

    expect($outage->kind)->toBe(JobOutcome::DEFERRED)->and($unsent->kind)->toBe(JobOutcome::DEFERRED)->and($paused->kind)->toBe(JobOutcome::DEFERRED)
        ->and(($this->run)())->toEqual(JobOutcome::succeeded(['emailed' => $id]))
        ->and(($this->sent)())->toBe([$id]);
});

it('waits up to an hour for the payment of an invoice issued by it', function () {
    ($this->boot)(['invoice' => ['email' => true]]);
    $id = ($this->issue)()['invoice_id'];
    $unpaid = ($this->run)();
    ($this->invoice)($id, ['status' => 'paid']);
    $paid = ($this->run)();
    $second = ($this->issue)(['localId' => '1002', 'number' => '1002'])['invoice_id'];
    fakturoidTravel($this->fake, 3601);
    $anyway = ($this->run)(1, 1);

    expect($unpaid->kind)->toBe(JobOutcome::DEFERRED)->and($unpaid->retryAfterSeconds)->toBe(900)
        ->and($paid->result)->toBe(['emailed' => $id])
        ->and($anyway->result)->toBe(['emailed' => $second]);
});

it('emails a proforma under its own setting, but not one paid meanwhile', function () {
    ($this->boot)(['proforma' => ['email' => true]]);
    ($this->order)();
    $first = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    ($this->order)(['localId' => '1002', 'number' => '1002']);
    $second = $this->s['proformaActions']->issue('1002', 'Customer asked', 'console')['proforma_id'];
    ($this->invoice)($second, ['status' => 'paid']);

    expect(($this->run)()->result)->toBe(['emailed' => $first])
        ->and(($this->run)(1, 1)->result)->toBe(['skipped' => 'paid'])
        ->and(($this->sent)())->toBe([$first]);
});

it('keeps the decision to email a proforma that was issued but not recorded, unless its order stopped', function (string $setting, array $order, int $jobs) {
    ($this->boot)(['proforma' => ['email' => $setting !== 'on after the issue']]);
    ($this->order)();
    $id = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    // As a crash right after Fakturoid's answer leaves it: no reference, no document, no job.
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', \Elcreator\aFinaFakturoid\Export\OrderReferences::ROLE_PROFORMA)->delete();
    DB::table('afina_documents')->delete();
    DB::table('afina_jobs')->delete();
    ($this->boot)(['proforma' => ['email' => $setting !== 'off after the issue']]);
    ($this->order)($order);
    $again = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console');

    expect($again['proforma_id'])->toBe($id)->and(($this->rows)())->toHaveCount($jobs);

    if ($jobs === 1) {
        $this->s['proformaActions']->issue('1001', 'Customer asked', 'console');

        expect(($this->rows)())->toHaveCount(1)
            ->and(($this->run)()->result)->toBe(['emailed' => $id])
            ->and(($this->sent)())->toBe([$id]);
    }
})->with([
    'on' => ['on', [], 1],
    'switched on only later' => ['on after the issue', [], 0],
    'the order changed' => ['on', ['total' => 24200], 0],
]);

it('takes up a proforma whose create has no kept answer, and emails nothing', function () {
    ($this->boot)(['proforma' => ['email' => true]]);
    ($this->order)();
    $id = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    DB::table('afina_external_refs')->where('provider', 'fakturoid')->where('local_type', 'order')->where('role', \Elcreator\aFinaFakturoid\Export\OrderReferences::ROLE_PROFORMA)->delete();
    DB::table('afina_documents')->delete();
    DB::table('afina_jobs')->delete();
    // Sent, then the process died before the answer was stored.
    expect(DB::table('afina_operations')->where('target', 'like', 'proforma:%')->update(['state' => 'unknown', 'result' => null]))->toBe(1);
    fakturoidTravel($this->fake, 3600);
    $again = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console');

    expect($again['proforma_id'])->toBe($id)->and(($this->rows)())->toHaveCount(0)
        ->and(DB::table('afina_operations')->where('target', 'like', 'proforma:%')->value('state'))->toBe('succeeded');
});

it('emails a correction under refunds.email only', function (bool $on) {
    ($this->boot)(['refunds' => ['email' => $on]]);
    ($this->order)();
    $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured());
    $outcome = $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded());
    $id = $outcome->receipt['correction_id'] ?? null;

    expect($id)->toBeInt()->and(($this->rows)())->toHaveCount($on ? 1 : 0);

    if ($on) {
        expect(($this->run)()->result)->toBe(['emailed' => $id])->and(($this->sent)())->toBe([$id]);
    }
})->with([true, false]);

it('tells a free plan that emails need a paid one, stays active and asks Fakturoid for nothing', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $connection = $this->s['connection'];
    DB::table('afina_connections')->where('id', $connection->id())->update(['config' => json_encode(['plan' => 'zdarma'] + $connection->config())]);
    $before = count($this->fake->calls());
    $refused = ($this->run)();
    $source = new \Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource(fn () => $this->s['clients']);
    [$codes] = $source->readiness($this->s['repo']->get($connection->id()), $this->s['clients']);

    expect($refused->error)->toStartWith('EMAIL_PLAN_REQUIRED:')
        ->and(count($this->fake->calls()))->toBe($before)
        ->and($codes)->toContain('no_messages');

    ($this->boot)();
    [$off] = $source->readiness($this->s['repo']->get($connection->id()), $this->s['clients']);
    expect($off)->not->toContain('no_messages');
});

it('runs from aFina\'s job worker five minutes after the issue', function () {
    ($this->boot)($this->manual);
    $id = ($this->issue)()['invoice_id'];
    fakturoidWork($this->s);
    $early = ($this->sent)();
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);

    expect($early)->toBe([])->and(($this->sent)())->toBe([$id])->and((($this->rows)())[0]->status)->toBe('succeeded');
});

it('keeps the worker away until the next day, without spending an attempt', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $this->fake->inject(Fault::forbidden('quota_exhausted'), 'POST', '**/message.json');
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    $row = ($this->rows)()[0];

    expect((int) $row->attempts)->toBe(0)
        ->and(\Carbon\Carbon::parse($row->available_at)->getTimestamp() - $this->s['clock']->now()->getTimestamp())->toBeGreaterThan(12 * 3600)
        ->and(($this->sent)())->toBe([]);
});

it('queues no email for a document only looked up from its intent', function () {
    ($this->boot)($this->manual);
    ($this->issue)();
    $order = fakturoidOrder(['total' => 12100]);
    $intent = $this->s['issueIntents']->find($this->s['connection']->id(), \Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer::invoiceKey($this->s['connection'], $order));

    expect($this->s['orderRefs']->invoice($this->s['connection'], $order)->emailDue)->toBeTrue()
        ->and($this->s['issuer']->find($this->s['connection'], $order, $this->s['client'], $intent)->emailDue)->toBeFalse();
});

it('tells an agent that the buyer gets a proforma only with its setting on', function () {
    expect((string) file_get_contents(fakturoidPath('src/Mcp/Tools/ProformaIssueTool.php')))->toContain('with the setting `proforma.email` on')->not->toContain('The buyer receives')
        ->and((string) file_get_contents(fakturoidPath('src/Mcp/Operations.php')))->toContain('only with proforma.email on')->not->toContain('the buyer receives');
});
