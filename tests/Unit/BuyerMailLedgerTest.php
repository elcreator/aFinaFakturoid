<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailRun;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailTransport;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource;
use Elcreator\aFinaFakturoid\Documents\EmailJob;
use Elcreator\aFinaFakturoid\Documents\EmailProofJob;
use Elcreator\aFinaFakturoid\Documents\FakturoidMailSender;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

/*
 * MAIL3: with aFina's ledger of e-mails aFina decides, and Fakturoid sends only what was claimed there, once.
 */

const FAKTUROID_ORDER_EMAIL = 'buyer.mail3@example.test';

beforeEach(function () {
    if (!class_exists(BuyerMails::class)) {
        $this->markTestSkipped('This aFina has no ledger of e-mails to buyers.');
    }

    fakturoidBoot();
    $this->fake = new FakeFakturoid();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->boot = function (array $senders = ['invoice' => 'service'], array $package = []): void {
        $this->s = fakturoidInbound($this->fake, array_replace_recursive(['invoice' => ['taxable_date' => 'issue_date']], $package));
        $this->mails = fakturoidLedger($this->s, $senders);
    };
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100, 'customer' => fakturoidCustomer(['email' => FAKTUROID_ORDER_EMAIL])]));
    $this->issue = fn (array $o = []) => $this->s['exporter']->export($this->s['connection'], ($this->order)($o), $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    /** aFina's command `afina:buyer-mails:send`. */
    $this->send = function (): array {
        $transport = new class implements BuyerMailTransport {
            public function send(\Elcreator\aFina\BuyerMail\BuyerMailMessage $message): \Elcreator\aFina\BuyerMail\MailOutcome
            {
                return \Elcreator\aFina\BuyerMail\MailOutcome::sent();
            }
        };

        return (new BuyerMailRun($this->mails, $this->s['mailLedger']['senders'], $transport, $this->s['queries'], $this->s['files'], fn () => $this->s['orders']))->run();
    };
    /** The jobs after the five minutes, then aFina's command. */
    $this->work = function (int $seconds = EmailJob::DELAY_SECONDS + 1): void {
        fakturoidTravel($this->fake, $seconds);
        fakturoidWork($this->s);
        ($this->send)();
    };
    $this->messages = fn (): array => $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['messages'] ?? [];
    $this->posts = fn (): int => count(array_filter($this->fake->calls(), static fn ($c) => str_ends_with($c->path, '/message.json')));
    $this->row = fn (string $purpose = 'invoice'): ?object => DB::table('afina_buyer_mails')->where('purpose', $purpose)->orderByDesc('id')->first();
    $this->invoice = function (int $id, array $values): void {
        $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id] = $values + $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id];
    };
    $this->thanked = fn (): array => array_values(array_map(static fn ($c) => (is_array($c->body) ? $c->body : json_decode((string) $c->body, true))['send_thank_you_email'],
        array_filter($this->fake->calls(), static fn ($c) => $c->method === 'POST' && str_ends_with($c->path, '/payments.json'))));
    $this->pay = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured($o));
    $this->payload = fn (int $id): array => ['connection_id' => $this->s['connection']->id(), 'invoice_id' => $id, 'number' => '1', 'document_type' => 'invoice', 'subject_key' => 'order:x',
        'issued_at' => $this->s['clock']->now()->getTimestamp()];
    $this->job = fn (array $payload): JobOutcome => $this->s['emailJob']->execute(new JobRequest(EmailJob::TYPE, 1, $payload,
        new ExecutionContext('afinafakturoid', $this->s['connection']->id(), 'live'), '', '', new RetryPolicy(8, 60, 3600)), fakturoidRuntime(1));
});

