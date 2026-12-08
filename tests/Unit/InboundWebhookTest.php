<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Hooks\EdgeBypass;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Inbound\InboundJob;
use Elcreator\aFinaFakturoid\Inbound\WebhookProcessor;
use Elcreator\aFinaFakturoid\Inbound\WebhookVerifier;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

const FAKTUROID_SHOP_URL = 'https://shop.example';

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
    $this->install = fn () => $this->s['webhooks']->install($this->connection, 'https://shop.example/afina/webhooks/' . $this->connection->publicId());
    $this->jobs = fn () => DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->get();
    $this->events = [];
    $dispatcher = new \Illuminate\Events\Dispatcher(\Illuminate\Container\Container::getInstance());
    $dispatcher->listen(WebhookVerifier::EVENT_REJECTED, function (array $payload) {
        $this->events[] = $payload;
    });
    \Illuminate\Container\Container::getInstance()->instance('events', $dispatcher);
});

function fakturoidHook(string $body, array $headers): WebhookRequest
{
    return new WebhookRequest($body, array_change_key_case($headers, CASE_LOWER));
}

// ---- Verifier ------------------------------------------------------------------------------------------------

it('accepts the stored token in constant time and takes event_name and Idempotency-Key, without a natural key', function () {
    ($this->install)();
    $token = $this->s['repo']->credentials($this->connection->id())['webhook_token'];

    $verified = $this->s['verifier']->verify(fakturoidHook('{"event_name":"invoice_paid","body":{"id":1}}', [
        'Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => '0192a4f0-0000-7000-8000-000000000001',
    ]), $this->connection);

    expect(strlen($token))->toBe(64)
        ->and($verified)->toEqual(new VerifiedWebhook('live', 'invoice_paid', '0192a4f0-0000-7000-8000-000000000001'))
        ->and($this->events)->toBe([]);
});

it('refuses a wrong, missing or partial token, and a connection without one, with its own event and no secret in it', function () {
    $refuse = fn (array $headers) => fakturoidCatch(fn () => $this->s['verifier']->verify(fakturoidHook('{"event_name":"invoice_paid"}', $headers), $this->connection));

    $none = $refuse(['Authorization' => 'Bearer ']);
    ($this->install)();
    $token = $this->s['repo']->credentials($this->connection->id())['webhook_token'];
    $wrong = $refuse(['Authorization' => 'Bearer ' . str_repeat('0', 64)]);
    $missing = $refuse([]);
    $partial = $refuse(['Authorization' => 'Bearer ' . substr($token, 0, 32)]);
    $bare = $refuse(['Authorization' => $token]);

    expect([$none, $wrong, $missing, $partial, $bare])->each->toBeInstanceOf(WebhookRejectedException::class)
        ->and(array_column($this->events, 'reason'))->toBe(['no_token', 'token', 'token', 'token', 'token'])
        ->and($this->events[0])->toHaveKeys(['route', 'provider', 'connection_public_id', 'reason', 'ip', 'at'])
        ->and($this->events[0]['connection_public_id'])->toBe($this->connection->publicId())
        ->and(json_encode($this->events))->not->toContain($token)
        ->and($wrong->getMessage())->not->toContain($token);
});

it('takes the IP of a refusal from the request only', function () {
    $app = \Illuminate\Container\Container::getInstance();
    $app->instance('request', \Illuminate\Http\Request::create('/afina/webhooks/x', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));

    fakturoidCatch(fn () => $this->s['verifier']->verify(fakturoidHook('{}', ['Authorization' => 'Bearer x']), $this->connection));

    expect($this->events[0]['ip'])->toBe('203.0.113.7');
});

it('accepts the next token during a rotation and the current one alike', function () {
    ($this->install)();
    $this->s['repo']->replaceCredentials($this->connection->id(), $this->s['repo']->get($this->connection->id())->credentialsRevision(), ['webhook_token_next' => str_repeat('b', 64)]);
    $token = $this->s['repo']->credentials($this->connection->id())['webhook_token'];

    foreach ([$token, str_repeat('b', 64)] as $accepted) {
        expect($this->s['verifier']->verify(fakturoidHook('{"event_name":"invoice_paid"}', ['Authorization' => 'Bearer ' . $accepted]), $this->connection)->eventType)->toBe('invoice_paid');
    }
});

