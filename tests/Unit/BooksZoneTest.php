<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Config\Repository;

// TZ15b: aFina is told the zone the invoices are dated in, to compare it with the time zone of the business.

it('tells aFina fakturoid.timezone as the zone of the books', function (array $package, string $zone) {
    fakturoidBoot();
    $connection = fakturoidInbound(FakeFakturoid::seeded(), $package)['connection'];
    $app = fakturoidBoot(migrate: false);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => $package]]]));
    $app->singleton(SetupChecks::class);
    (new aFinaFakturoidServiceProvider($app))->register();

    expect($app->make(SetupChecks::class)->described($connection)?->booksZone)->toBe($zone);
})->with([
    'the shipped default' => [[], 'Europe/Prague'],
    'set by the site' => [['fakturoid' => ['timezone' => 'America/New_York']], 'America/New_York'],
    // What the invoices are dated in when the setting cannot be read.
    'unreadable' => [['fakturoid' => ['timezone' => 'Nowhere/City']], 'Europe/Prague'],
])->skip(fn () => !property_exists(PackageSetup::class, 'booksZone'), 'this aFina does not compare the zone of the books');