it('e-mails an invoice once to the address of the order, whatever is delivered and run again', function () {
    ($this->boot)();
    $id = ($this->issue)()['invoice_id'];
    ($this->work)();
    ($this->issue)();
    ($this->job)(($this->payload)($id));
    ($this->work)(4000);

    expect(($this->messages)())->toBe([['invoice_id' => $id, 'email' => FAKTUROID_ORDER_EMAIL]])
        ->and(($this->posts)())->toBe(1)
        ->and(($this->row)())->status->toBe('sent')
        ->and(json_encode([DB::table('afina_jobs')->get(), DB::table('afina_operations')->where('scope', EmailJob::SCOPE)->get(), DB::table('fakturoid_reviews')->get(), ($this->row)()]))->not->toContain(FAKTUROID_ORDER_EMAIL);
});

it('sends nothing while the purpose is off, whatever the old settings say, nor when it is turned on later', function () {
    ($this->boot)([], ['invoice' => ['email' => true], 'payments' => ['thank_you_email' => true]]);
    ($this->order)();
    ($this->pay)();
    ($this->work)();
    fakturoidLedger($this->s, ['invoice' => 'service']);
    ($this->issue)();
    ($this->work)();

    expect(($this->posts)())->toBe(0)->and(($this->row)())->reason->toBe('off')->and(($this->thanked)())->toBe([false]);
});

it('leaves an e-mail of aFina to aFina', function () {
    ($this->boot)(['invoice' => 'afina'], ['invoice' => ['trigger' => 'manual']]);
    ($this->issue)();
    ($this->work)();

    expect(($this->posts)())->toBe(0)->and(($this->row)()->status)->toBe('sent');
});

it('never sends without a claim: a second worker finds none', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    $id = ($this->issue)()['invoice_id'];
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    $claim = $this->mails->claim(($this->row)()->uuid, 'fakturoid', $this->s['orders']->get('1001'));
    ($this->send)();
    ($this->job)(($this->payload)($id));

    expect($claim)->not->toBeNull()->and(($this->posts)())->toBe(0);
});

it('works for buyers who share one contact', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    $id = ($this->issue)()['invoice_id'];
    $subject = $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['invoices'][(string) $id]['subject_id'];
    $this->fake->state()->accounts[FakeFakturoid::ACCOUNT]['subjects'][(string) $subject]['email'] = 'shared@example.test';
    ($this->work)();

    expect(array_column(($this->messages)(), 'email'))->toBe([FAKTUROID_ORDER_EMAIL]);
});

it('does not send while the shared contact has an address for copies, and does for a contact of one buyer', function (bool $shared) {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual'], 'subjects' => ['catch_all_subject_id' => $shared ? 4242 : 4343]]);
    $id = ($this->issue)()['invoice_id'];
    $account = &$this->fake->state()->accounts[FakeFakturoid::ACCOUNT];
    $account['subjects']['4242'] = ['id' => 4242, 'email_copy' => 'copies@example.test'] + $account['subjects'][(string) $account['invoices'][(string) $id]['subject_id']];
    $account['invoices'][(string) $id]['subject_id'] = 4242;
    ($this->work)();

    expect(($this->posts)())->toBe($shared ? 0 : 1)
        ->and(($this->row)())->toMatchObject($shared ? ['status' => 'failed', 'error_code' => 'EMAIL_SHARED_CONTACT_COPY'] : ['status' => 'sent']);
})->with(['shared' => [true], 'own' => [false]]);

it('e-mails an invoice found again after a lost answer, but not one without a request on record', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->issue)());
    fakturoidTravel($this->fake, 600);
    $id = ($this->issue)()['invoice_id'];
    ($this->work)();
    expect(array_column(($this->messages)(), 'invoice_id'))->toBe([$id]);

    foreach (['afina_operations', 'fakturoid_issue_intents', 'afina_external_refs', 'afina_documents', 'afina_buyer_mails', 'afina_jobs'] as $table) {
        DB::table($table)->delete();
    }

    expect(($this->issue)()['adopted'] ?? null)->toBeTrue();
    ($this->work)();
    expect(($this->posts)())->toBe(1)->and(($this->row)()->reason)->toBe('made_by_person');
});

