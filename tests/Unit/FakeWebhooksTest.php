<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\FakeHttpServer;
use Elcreator\aFinaFakturoid\Testing\FakeWebhooks;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->client = fakturoidClient($this->fake)['client'];
    $this->hook = fn (array $o = []) => $this->client->post('webhooks.json', $o + ['webhook_url' => 'https://shop.example/afina/webhooks/x', 'auth_header' => 'Bearer s3cret-token-value',
        'events' => ['invoice_created', 'invoice_paid', 'invoice_payment_added']])->data;
    $this->invoice = fn () => $this->client->post('invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data;
});

it('serves webhook CRUD with Fakturoid\'s validation', function () {
    $created = ($this->hook)();
    $list = $this->client->get('webhooks.json')->data;
    $patched = $this->client->patch("webhooks/{$created['id']}.json", ['active' => false])->data;
    $bad = fakturoidCatch(fn () => $this->client->post('webhooks.json', ['webhook_url' => 'x', 'events' => ['invoice_paid']]));
    $unknown = fakturoidCatch(fn () => $this->client->post('webhooks.json', ['webhook_url' => 'https://a.example', 'events' => ['nope']]));
    $this->client->delete("webhooks/{$created['id']}.json");
    $gone = fakturoidCatch(fn () => $this->client->get("webhooks/{$created['id']}.json"));

    expect($created)->toMatchArray(['active' => true, 'events' => ['invoice_created', 'invoice_paid', 'invoice_payment_added']])
        ->and(array_column($list, 'id'))->toBe([$created['id']])
        ->and($patched['active'])->toBeFalse()
        ->and($bad)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ValidationFailed::class)
        ->and($unknown)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ValidationFailed::class)
        ->and($gone)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\NotFound::class)
        ->and(json_encode($this->fake->calls()))->not->toContain('s3cret-token-value');
});

it('refuses webhooks on Zdarma with upgrade_required, and for an unapproved app with forbidden', function () {
    $free = fakturoidClient($this->fake, null, fakturoidClientConfig(['account_slug' => 'free-shop']))['client'];
    $plan = fakturoidCatch(fn () => $free->get('webhooks.json'));
    $this->fake->switch('webhooks_unapproved');
    $app = fakturoidCatch(fn () => ($this->hook)());

    expect($plan->errorCode)->toBe('PLAN_UPGRADE_REQUIRED')
        ->and($app->errorCode)->toBe('POLICY_REFUSED');
});

it('queues a delivery per subscribed event of an active webhook, with its header and a time-ordered key', function () {
    ($this->hook)();
    $invoice = ($this->invoice)();
    fakturoidTravel($this->fake, 5);
    $this->fake->merchant()->pay($invoice['id']);
    $deliveries = $this->fake->webhooks()->deliveries();
    $bodies = array_map(fn ($d) => json_decode($d['body'], true), $deliveries);

    expect(array_column($deliveries, 'event_name'))->toBe(['invoice_created', 'invoice_payment_added', 'invoice_paid'])
        ->and($deliveries[0]['headers']['Authorization'])->toBe('Bearer s3cret-token-value')
        ->and($deliveries[0]['headers']['Idempotency-Key'])->toMatch('~^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~')
        ->and(strcmp($deliveries[0]['headers']['Idempotency-Key'], $deliveries[1]['headers']['Idempotency-Key']))->toBeLessThan(0)
        ->and($bodies[2])->toHaveKeys(['webhook_id', 'event_name', 'created_at', 'body'])
        ->and($bodies[2]['body']['id'])->toBe($invoice['id'])
        ->and($bodies[2]['body']['status'])->toBe('paid');
});

it('sends nothing without an active webhook and journals no merchant action', function () {
    $invoice = ($this->invoice)();
    $calls = count($this->fake->calls());
    $this->fake->merchant()->pay($invoice['id']);
    $this->fake->merchant()->send($invoice['id']);
    $created = ($this->hook)(['active' => false]);
    $this->fake->merchant()->cancel($invoice['id']);

    expect($this->fake->webhooks()->deliveries())->toBe([])
        ->and(count($this->fake->calls()))->toBe($calls + 1)
        ->and($created['active'])->toBeFalse();
});

it('keeps the key of a retried delivery, or a new one with webhook_retry_new_key, and gives up after six tries', function () {
    ($this->hook)();
    ($this->invoice)();
    $delivery = $this->fake->webhooks()->deliveries()[0];
    $same = $this->fake->webhooks()->redeliver($delivery);
    $this->fake->switch('webhook_retry_new_key');
    $fresh = $this->fake->webhooks()->redeliver($delivery);
    $statuses = [];

    for ($i = 0; $i < 7; $i++) {
        $statuses[] = count($this->fake->webhooks()->flush(static fn () => 503));
    }

    expect($same['headers']['Idempotency-Key'])->toBe($delivery['headers']['Idempotency-Key'])
        ->and($fresh['headers']['Idempotency-Key'])->not->toBe($delivery['headers']['Idempotency-Key'])
        ->and($statuses)->toBe([1, 1, 1, 1, 1, 1, 0]);
});

