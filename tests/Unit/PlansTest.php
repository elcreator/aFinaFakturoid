<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Account\Plans;
use Elcreator\aFinaFakturoid\Support\Settings;

it('reads plan strings leniently and gives up on unknown ones', function (mixed $raw, ?string $plan) {
    expect(Plans::normalize($raw))->toBe($plan);
})->with([
    ['Zdarma', 'zdarma'],
    ['Na lehko', 'na_lehko'],
    ['Na každý den', 'na_kazdy_den'],
    ['NA KAŽDÝ DEN', 'na_kazdy_den'],
    ['na-maximum', 'na_maximum'],
    ['Testovací účet', 'test'],
    ['Business XL', null],
    ['', null],
    [null, null],
    [42, null],
]);

it('names a plan from the limit only where the limit is unambiguous', function (mixed $limit, ?string $plan) {
    expect(Plans::fromLimit($limit))->toBe($plan);
})->with([[1500, null], [3000, 'na_kazdy_den'], [20000, 'na_maximum'], [10000, 'test'], ['3000', 'na_kazdy_den'], [null, null]]);

it('prefers the plan setting, then the account plan, then its limit', function () {
    expect(Plans::resolve('na_lehko', ['plan' => 'Na maximum']))->toBe('na_lehko')
        ->and(Plans::resolve('auto', ['plan' => 'Na maximum', 'api_calls_limit' => 3000]))->toBe('na_maximum')
        ->and(Plans::resolve('auto', ['plan' => '???', 'api_calls_limit' => 3000]))->toBe('na_kazdy_den')
        ->and(Plans::resolve('auto', ['plan' => '???', 'api_calls_limit' => 1500]))->toBeNull()
        ->and(Plans::resolve('auto', null))->toBeNull();
});

it('knows the §19.2 limits and the A.24 features, and nothing for an unknown plan', function () {
    expect(Plans::LIMITS)->toBe(['zdarma' => 1500, 'na_lehko' => 1500, 'na_kazdy_den' => 3000, 'na_maximum' => 20000, 'test' => 10000])
        ->and(Plans::features('zdarma'))->toBe(['webhooks' => false, 'pairing' => false, 'inventory' => false, 'peppol' => false, 'messages' => false])
        ->and(Plans::features('na_lehko'))->toBe(['webhooks' => true, 'pairing' => false, 'inventory' => false, 'peppol' => true, 'messages' => true])
        ->and(Plans::features('na_kazdy_den')['pairing'])->toBeTrue()
        ->and(Plans::features('na_maximum')['inventory'])->toBeTrue()
        ->and(Plans::features(null))->toBe(['webhooks' => null, 'pairing' => null, 'inventory' => null, 'peppol' => null, 'messages' => null]);
});

it('merges the overrides of a connection over the package settings and falls back on a bad time zone', function () {
    $settings = new Settings(fakturoidPackage(['fakturoid' => ['timezone' => 'Nowhere/Else']]));
    $connection = new \Elcreator\aFina\Connections\Connection('id-1', 'fakturoid', 'invoicing', 'live', 'demo-shop', 'active',
        ['overrides' => ['quota' => ['on_exhausted' => 'defer'], 'fakturoid' => ['timezone' => 'Europe/Bratislava']]], 1, 0, null, false);

    expect($settings->get($connection, 'quota.on_exhausted'))->toBe('defer')
        ->and($settings->get($connection, 'quota.monthly'))->toBe('auto')
        ->and($settings->get(null, 'quota.on_exhausted'))->toBe('continue')
        ->and($settings->get($connection, 'no.such.key', 'x'))->toBe('x')
        ->and($settings->timeZone($connection)->getName())->toBe('Europe/Bratislava')
        ->and($settings->timeZone(null)->getName())->toBe('Europe/Prague');
});