it('e-mails nothing for the shop\'s history', function () {
    ($this->boot)();
    ($this->order)();
    ($this->pay)(['occurredAt' => '2026-11-30T09:30:00.000Z', 'capturedAt' => '2026-11-30T09:30:00.000Z']);
    ($this->work)();

    expect(($this->posts)())->toBe(0)->and(($this->row)()->reason)->toBe('history');
});

it('waits up to an hour for the payment and tells that the invoice is paid', function (bool $paid) {
    ($this->boot)();
    $id = ($this->issue)()['invoice_id'];
    ($this->work)();
    $early = ($this->posts)();
    $paid && ($this->invoice)($id, ['status' => 'paid']);
    ($this->work)($paid ? EmailJob::UNPAID_RECHECK_SECONDS + 1 : 3600);

    expect($early)->toBe(0)->and(($this->posts)())->toBe(1)->and(($this->row)()->paid_ts !== null)->toBe($paid);
})->with([true, false]);

it('never repeats an e-mail whose answer was lost; sent_at proves it later', function (bool $proof) {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    ($this->issue)();
    $this->fake->switch('message_sets_sent_at', $proof)->inject(Fault::timeoutAfterWrite(), 'POST', '**/message.json');
    ($this->work)();
    $lost = ($this->row)()->status;
    ($this->work)(200);
    ($this->work)(4000);

    expect($lost)->toBe('unconfirmed')->and(($this->row)()->status)->toBe($proof ? 'sent' : 'unconfirmed')
        ->and(($this->posts)())->toBe(1)->and($this->s['reviews']->open($this->s['connection']->id(), 'EMAIL_UNCONFIRMED'))->toBe([]);
})->with([true, false]);

it('tries a passing refusal again and keeps a final one', function (Fault $fault, string $status, string $code, int $posts) {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    ($this->issue)();
    $this->fake->inject($fault, 'POST', '**/message.json');
    ($this->work)();
    $row = ($this->row)();
    ($this->work)(400);

    expect([$row->status, $row->error_code])->toBe([$status, $code])->and(($this->posts)())->toBe($posts)
        ->and(json_encode([DB::table('afina_jobs')->get(), DB::table('afina_operations')->get(), DB::table('fakturoid_reviews')->get(), DB::table('afina_buyer_mails')->get()]))->not->toContain(FAKTUROID_ORDER_EMAIL);
})->with([
    'quota' => [fn () => Fault::forbidden('quota_exhausted'), 'waiting', 'EMAIL_QUOTA_EXHAUSTED', 2],
    'disabled' => [fn () => Fault::forbidden('email_delivery_disabled'), 'failed', 'EMAIL_DELIVERY_DISABLED', 1],
    'invalid' => [fn () => Fault::refused('email', FAKTUROID_ORDER_EMAIL . ' is invalid'), 'failed', 'EMAIL_REFUSED', 1],
]);

it('sends again when a person asks, although the document was e-mailed before', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    ($this->issue)();
    $this->fake->switch('message_sets_sent_at', true);
    ($this->work)();
    $this->mails->resend(($this->row)()->uuid, 'manager:7');
    ($this->send)();
    ($this->send)();

    expect(($this->posts)())->toBe(2)->and(($this->row)())->status->toBe('sent')->resend_of->not->toBe('');
});

it('hands an e-mail queued before the update to aFina', function (string $sender, int $posts) {
    ($this->boot)([], ['invoice' => ['email' => true, 'trigger' => 'manual']]);
    $ledger = $this->mails;
    $this->s['mailLedger']['mails'] = null;
    $id = ($this->issue)()['invoice_id'];
    $payload = json_decode((string) DB::table('afina_jobs')->where('job_type', EmailJob::TYPE)->value('payload'), true);
    $this->s['mailLedger']['mails'] = $ledger;
    fakturoidLedger($this->s, ['invoice' => $sender === '' ? null : $sender]);
    ($this->work)();

    expect($payload)->not->toHaveKey('by_person')->and(($this->posts)())->toBe($posts)->and(($this->row)()->occasion)->toBe($this->s['queries']->findByExternal('fakturoid', $this->s['connection']->id(), 'live', (string) $id)->id);
})->with([['service', 1], ['afina', 0], ['', 0]]);