it('bounds an unusual Idempotency-Key by its hash and keeps a plain one', function () {
    $long = str_repeat('k', 300);

    expect(WebhookVerifier::eventId('0192a4f0-0000-7000-8000-000000000001'))->toBe('0192a4f0-0000-7000-8000-000000000001')
        ->and(WebhookVerifier::eventId($long))->toBe('k-' . hash('sha256', $long))
        ->and(WebhookVerifier::eventId('a b'))->toBe('k-' . hash('sha256', 'a b'))
        ->and(WebhookVerifier::eventId('a b'))->not->toBe(WebhookVerifier::eventId('a  b'))
        ->and(WebhookVerifier::eventId(null))->toBeNull()
        ->and(WebhookVerifier::eventId('  '))->toBeNull();
});

// ---- Through the kernel's intake ------------------------------------------------------------------------------

it('turns a payment made by hand in Fakturoid into one inbound job, and the job into the document state', function () {
    ($this->install)();
    $receipt = ($this->issue)();
    fakturoidPump($this->fake, $this->s);
    DB::table('afina_jobs')->delete();
    $payment = $this->fake->merchant()->pay($receipt['invoice_id']);

    $responses = fakturoidPump($this->fake, $this->s);
    $jobs = ($this->jobs)();
    fakturoidWork($this->s);
    $state = $this->s['states']->find($this->connection->id(), $receipt['invoice_id']);

    expect(array_map(fn ($r) => [$r->status, $r->body['status'] ?? null], $responses))->toBe([[200, 'accepted'], [200, 'accepted']])
        ->and($jobs)->toHaveCount(1)
        ->and(json_decode($jobs[0]->payload, true))->toBe(['connection_id' => $this->connection->id(), 'invoice_id' => $receipt['invoice_id']])
        ->and($jobs[0]->deduplication_key)->toBe('doc:' . $receipt['invoice_id'])
        ->and($state['status'])->toBe('paid')
        ->and($state['payments']['foreign'])->toBe([$payment])
        ->and($this->s['reviews']->open($this->connection->id()))->toBe([]);
});

it('acknowledges a redelivery with the same key as a duplicate and queues nothing more', function () {
    ($this->install)();
    $receipt = ($this->issue)();
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    $this->fake->merchant()->send($receipt['invoice_id']);
    $delivery = $this->fake->webhooks()->take()[0];

    $first = fakturoidPost($this->s, $delivery);
    $again = fakturoidPost($this->s, $this->fake->webhooks()->redeliver($delivery));

    expect([$first->status, $first->body['status']])->toBe([200, 'accepted'])
        ->and([$again->status, $again->body['status']])->toBe([200, 'duplicate'])
        ->and(($this->jobs)()->where('status', 'queued'))->toHaveCount(1);
});

it('folds a redelivery under a new key into the queued job (webhook_retry_new_key)', function () {
    $this->fake->switch('webhook_retry_new_key');
    ($this->install)();
    $receipt = ($this->issue)();
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    $this->fake->merchant()->send($receipt['invoice_id']);
    $delivery = $this->fake->webhooks()->take()[0];

    $first = fakturoidPost($this->s, $delivery);
    $again = fakturoidPost($this->s, $this->fake->webhooks()->redeliver($delivery));

    expect([$first->body['status'], $again->body['status']])->toBe(['accepted', 'accepted'])
        ->and(DB::table('afina_webhook_receipts')->count())->toBeGreaterThanOrEqual(2)
        ->and(($this->jobs)()->where('status', 'queued'))->toHaveCount(1);
});

