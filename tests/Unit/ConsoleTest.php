<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Console\AccountsCommand;
use Elcreator\aFinaFakturoid\Console\DoctorCommand;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->private = function (string $output): void {
        $grants = array_keys($this->fake->toArray()['tokens']);

        expect($output)->not->toContain(FakeFakturoid::CLIENT_SECRET)
            ->and($output)->not->toContain(FakeFakturoid::CLIENT_ID)
            ->and($output)->not->toContain('Demo Owner')
            ->and($output)->not->toContain('owner@example.test')
            ->and($output)->not->toContain(FAKTUROID_TEST_CONTACT);

        foreach ($grants as $grant) {
            expect($output)->not->toContain($grant);
        }
    };
});

it('lists the accounts of the credentials with slug, name and company id, even for a wrong slug', function () {
    $connection = fakturoidConnection($this->s, ['account_slug' => 'typo-shop']);

    [$code, $output] = fakturoidRun(new AccountsCommand(), ['connection' => $connection->id()], $this->s['connections'], $this->s['clients']);

    expect($connection->status())->toBe('error')
        ->and($code)->toBe(0)
        ->and($output)->toContain('demo-shop')->toContain('Demo Shop s.r.o.')->toContain('12345679')
        ->and($output)->toContain('free-shop')->toContain('87654326');
    ($this->private)($output);
});

it('finds the connection by its account slug and marks it', function () {
    fakturoidConnection($this->s);

    [$code, $output] = fakturoidRun(new AccountsCommand(), ['connection' => 'demo-shop'], $this->s['connections'], $this->s['clients']);

    expect($code)->toBe(0)->and($output)->toContain('this connection');
});

it('fails with a reason for an unknown connection or refused credentials', function () {
    $connection = fakturoidConnection($this->s);
    [$unknown, $why] = fakturoidRun(new AccountsCommand(), ['connection' => 'nothing-here'], $this->s['connections'], $this->s['clients']);
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001');
    fakturoidTravel($this->fake, 7200);
    [$refused, $output] = fakturoidRun(new AccountsCommand(), ['connection' => $connection->id()], $this->s['connections'], $this->s['clients']);

    expect($unknown)->toBe(1)
        ->and($why)->toContain('No Fakturoid connection')
        ->and($refused)->toBe(1)
        ->and($output)->toContain('ACCESS_REFUSED');
    ($this->private)($output);
});

it('runs the check of every connection and shows steps, plan, quota and environment', function () {
    fakturoidConnection($this->s);
    fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::FREE_ACCOUNT]);

    [$code, $output] = fakturoidRun(new DoctorCommand(), [], $this->s['connections'], $this->s['manager'], $this->s['clients']);

    expect($code)->toBe(0)
        ->and($output)->toContain('demo-shop (live, ')->toContain('): active')
        ->and($output)->toContain('free-shop (live, ')->toContain('): degraded')
        ->and($output)->toContain('codes: no_webhooks,no_pairing')
        ->and($output)->toContain('plan: na_kazdy_den')->toContain('plan: zdarma')
        ->and($output)->toMatch('~quota 2026-12: \d+ of 3000 requests used \(0 %\), about \d+ MVP orders left; poll every \d+ min~')
        ->and($output)->toContain('environment: live, Fakturoid host: app.fakturoid.cz')
        ->and($output)->toContain('Redirect URL for the Fakturoid OAuth app, from the site URL the console sees: /manager/modules/' . md5('aFinaFakturoid') . '/oauth/callback');
    ($this->private)($output);
});

it('fails when a connection is not usable, and records the check', function () {
    $connection = fakturoidConnection($this->s, ['account_slug' => 'typo-shop']);

    [$code, $output] = fakturoidRun(new DoctorCommand(), ['connection' => $connection->id()], $this->s['connections'], $this->s['manager'], $this->s['clients']);

    expect($code)->toBe(1)
        ->and($output)->toContain('typo-shop (live, ' . $connection->id() . '): error')
        ->and($output)->toContain('fakturoid:accounts')
        ->and($this->s['manager']->lastCheck($connection->id())['status'])->toBe('error');
});

it('says so when there is no connection', function () {
    [$code, $output] = fakturoidRun(new DoctorCommand(), [], $this->s['connections'], $this->s['manager'], $this->s['clients']);

    expect($code)->toBe(0)->and($output)->toContain('No Fakturoid connection matches.');
});