it('never sends again what the package sent or may have sent before the update', function (bool $lost) {
    ($this->boot)([], ['invoice' => ['email' => true, 'trigger' => 'manual']]);
    $ledger = $this->mails;
    $this->s['mailLedger']['mails'] = null;
    $id = ($this->issue)()['invoice_id'];
    $lost && $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '**/message.json');
    ($this->job)(($this->payload)($id));
    $this->s['mailLedger']['mails'] = $ledger;
    fakturoidLedger($this->s, ['invoice' => 'service']);
    ($this->work)();
    ($this->work)(4000);

    expect(($this->posts)())->toBe(1)->and(($this->row)())->toBeNull()
        ->and($this->s['reviews']->open($this->s['connection']->id(), 'EMAIL_UNCONFIRMED'))->toHaveCount($lost ? 1 : 0);
})->with([true, false]);

it('decides nothing and sends nothing while aFina\'s migrations have not run', function () {
    ($this->boot)([], ['invoice' => ['email' => true, 'trigger' => 'manual']]);
    \Illuminate\Support\Facades\Schema::drop('afina_buyer_mails');
    $id = ($this->issue)()['invoice_id'];

    expect(($this->job)(($this->payload)($id))->kind)->toBe(JobOutcome::DEFERRED)->and(($this->posts)())->toBe(0);
});

it('reports the document once the order source is back, and not after three days', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    $id = ($this->issue)()['invoice_id'];
    $this->s['orderSource']['bound'] = false;
    ($this->work)();
    expect(($this->row)())->toBeNull()->and(($this->posts)())->toBe(0);

    $this->s['orderSource']['bound'] = true;
    ($this->work)(EmailJob::OUTAGE_RECHECK_SECONDS + 1);
    expect(($this->row)()->status)->toBe('sent')->and(($this->posts)())->toBe(1);

    $this->s['orderSource']['bound'] = false;
    fakturoidTravel($this->fake, (EmailJob::MAX_AGE_DAYS + 1) * 86400);
    expect(($this->job)(($this->payload)($id))->kind)->toBe(JobOutcome::SUCCEEDED);
});

it('e-mails a proforma', function () {
    ($this->boot)(['proforma' => 'service', 'correction' => 'service']);
    ($this->order)();
    $proforma = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    ($this->work)();

    expect(array_column(($this->messages)(), 'invoice_id'))->toBe([$proforma])->and(($this->row)('proforma')->status)->toBe('sent');
});

it('e-mails a correction', function () {
    ($this->boot)(['correction' => 'service']);
    ($this->order)();
    ($this->pay)();
    $id = $this->s['delivery']->refund($this->s['connection']->id(), fakturoidRefunded())->receipt['correction_id'];
    ($this->work)();

    expect(array_column(($this->messages)(), 'invoice_id'))->toBe([$id]);
});

it('does not send a cancelled document or a paid proforma', function (array $values, string $code) {
    ($this->boot)(['proforma' => 'service']);
    ($this->order)();
    $id = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    ($this->invoice)($id, $values);
    ($this->work)();

    $row = ($this->row)('proforma');
    expect(($this->posts)())->toBe(0);

    // A newer aFina shows it as not wanted any more, an older one as failed.
    if (method_exists(MailOutcome::class, 'notWanted')) {
        expect($row->status)->toBe('skipped')->and($row->error_code ?? $row->reason)->toBe($code === 'EMAIL_PROFORMA_PAID' ? 'paid_already' : $code);
    } else {
        expect($row->status)->toBe('failed')->and($row->error_code)->toBe($code);
    }
})->with([[['status' => 'cancelled'], 'EMAIL_DOCUMENT_CANCELLED'], [['status' => 'paid'], 'EMAIL_PROFORMA_PAID']]);

