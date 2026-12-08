<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFinaFakturoid\Delivery\Consumers;
use Elcreator\aFinaFakturoid\Delivery\OrdersSubscriber;
use Elcreator\aFinaFakturoid\Delivery\PaymentsSubscriber;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = fakturoidExport($this->fake, $package);
        $this->config = Container::getInstance()['config'];
        $this->consumers = new Consumers($this->s['settings'], fn () => $this->s['delivery']);
    };
    ($this->setUp)();
});

it('registers payments.v1, refunds.v1 and orders.v1 for each connection that is not disabled, whatever the triggers', function () {
    $ids = $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $id = $this->s['connection']->id();

    expect($ids)->toBe([PaymentsSubscriber::consumerId($id), \Elcreator\aFinaFakturoid\Delivery\RefundsSubscriber::consumerId($id), OrdersSubscriber::consumerId($id)])
        ->and($this->s['subscriptions']->subscriber("afinafakturoid/{$id}/refunds.v1"))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Delivery\RefundsSubscriber::class)
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')["afinafakturoid/{$id}/refunds.v1"])
        ->toBe(['mode' => Minimiser::ALLOWLIST, 'allow' => [...Consumers::PAYMENTS_ALLOW, '/refund_of', '/lines', '/refunded_at', '/refund_id'], 'mask' => []])
        ->and($this->s['subscriptions']->subscriber("afinafakturoid/{$id}/payments.v1"))->toBeInstanceOf(PaymentsSubscriber::class)
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')["afinafakturoid/{$id}/payments.v1"])
        ->toBe(['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW, 'mask' => []])
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')[OrdersSubscriber::consumerId($id)])
        ->toBe(['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::ORDERS_ALLOW, 'mask' => []])
        ->and(strlen(OrdersSubscriber::consumerId($id)))->toBeLessThanOrEqual(128);

    $this->s['repo']->transitionStatus($id, 'disabled');

    expect($this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all()))->toBe([]);
});

it('skips an order event early when no trigger asks for it and no proforma of the order may exist', function () {
    $event = new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, 'shop', 'order', '1001', null,
        '2026-12-08T09:00:00.000Z', '2026-12-08T09:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']);
    $s = fakturoidExport($this->fake);
    $calls = count($this->fake->calls());

    $outcome = $s['delivery']->order($s['connection']->id(), $event);

    expect($outcome->receipt)->toBe(['skipped' => 'trigger'])
        ->and($this->fake->calls())->toHaveCount($calls);
});

it('keeps a minimisation policy the site configured for the consumer', function () {
    $id = PaymentsSubscriber::consumerId($this->s['connection']->id());
    $this->config->set('cms.settings.aFina.minimisation.recipients', [$id => ['mode' => Minimiser::FULL]]);

    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());

    expect($this->config->get('cms.settings.aFina.minimisation.recipients')[$id])->toBe(['mode' => Minimiser::FULL]);
});

it('issues the invoice and posts the payment from a real capture event through the outbox, the minimiser and the worker', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $capture = fn (string $environment, string $entity) => PaymentEvents::captured('afina', $entity, '2026-12-08T09:30:00.000Z', new Money(12100, 'CZK'), 'final', 'card',
        'ch_' . $environment, $environment, [new PaymentAllocation('shop', '1001', 12100)], [], 'card', 'fact-' . $environment, [], false,
        ['captured_at' => '2026-12-08T09:30:00.000Z', 'payment_id' => $entity]);

    $this->s['publisher']->publish($capture('test', '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb'));
    $this->s['publisher']->publish($capture('live', '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa'));
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $report = (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $invoices = $this->fake->records('invoices');
    $delivery = DB::table('afina_deliveries')->first();

    expect(DB::table('afina_deliveries')->count())->toBe(1)
        ->and($report->succeeded)->toBe(1)
        ->and($invoices)->toHaveCount(1)
        ->and(array_values($invoices)[0]['payments'])->toHaveCount(1)
        ->and(array_values($invoices)[0]['payments'][0]['paid_on'])->toBe('2026-12-08')
        ->and($delivery->status)->toBe('succeeded');
});

