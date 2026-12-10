<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Support\Decimal;

it('reads Fakturoid amounts as numbers or decimal strings, exactly', function () {
    expect(Decimal::minor(121.0, 'CZK'))->toBe(12100)
        ->and(Decimal::minor('121.00', 'CZK'))->toBe(12100)
        ->and(Decimal::minor(0.1 + 0.2, 'EUR'))->toBe(30)
        ->and(Decimal::minor(5, 'EUR'))->toBe(500)
        ->and(Decimal::minor('1.005', 'EUR'))->toBeNull()
        ->and(Decimal::minor(null, 'EUR'))->toBeNull()
        ->and(Decimal::minor('12', 'XXX'))->toBeNull();
});

it('bounds a long key by a hash of the whole instead of cutting the order away, and leaves short keys alone', function () {
    $long = str_repeat('f', 191);
    [$a, $b] = Capture::fromEvent(fakturoidCaptured(['factId' => $long, 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]));
    $short = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-1', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]));

    expect($a->factRef)->not->toBe($b->factRef)
        ->and(strlen($a->factRef))->toBe(Capture::REF_MAX)
        ->and($a->factRef)->toBe(substr($long . '/shop/1001', 0, 156) . '/h-' . substr(hash('sha256', $long . '/shop/1001'), 0, 32))
        ->and($a->legacyRef)->toBe(substr($long . ':1001', 0, 156) . '/h-' . substr(hash('sha256', $long . ':1001'), 0, 32))
        ->and(Capture::ref($a->factRef))->toBe($a->factRef)
        ->and([$short[0]->factRef, $short[1]->factRef])->toBe(['fact-1/shop/1001', 'fact-1/shop/1002'])
        ->and([$short[0]->legacyRef, $short[1]->legacyRef])->toBe(['fact-1:1001', 'fact-1:1002'])
        ->and($short[0]->legacyShared)->toBeFalse();
});

it('keys two orders of one local id from two sources apart, and leaves a payment of one order as it was', function () {
    [$a, $b] = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-2', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop:eu/2', '1001', 12100]]]));
    [$one] = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-3']));

    expect([$a->factRef, $b->factRef])->toBe(['fact-2/shop/1001', 'fact-2/shop%3Aeu%2F2/1001'])
        ->and($a->legacyRef)->toBe($b->legacyRef)
        ->and([$a->legacyShared, $b->legacyShared])->toBe([true, true])
        ->and([$one->factRef, $one->legacyRef, $one->legacy()->factRef])->toBe(['fact-3', null, 'fact-3'])
        ->and($a->legacy()->factRef)->toBe('fact-2:1001')
        ->and($a->legacy()->legacyRef)->toBeNull()
        ->and([$a->split, $b->split, $one->split, $a->legacy()->split])->toBe([true, true, false, false]);
});

it('never gives an order a new ref equal to the old ref of another order whose local id holds a colon', function () {
    $captures = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-c', 'amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', 'shop:1001', 12100]]]));

    expect(array_intersect(array_column($captures, 'factRef'), array_column($captures, 'legacyRef')))->toBe([])
        ->and($captures[1]->legacyRef)->toBe('fact-c:shop:1001');
});

it('refuses a view that dropped an incomplete allocation instead of taking it for no order or a part of the orders', function () {
    $one = fakturoidCaptured();
    $two = fakturoidCaptured(['amount' => 24200, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100]]]);
    $strip = static function ($event, int $i) {
        $payload = $event->payload;
        unset($payload['allocations'][$i]['order_local_id']);

        return new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
            $event->occurred_at, $event->recorded_at, $event->correlation_id, null, $payload);
    };

    expect(fakturoidCatch(fn () => Capture::fromEvent($strip($one, 0)))->errorCode)->toBe('MINIMISATION_POLICY_MISSING')
        ->and(fakturoidCatch(fn () => Capture::fromEvent($strip($two, 1)))->errorCode)->toBe('MINIMISATION_POLICY_MISSING');
});

it('keys a capture by its fact id, else its event id, and dates it by captured_at', function () {
    $fact = Capture::fromEvent(fakturoidCaptured(['factId' => 'fact-1', 'capturedAt' => '2026-12-07T23:30:00.000Z']))[0];
    $ref = Capture::fromEvent(fakturoidCaptured(['factId' => null, 'providerRef' => 'ch_1', 'eventId' => '0192a4f0-0000-7000-8000-0000000000e2']))[0];
    $bare = fakturoidCaptured(['factId' => null, 'providerRef' => null, 'eventId' => '0192a4f0-0000-7000-8000-0000000000e1']);

    expect([$fact->factRef, $fact->paidAt->format('Y-m-d H:i'), $fact->paymentId, $fact->financePaymentId])
        ->toBe(['fact-1', '2026-12-07 23:30', $fact->financePaymentId, $fact->financePaymentId])
        ->and($ref->factRef)->toBe('event-0192a4f0-0000-7000-8000-0000000000e2')
        ->and(Capture::fromEvent($bare)[0]->factRef)->toBe('event-0192a4f0-0000-7000-8000-0000000000e1')
        ->and(Capture::fromEvent(fakturoidCaptured(['source' => 'shop', 'factId' => null, 'providerRef' => 'ch_9']))[0]->paymentId)->toBe('ch_9');
});