it('closes the waiting e-mail of a proforma that a webhook or poll, or the own payment, shows as paid', function (string $path) {
    if (!defined(BuyerMail::class . '::PAID_ALREADY')) {
        $this->markTestSkipped('This aFina does not drop the e-mail of a paid proforma.');
    }

    // aFina sends: nothing but this news holds its e-mail back.
    ($this->boot)(['proforma' => 'afina']);
    ($this->order)();
    $id = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    expect(($this->row)('proforma')->status)->toBe('waiting');

    $news = function () use ($path, $id): void {
        if ($path === 'payment') {
            ($this->pay)();

            return;
        }

        ($this->invoice)($id, ['status' => 'paid']);
        $this->s['sync']->apply($this->s['connection'], $this->s['targets']->find($this->s['connection'], $id), $this->s['client']->get("invoices/{$id}.json")->data, fresh: true);
    };
    $news();
    fakturoidWork($this->s);
    $news();
    // The same answer of Fakturoid again queues no further read of it.
    expect($path === 'payment' || DB::table('afina_jobs')->where('payload', 'like', '%paid_check%')->count() === 1)->toBeTrue();
    fakturoidWork($this->s);
    ($this->send)();

    $row = ($this->row)('proforma');
    expect($row->status)->toBe('skipped')->and($row->reason)->toBe('paid_already')->and(($this->posts)())->toBe(0);
})->with(['sync', 'payment']);

it('learns of a payment also after it was taken back once, or while nothing could be asked', function (string $case) {
    if (!defined(BuyerMail::class . '::PAID_ALREADY')) {
        $this->markTestSkipped('This aFina does not drop the e-mail of a paid proforma.');
    }

    ($this->boot)(['proforma' => 'afina']);
    ($this->order)();
    $id = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    $told = function (string $status, string $at) use ($id): void {
        ($this->invoice)($id, ['status' => $status, 'updated_at' => $at]);
        $this->s['sync']->apply($this->s['connection'], $this->s['targets']->find($this->s['connection'], $id), $this->s['client']->get("invoices/{$id}.json")->data, fresh: true);
    };
    $told('paid', '2027-06-01T10:00:00.000+02:00');

    if ($case === 'taken back') {
        // Taken back before the job asked.
        $told('open', '2027-06-01T10:01:00.000+02:00');
        fakturoidWork($this->s);
        expect(($this->row)('proforma')->status)->toBe('waiting');
        $told('paid', '2027-06-01T10:02:00.000+02:00');
    } elseif ($case === 'not recorded yet') {
        $documents = fn () => DB::table('afina_documents')->where('external_id', (string) $id);
        expect($documents()->update(['external_id' => 'later']))->toBe(1);
        fakturoidWork($this->s);
        expect(($this->row)('proforma')->status)->toBe('waiting');
        DB::table('afina_documents')->where('external_id', 'later')->update(['external_id' => (string) $id]);
        fakturoidTravel($this->fake, EmailJob::OUTAGE_RECHECK_SECONDS + 1);
    } elseif ($case === 'package off') {
        $switch = fn (bool $on) => (function () use ($on): void {
            $was = $this->package;
            $this->package = static fn () => ['enabled' => $on] + $was();
        })->call($this->s['settings']);
        $switch(false);
        fakturoidWork($this->s);
        $switch(true);
        fakturoidTravel($this->fake, EmailJob::OUTAGE_RECHECK_SECONDS + 1);
    } else {
        DB::table('afina_connections')->update(['status' => 'disabled']);
        fakturoidWork($this->s);
        expect(($this->row)('proforma')->status)->toBe('waiting');
        DB::table('afina_connections')->update(['status' => 'active']);
        fakturoidTravel($this->fake, EmailJob::OUTAGE_RECHECK_SECONDS + 1);
    }

    fakturoidWork($this->s);
    expect(($this->row)('proforma'))->toMatchObject(['status' => 'skipped', 'reason' => 'paid_already']);
})->with(['taken back', 'broken connection', 'package off', 'not recorded yet']);

