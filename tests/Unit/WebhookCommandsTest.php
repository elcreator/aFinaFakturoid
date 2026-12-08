<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Console\WebhooksInstallCommand;
use Elcreator\aFinaFakturoid\Console\WebhooksRotateCommand;
use Elcreator\aFinaFakturoid\Inbound\Webhooks;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (string $slug = FakeFakturoid::ACCOUNT): void {
        $this->s = fakturoidInbound($this->fake, [], $slug);
        $this->connection = $this->s['connection'];
        $this->slug = $slug;
    };
    ($this->setUp)();
    $this->install = fn (array $input = []) => fakturoidRun(new WebhooksInstallCommand(), $input + ['connection' => $this->slug, '--url' => 'https://shop.example/'],
        $this->s['connections'], $this->s['webhooks']);
    $this->rotate = fn () => fakturoidRun(new WebhooksRotateCommand(), ['connection' => $this->slug], $this->s['connections'], $this->s['webhooks']);
    $this->token = fn (string $key = 'webhook_token') => $this->s['repo']->credentials($this->connection->id())[$key] ?? null;
    $this->hooks = fn () => array_values($this->fake->state()->accounts[$this->slug]['webhooks']);
});

it('creates the webhook with a new token stored first, the §16.1 events and the kernel route, and never prints the token', function () {
    [$code, $out] = ($this->install)();
    $hook = ($this->hooks)()[0];
    $token = ($this->token)();
    $config = $this->s['repo']->get($this->connection->id())->config()[Webhooks::SETTING];

    expect($code)->toBe(0)
        ->and($hook['webhook_url'])->toBe('https://shop.example/afina/webhooks/' . $this->connection->publicId())
        ->and($hook['auth_header'])->toBe('Bearer ' . $token)
        ->and($hook['events'])->toBe(Webhooks::EVENTS)
        ->and($hook['active'])->toBeTrue()
        ->and($config)->toMatchArray(['id' => $hook['id'], 'url' => $hook['webhook_url']])
        ->and(json_encode($config))->not->toContain($token)
        ->and($out)->toContain((string) $hook['id'])
        ->and($out)->not->toContain($token)
        ->and(json_encode($this->fake->calls()))->not->toContain($token)
        ->and(json_encode($this->s['logger']->records ?? []))->not->toContain($token);
});

it('updates the same webhook with the same token when run again', function () {
    ($this->install)();
    $token = ($this->token)();

    [$code, $out] = ($this->install)();

    expect($code)->toBe(0)
        ->and(($this->hooks)())->toHaveCount(1)
        ->and(($this->token)())->toBe($token)
        ->and($this->fake->calls('PATCH'))->toHaveCount(1)
        ->and($out)->toContain('Updated');
});

it('explains a plan without webhooks and keeps the token for later', function () {
    ($this->setUp)('free-shop');

    [$code, $out] = ($this->install)();

    expect($code)->toBe(1)
        ->and($out)->toContain('no API webhooks')
        ->and($out)->toContain('polled')
        ->and(($this->token)())->toHaveLength(64);
});

it('explains an app Fakturoid has not approved for webhooks (webhooks_unapproved)', function () {
    $this->fake->switch('webhooks_unapproved');

    [$code, $out] = ($this->install)();

    expect($code)->toBe(1)
        ->and($out)->toContain('Fakturoid support')
        ->and($out)->toContain('polled');
});

it('refuses plain http on a live connection and a missing site URL', function () {
    [$http, $httpOut] = ($this->install)(['--url' => 'http://shop.example']);
    [$none, $noneOut] = ($this->install)(['--url' => '']);

    expect([$http, $none])->toBe([1, 1])
        ->and($httpOut)->toContain('https')
        ->and($noneOut)->toContain('--url')
        ->and($this->fake->calls('POST', 'accounts/demo-shop/webhooks.json'))->toBe([]);
});

it('warns that localhost is not reachable but installs on a test connection', function () {
    expect(Webhooks::url($this->connection, 'https://shop.example/base/'))->toBe('https://shop.example/base/afina/webhooks/' . $this->connection->publicId());

    $test = $this->s['manager']->create('fakturoid', '', 'test', 'demo-shop-test', ['account_slug' => 'demo-shop', 'contact_email' => FAKTUROID_TEST_CONTACT], fakturoidSecrets())->connection;

    expect(Webhooks::url($test, 'http://localhost:8080'))->toBe('http://localhost:8080/afina/webhooks/' . $test->publicId());
});

it('rotates the token: both accepted while Fakturoid is asked, then only the new one', function () {
    ($this->install)();
    $old = ($this->token)();
    $seen = [];
    $this->fake->route('PATCH', '/accounts/{slug}/webhooks/{id}.json', function ($request) use (&$seen) {
        $seen = [($this->token)(), ($this->token)('webhook_token_next')];
        $hook = $this->fake->state()->accounts[$this->slug]['webhooks'][$request->params['id']];
        $hook['auth_header'] = $request->input()['auth_header'];
        $this->fake->state()->accounts[$this->slug]['webhooks'][$request->params['id']] = $hook;

        return \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, $hook);
    });

    [$code, $out] = ($this->rotate)();
    $new = ($this->token)();

    expect($code)->toBe(0)
        ->and($seen[0])->toBe($old)
        ->and($seen[1])->toBe($new)
        ->and($new)->not->toBe($old)
        ->and(($this->token)('webhook_token_next'))->toBeNull()
        ->and(($this->hooks)()[0]['auth_header'])->toBe('Bearer ' . $new)
        ->and($out)->not->toContain($new)
        ->and($out)->not->toContain($old);
});

it('drops the new token when Fakturoid refuses it, and keeps both when the answer is lost', function () {
    ($this->install)();
    $old = ($this->token)();
    $this->fake->route('PATCH', '/accounts/{slug}/webhooks/{id}.json', static fn () => \Elcreator\aFinaFakturoid\Testing\FakeResponse::invalid('auth_header', 'is invalid'));

    [$refused] = ($this->rotate)();
    $afterRefusal = [($this->token)(), ($this->token)('webhook_token_next')];

    // The fake's own handlers again.
    $this->fake->webhooks()->register();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'PATCH', 'accounts/demo-shop/webhooks/*');
    [$doubt, $doubtOut] = ($this->rotate)();
    $next = ($this->token)('webhook_token_next');
    [$again] = ($this->rotate)();

    expect($refused)->toBe(1)
        ->and($afterRefusal)->toBe([$old, null])
        ->and($doubt)->toBe(1)
        ->and($doubtOut)->toContain('both are accepted')
        ->and(($next))->toHaveLength(64)
        ->and($again)->toBe(0)
        ->and(($this->token)())->toBe($next)
        ->and(($this->hooks)()[0]['auth_header'])->toBe('Bearer ' . $next);
});

it('asks for the install before a rotation', function () {
    [$code, $out] = ($this->rotate)();

    expect($code)->toBe(1)
        ->and($out)->toContain('fakturoid:webhooks:install');
});

it('keeps the installed webhook through an owner save of the connection', function () {
    ($this->install)();
    $current = $this->s['repo']->get($this->connection->id());
    $declared = array_diff_key($current->config(), [Webhooks::SETTING => 1, 'account' => 1]);

    $this->s['manager']->update($current->id(), $current->configRevision(), ['contact_email' => 'shop@example.test'] + $declared);
    [$code] = ($this->rotate)();

    expect($this->s['repo']->get($this->connection->id())->config()[Webhooks::SETTING]['id'] ?? null)->toBe(($this->hooks)()[0]['id'])
        ->and($code)->toBe(0);
});