it('wakes a parked deposit when the final payment\'s invoice is recorded, and posts it on that invoice', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $capture = fn (string $kind, int $amount, string $entity, string $at) => PaymentEvents::captured('afina', $entity, $at, new Money($amount, 'CZK'), $kind, 'card',
        'ch_' . $entity, 'live', [new PaymentAllocation('shop', '1001', $amount)], [], 'card', 'fact-' . $entity, [], false, ['captured_at' => $at]);

    $this->s['publisher']->publish($capture('deposit', 2100, '0192a4f0-7c1e-7d3a-9b1e-0000000000d1', '2026-12-05T10:00:00.000Z'));
    $worker();
    $parked = DB::table('afina_deliveries')->value('status');
    $this->s['financeHolder']['finance'] = [fakturoidFinancePayment(2100, '0192a4f0-7c1e-7d3a-9b1e-0000000000d1'), fakturoidFinancePayment(10000, '0192a4f0-7c1e-7d3a-9b1e-0000000000f1')];
    $this->s['publisher']->publish($capture('final', 10000, '0192a4f0-7c1e-7d3a-9b1e-0000000000f1', '2026-12-08T09:30:00.000Z'));
    $worker();
    $worker();
    $invoice = array_values($this->fake->records('invoices'))[0];

    expect($parked)->toBe('parked')
        ->and(DB::table('afina_deliveries')->pluck('status')->all())->toBe(['succeeded', 'succeeded'])
        ->and(array_map(fn ($p) => [$p['paid_on'], $p['amount']], $invoice['payments']))->toBe([['2026-12-08', 100.0], ['2026-12-05', 21.0]])
        ->and($invoice['status'])->toBe('paid');
});

it('fails a payment of no order permanently when the site policy allows only the members of allocations', function () {
    $id = PaymentsSubscriber::consumerId($this->s['connection']->id());
    $narrow = [...array_diff(Consumers::PAYMENTS_ALLOW, ['/allocations']), '/allocations/*/commerce_source', '/allocations/*/order_local_id', '/allocations/*/amount_minor'];
    $this->config->set('cms.settings.aFina.minimisation.recipients', [$id => ['mode' => Minimiser::ALLOWLIST, 'allow' => array_values($narrow), 'mask' => []]]);
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));

    // The kernel drops an empty list that only its members allow: the view cannot tell it from a stripped one.
    $this->s['publisher']->publish(PaymentEvents::captured('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000cccc', '2026-12-08T09:31:00.000Z', new Money(500, 'CZK'), 'final', 'card',
        'ch_2', 'live', [], [], 'card', 'fact-2', [], false, []));
    (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $delivery = DB::table('afina_deliveries')->first();

    expect($delivery->status)->not->toBe('succeeded')
        ->and($delivery->remote_receipt)->toBeNull()
        ->and((string) $delivery->last_error)->toContain('allocations');
});

it('takes captures that carry a gateway connection id, and acknowledges a payment of no order', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $gateway = '0192a4f0-7c1e-7d3a-9b1e-0000000000ff';

    $this->s['publisher']->publish(PaymentEvents::captured('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa', '2026-12-08T09:30:00.000Z', new Money(12100, 'CZK'), 'final', 'card',
        'ch_1', 'live', [new PaymentAllocation('shop', '1001', 12100)], [], 'card', 'fact-1', [], false, ['captured_at' => '2026-12-08T09:30:00.000Z'], $gateway));
    $this->s['publisher']->publish(PaymentEvents::captured('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000cccc', '2026-12-08T09:31:00.000Z', new Money(500, 'CZK'), 'final', 'card',
        'ch_2', 'live', [], [], 'card', 'fact-2', [], false, [], $gateway));
    (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);

    expect(DB::table('afina_deliveries')->pluck('status')->all())->toBe(['succeeded', 'succeeded'])
        ->and(DB::table('afina_deliveries')->pluck('remote_receipt')->map(fn ($r) => json_decode((string) $r, true))->filter(fn ($r) => isset($r['skipped']))->values()->all())
        ->toBe([['skipped' => 'no_order']])
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('parks the capture of a held proforma in the worker and posts it on the next run once the review is closed', function () {
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => $this->s['proformas']->issue($this->s['connection'], $this->s['orders']->put(fakturoidOrder(['total' => 12100])), $this->s['client'], 'manual', 'console'));
    fakturoidTravel($this->fake, 400);
    $changed = $this->s['orders']->put(fakturoidOrder(['total' => 12100, 'lines' => [fakturoidLine(['name' => 'Water filter, large'])]]));
    $held = $this->s['proformas']->issue($this->s['connection'], $changed, $this->s['client'], 'manual', 'console');
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);

    $this->s['publisher']->publish(PaymentEvents::captured('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa', '2026-12-08T09:30:00.000Z', new Money(12100, 'CZK'), 'final', 'card',
        'ch_1', 'live', [new PaymentAllocation('shop', '1001', 12100)], [], 'card', 'fact-1', [], false, ['captured_at' => '2026-12-08T09:30:00.000Z']));
    $worker();
    $parked = DB::table('afina_deliveries')->value('status');
    $this->s['reviews']->resolve($this->s['reviews']->open($this->s['connection']->id())[0]->id, 'manager:7', 'Checked: same goods');
    $worker();
    $proforma = $this->fake->record('invoices', $held['proforma_id']);

    expect($held['held'])->toBe(['payload'])
        ->and($parked)->toBe('parked')
        ->and(DB::table('afina_deliveries')->value('status'))->toBe('succeeded')
        ->and($proforma['payments'])->toHaveCount(1)
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'invoice'))->toBe([]);
});