it('keeps the e-mail of a proforma that was paid only in part', function () {
    if (!defined(BuyerMail::class . '::PAID_ALREADY')) {
        $this->markTestSkipped('This aFina does not drop the e-mail of a paid proforma.');
    }

    ($this->boot)(['proforma' => 'afina']);
    ($this->order)();
    $this->s['proformaActions']->issue('1001', 'Customer asked', 'console');
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    ($this->pay)(['amount' => 100]);
    fakturoidWork($this->s);
    // The part payment reached Fakturoid.
    expect(($this->thanked)())->toHaveCount(1);

    expect(($this->row)('proforma')->status)->toBe('waiting');
});

it('thanks through the payment only when aFina says so', function (array $senders, bool $thanks, string $status) {
    ($this->boot)($senders);
    ($this->order)();
    ($this->pay)();
    ($this->pay)();

    expect(($this->thanked)())->toBe([$thanks])->and(($this->row)('payment_thanks')?->status)->toBe($status);
})->with([
    [['payment_thanks' => 'service'], true, 'sent'],
    [['payment_thanks' => 'service', 'invoice' => 'service'], false, 'skipped'],
    [['payment_thanks' => 'service', 'invoice' => 'afina'], false, 'skipped'],
    [['payment_thanks' => 'afina'], false, 'waiting'],
    [[], false, 'skipped'],
]);

it('posts the payment without a thanks to a contact many buyers share', function (int $shared, bool $thanks, string $status, ?string $code) {
    ($this->boot)(['payment_thanks' => 'service'], ['invoice' => ['trigger' => 'manual'], 'subjects' => ['catch_all_subject_id' => $shared]]);
    $id = ($this->issue)()['invoice_id'];
    ($this->invoice)($id, ['subject_id' => 4242]);
    ($this->pay)();

    expect(($this->thanked)())->toBe([$thanks])
        ->and(($this->row)('payment_thanks'))->toMatchObject(['status' => $status, 'error_code' => $code]);
})->with(['shared' => [4242, false, 'failed', 'EMAIL_SHARED_CONTACT'], 'own' => [4343, true, 'sent', null]]);

it('posts the payment also when the thanks cannot be decided', function () {
    ($this->boot)(['payment_thanks' => 'service']);
    ($this->order)();
    $this->s['mailLedger']['mails'] = new BuyerMails($this->s['mailLedger']['settings'], $this->s['mailLedger']['senders'], $this->s['queries'], $this->s['issuers'], $this->s['issuerRegistry'], connection: 'missing');
    $outcome = ($this->pay)();

    expect($outcome->receipt)->toHaveKey('payment_id')->and(($this->thanked)())->toBe([false]);
});

it('does not thank twice when the answer to the payment was lost', function () {
    ($this->boot)(['payment_thanks' => 'service']);
    ($this->order)();
    $this->fake->inject(Fault::serverError(500), 'POST', '**/payments.json');
    ($this->pay)();
    $lost = ($this->row)('payment_thanks')->status;
    fakturoidTravel($this->fake, 600);
    ($this->pay)();

    expect($lost)->toBe('unconfirmed')->and(($this->thanked)())->toBe([true, false]);
});

it('gives the thanks back when the payment was not written, and claims it again with the next try', function () {
    ($this->boot)(['payment_thanks' => 'service']);
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(5), 'POST', '**/payments.json');
    ($this->pay)();
    $waits = ($this->row)('payment_thanks');
    fakturoidTravel($this->fake, 60);
    ($this->pay)();

    expect([$waits->status, $waits->error_code])->toBe(['waiting', 'EMAIL_PAYMENT_NOT_WRITTEN'])
        ->and(($this->row)('payment_thanks')->status)->toBe('sent')->and(array_slice(($this->thanked)(), -1))->toBe([true]);
});