it('acknowledges events of documents the package did not issue, and other events, without a job', function () {
    ($this->install)();
    $foreign = $this->s['client']->post('invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data;
    $this->fake->merchant()->pay($foreign['id']);

    $responses = fakturoidPump($this->fake, $this->s);
    $other = fakturoidPost($this->s, ['url' => '/afina/webhooks/' . $this->connection->publicId(), 'body' => '{"event_name":"subject_created","body":{"id":5}}',
        'headers' => ['Authorization' => 'Bearer ' . $this->s['repo']->credentials($this->connection->id())['webhook_token']]]);

    expect(array_unique(array_map(fn ($r) => $r->status, $responses)))->toBe([200])
        ->and($other->status)->toBe(200)
        ->and(($this->jobs)())->toHaveCount(0);
});

it('quarantines an authentic body that is not a Fakturoid event', function () {
    ($this->install)();
    $token = $this->s['repo']->credentials($this->connection->id())['webhook_token'];

    $response = fakturoidPost($this->s, ['url' => '/afina/webhooks/' . $this->connection->publicId(), 'body' => '{"hello":1}', 'headers' => ['Authorization' => 'Bearer ' . $token]]);

    expect($response->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('quarantined')
        ->and(($this->jobs)())->toHaveCount(0);
});

it('answers 401 to a wrong token through the intake and records nothing', function () {
    ($this->install)();
    $receipt = ($this->issue)();
    $this->fake->merchant()->pay($receipt['invoice_id']);
    $delivery = $this->fake->webhooks()->take()[0];
    $delivery['headers']['Authorization'] = 'Bearer ' . str_repeat('f', 64);

    $response = fakturoidPost($this->s, $delivery);

    expect($response->status)->toBe(401)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0)
        ->and(array_column($this->events, 'reason'))->toBe(['token']);
});

it('finds the invoice of a payment event by invoice_id or id, and only for invoice events', function () {
    expect(WebhookProcessor::invoiceId(['event_name' => 'invoice_payment_added', 'body' => ['id' => 9, 'invoice_id' => 7]]))->toBe(7)
        ->and(WebhookProcessor::invoiceId(['event_name' => 'invoice_paid', 'body' => ['id' => 7]]))->toBe(7)
        ->and(WebhookProcessor::invoiceId(['event_name' => 'subject_updated', 'body' => ['id' => 7]]))->toBeNull()
        ->and(WebhookProcessor::invoiceId(['event_name' => 'invoice_paid', 'body' => 'x']))->toBeNull();
});

it('serves its webhook URL under the path the kernel already exempts from the edge (no second CollectBypass)', function () {
    $url = \Elcreator\aFinaFakturoid\Inbound\Webhooks::url($this->connection, FAKTUROID_SHOP_URL);
    $answer = (new EdgeBypass())();
    $patterns = array_column(array_filter($answer, 'is_array'), 'path');
    $patterns = $patterns === [] ? array_column((array) ($answer['paths'] ?? []), 'path') : $patterns;
    $source = (string) file_get_contents(fakturoidPath('src/aFinaFakturoidServiceProvider.php'));

    expect(json_encode($answer))->toContain('afina\/webhooks\/*')
        ->and(json_encode($answer))->toContain('waf_skip')
        ->and(parse_url($url, PHP_URL_PATH))->toStartWith('/afina/webhooks/')
        ->and($source)->not->toContain('CollectBypass');
});

it('keeps the K44 document as issued when only the delivery changes', function () {
    ($this->install)();
    $receipt = ($this->issue)();
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    $this->fake->merchant()->send($receipt['invoice_id']);
    fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);
    $document = $this->s['queries']->find($receipt['document_id']);

    expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED);
});

it('works through aFina\'s queued handoff as well (webhooks.handoff=queued)', function () {
    ($this->install)();
    $receipt = ($this->issue)();
    $this->fake->webhooks()->take();
    $handoff = new \Elcreator\aFina\Webhooks\QueuedWebhookHandoff($this->s['queue'], true);
    $this->s['intake'] = new \Elcreator\aFina\Webhooks\ConnectorWebhookIntake($this->s['repo'], $this->s['webhookRegistry'], $this->s['receipts'], $handoff, storeBody: true);
    $this->s['jobs']->register(\Elcreator\aFina\Webhooks\WebhookJobHandler::TYPE, new \Elcreator\aFina\Webhooks\WebhookJobHandler($this->s['webhookRegistry'], $this->s['receipts'], $this->s['repo']));
    $this->fake->merchant()->send($receipt['invoice_id']);

    $responses = fakturoidPump($this->fake, $this->s);
    fakturoidWork($this->s);

    expect($responses[0]->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->s['queries']->find($receipt['document_id'])->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT);
});