it('lists events with related objects, and paid events since a time', function () {
    $invoice = ($this->invoice)();
    fakturoidTravel($this->fake, 60);
    $this->fake->merchant()->pay($invoice['id']);
    $all = $this->client->get('events.json')->data;
    $paid = $this->client->get('events/paid.json', ['since' => '2026-12-08T10:00:30+00:00'])->data;
    $none = $this->client->get('events/paid.json', ['since' => '2026-12-08T11:00:00+00:00'])->data;
    $this->fake->switch('events_omit_related_objects');
    $bare = $this->client->get('events/paid.json')->data;

    expect(array_column($all, 'name'))->toBe(['invoice_created', 'invoice_payment_added', 'invoice_paid'])
        ->and(array_column($paid, 'name'))->toBe(['invoice_paid'])
        ->and($paid[0]['related_objects'])->toBe([['type' => 'Invoice', 'id' => $invoice['id']]])
        ->and($none)->toBe([])
        ->and($bare[0])->not->toHaveKey('related_objects');
});

it('keeps updated_at on a payment with payments_keep_updated_at, and drops payments from the index with index_omits_payments', function () {
    $invoice = ($this->invoice)();
    fakturoidTravel($this->fake, 60);
    $this->fake->switch('payments_keep_updated_at');
    $this->client->post("invoices/{$invoice['id']}/payments.json", ['paid_on' => '2026-12-08']);
    $this->fake->switch('index_omits_payments');
    $row = $this->client->get('invoices.json')->data[0];
    $detail = $this->client->get("invoices/{$invoice['id']}.json")->data;

    expect($detail['updated_at'])->toBe($invoice['updated_at'])
        ->and($detail['payments'])->toHaveCount(1)
        ->and($row)->not->toHaveKey('payments');
});

it('records what the merchant does in the UI on the invoice', function () {
    $invoice = ($this->invoice)();
    $merchant = $this->fake->merchant();
    $merchant->send($invoice['id']);
    $sent = $this->fake->record('invoices', $invoice['id']);
    $merchant->cancel($invoice['id']);
    $cancelled = $this->fake->record('invoices', $invoice['id']);
    $merchant->undoCancel($invoice['id']);
    $restored = $this->fake->record('invoices', $invoice['id']);
    $payment = $merchant->pay($invoice['id'], 10.0);
    $merchant->removePayment($invoice['id'], $payment);
    $merchant->markUncollectible($invoice['id']);
    $merchant->remove($invoice['id']);

    expect($sent)->toMatchArray(['status' => 'sent'])
        ->and($sent['sent_at'])->toBeString()
        ->and($cancelled)->toMatchArray(['status' => 'cancelled'])
        ->and($restored)->toMatchArray(['status' => 'sent', 'cancelled_at' => null])
        ->and($this->fake->record('invoices', $invoice['id']))->toBeNull()
        ->and(fn () => $merchant->pay($invoice['id']))->toThrow(\InvalidArgumentException::class);
});

it('loads a state file written before webhooks existed', function () {
    $state = $this->fake->toArray();
    unset($state['deliveries']);

    foreach ($state['accounts'] as $slug => $account) {
        unset($state['accounts'][$slug]['webhooks'], $state['accounts'][$slug]['events']);
    }

    $old = FakeFakturoid::fromArray($state);
    $client = fakturoidClient($old)['client'];

    expect($client->get('webhooks.json')->data)->toBe([])
        ->and($old->webhooks()->deliveries())->toBe([]);
});

it('controls deliveries and merchant actions over HTTP, without the token in the listing', function () {
    ($this->hook)();
    $created = ($this->invoice)();
    $this->fake->webhooks()->take();
    $file = fakturoidTempDir('fake-webhooks') . '/state.json';
    file_put_contents($file, json_encode($this->fake->toArray()));
    $server = new FakeHttpServer($file);

    $paid = $server->respond('POST', '/__fake/merchant', [], (string) json_encode(['action' => 'pay', 'invoice_id' => $created['id']]));
    $listed = $server->respond('GET', '/__fake/webhooks/deliveries', [], '');
    $unknown = $server->respond('POST', '/__fake/merchant', [], '{"action":"nope"}');

    expect($paid->status)->toBe(200)
        ->and(array_column($listed->data()['deliveries'], 'event_name'))->toBe(['invoice_payment_added', 'invoice_paid'])
        ->and($listed->body)->not->toContain('s3cret-token-value')
        ->and($unknown->status)->toBe(400);
});