it('says in the check that an old setting has no effect, and names a plan without emails', function () {
    ($this->boot)(['invoice' => 'service'], ['payments' => ['thank_you_email' => true]]);
    $connection = $this->s['connection'];
    DB::table('afina_connections')->where('id', $connection->id())->update(['config' => json_encode(['plan' => 'zdarma'] + $connection->config())]);
    $source = new FakturoidConnectionSource(fn () => $this->s['clients'], fn () => $this->s['mailGate']);
    [$codes] = $source->readiness($this->s['repo']->get($connection->id()), $this->s['clients']);
    fakturoidLedger($this->s, []);
    [$off] = $source->readiness($this->s['repo']->get($connection->id()), $this->s['clients']);

    expect($codes)->toContain('no_messages')->toContain('old_email_settings')->and($off)->not->toContain('no_messages')
        ->and($this->s['mailLedger']['sender']->problem('live', $connection->id(), BuyerMail::INVOICE))->toBe('EMAIL_PLAN_REQUIRED')
        ->and($this->s['mailLedger']['sender']->problem('live', 'gone', BuyerMail::INVOICE))->toBe(FakturoidMailSender::NO_CONNECTION)
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('limit_old_email_settings'))->toBeTrue();
});

it('queues the proof with the claim before the request, for a process that ends in between', function () {
    ($this->boot)(['invoice' => 'service'], ['invoice' => ['trigger' => 'manual']]);
    $id = ($this->issue)()['invoice_id'];
    fakturoidTravel($this->fake, EmailJob::DELAY_SECONDS + 1);
    fakturoidWork($this->s);
    $claim = $this->mails->claim(($this->row)()->uuid, 'fakturoid', $this->s['orders']->get('1001'));
    $this->s['mailLedger']['sender']->send($claim, $this->s['orders']->get('1001')); // and nobody reports
    ($this->invoice)($id, ['sent_at' => '2026-12-08T10:06:00Z']);
    fakturoidTravel($this->fake, 200);
    fakturoidWork($this->s);

    expect(DB::table('afina_jobs')->where('job_type', EmailProofJob::TYPE)->count())->toBe(1)
        ->and(($this->row)()->status)->toBe('sent')->and(($this->posts)())->toBe(1);
});

it('reports the invoice Fakturoid issues for a paid proforma, so the buyer is not left without both e-mails', function () {
    ($this->boot)(['invoice' => 'service', 'payment_thanks' => 'service'], ['advance' => ['scenario' => 'final_on_payment']]);
    ($this->order)();
    $proforma = $this->s['proformaActions']->issue('1001', 'Customer asked', 'console')['proforma_id'];
    ($this->pay)();
    $final = $this->fake->record('invoices', $proforma)['related_id'];
    $this->s['inboundQueue']->enqueue($this->s['connection'], $proforma);
    fakturoidWork($this->s);
    ($this->work)();

    expect(($this->thanked)())->toBe([false])->and(array_column(($this->messages)(), 'invoice_id'))->toBe([$final]);
});

it('thanks once for a payment of several orders', function () {
    ($this->boot)(['payment_thanks' => 'service']);
    ($this->order)();
    ($this->order)(['localId' => '1002']);
    ($this->pay)(['amount' => 24200, 'allocations' => [[FAKTUROID_TEST_SOURCE, '1001', 12100], [FAKTUROID_TEST_SOURCE, '1002', 12100]]]);

    expect(($this->thanked)())->toBe([true, false]);
});

it('sends no second e-mail when webhooks and a repeated delivery bring the invoice again', function () {
    ($this->boot)();
    $this->s['webhooks']->install($this->s['connection'], 'https://shop.example/afina/webhooks/' . $this->s['connection']->publicId());
    ($this->order)();
    ($this->pay)();
    ($this->work)();
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    ($this->pay)();
    ($this->work)(4000);

    expect(($this->posts)())->toBe(1)->and(DB::table('afina_buyer_mails')->where('purpose', 'invoice')->count())->toBe(1);
});
