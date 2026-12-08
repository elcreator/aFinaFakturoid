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
