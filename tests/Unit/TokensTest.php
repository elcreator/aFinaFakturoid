<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Auth\ClientCredentialsTokens;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->connection = fakturoidConnection($this->s);
    $this->grants = fn () => count($this->fake->calls('POST', 'oauth/token'));
    $this->stored = fn () => $this->s['repo']->credentials($this->connection->id());
});

it('requests a grant once and serves it from the cache after that', function () {
    $tokens = $this->s['clients']->tokens($this->connection);
    $this->s['repo']->replaceCredentials($this->connection->id(), $this->s['repo']->get($this->connection->id())->credentialsRevision(), ['access_token' => null, 'expires_at' => null, 'token_for' => null]);
    $this->fake->clearJournal();

    $first = $tokens->token();
    $second = $tokens->token();

    expect($first)->toBe($second)
        ->and(($this->grants)())->toBe(1)
        ->and(($this->stored)())->toMatchArray(['access_token' => $first, 'expires_at' => (string) ($this->fake->now()->getTimestamp() + 7200)])
        ->and($this->fake->calls('POST', 'oauth/token')[0]->auth)->toBe('basic');
});

it('renews 5 minutes before the grant expires, not earlier', function () {
    $tokens = $this->s['clients']->tokens($this->connection);
    $first = $tokens->token();
    $this->fake->clearJournal();

    fakturoidTravel($this->fake, 7200 - 301);
    $still = $tokens->token();
    fakturoidTravel($this->fake, 2);
    $renewed = $tokens->token();

    expect($still)->toBe($first)
        ->and($renewed)->not->toBe($first)
        ->and(($this->grants)())->toBe(1);
});

it('lets two processes share one grant: one request between them', function () {
    $this->fake->clearJournal();
    fakturoidTravel($this->fake, 7200);
    $a = $this->s['clients']->tokens($this->connection);
    $b = $this->s['clients']->tokens($this->connection);

    $fromA = $a->token();
    $fromB = $b->token();

    expect($fromA)->toBe($fromB)->and(($this->grants)())->toBe(1);
});

it('clears the stored grant on invalidate only if it is still the one handed out', function () {
    $a = $this->s['clients']->tokens($this->connection);
    $b = $this->s['clients']->tokens($this->connection);
    $old = $a->token();
    $b->token();
    $this->fake->clearJournal();

    $a->invalidate();
    $new = $a->token();
    $b->invalidate();
    $fromB = $b->token();

    expect($new)->not->toBe($old)
        ->and($fromB)->toBe($new)
        ->and(($this->grants)())->toBe(1)
        ->and(($this->stored)()['access_token'])->toBe($new);
});

it('answers a 401 on a business call with exactly one renewal and one repeat', function () {
    $client = $this->s['clients']->forConnection($this->connection);
    $client->get('account.json');
    $this->fake->expireTokens()->clearJournal();

    $response = $client->get('account.json');

    expect($response->status)->toBe(200)
        ->and(($this->grants)())->toBe(1)
        ->and(array_map(fn ($c) => $c->status, $this->fake->calls('GET')))->toBe([401, 200])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('moves the connection to needs_reauth on invalid_client', function () {
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001');
    fakturoidTravel($this->fake, 7200);

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $connection = $this->s['repo']->get($this->connection->id());

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($connection->status())->toBe('needs_reauth')
        ->and($connection->statusReason())->toBe('invalid_client')
        ->and((new OutcomeMapper())->map($e)->code)->toBe('inactive');
});

it('moves the connection to needs_reauth on a second 401 of a business call', function () {
    // Grants the API never accepts: the renewal after the first 401 is refused again.
    $refused = new \Elcreator\aFinaFakturoid\Http\StaticTokenProvider('fake-access-never-valid-1', 'fake-access-never-valid-2');

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection($this->connection, $refused)->get('invoices.json'));

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('needs_reauth')
        ->and($this->s['repo']->get($this->connection->id())->statusReason())->toBe('access_refused');
});

it('asks no grant for a disabled connection and never moves it', function () {
    $this->s['manager']->disable($this->connection->id());
    fakturoidTravel($this->fake, 7200);
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001')->clearJournal();

    $inactive = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $refused = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection, true)->token());

    expect($inactive)->toBeInstanceOf(ConnectionInactive::class)
        ->and((new OutcomeMapper())->map($inactive)->code)->toBe('inactive')
        ->and($refused)->toBeInstanceOf(AuthFailed::class)
        ->and(($this->grants)())->toBe(1)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('disabled');
});

it('refuses without a client id and secret, sending nothing', function () {
    $this->s['repo']->replaceCredentials($this->connection->id(), $this->s['repo']->get($this->connection->id())->credentialsRevision(), ['client_secret' => null, 'access_token' => null]);
    $this->fake->clearJournal();

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());

    expect($e)->toBeInstanceOf(ConfigurationError::class)
        ->and($e->errorCode)->toBe('CONFIG_CREDENTIALS')
        ->and($e->remedy())->toBe('aFinaFakturoid::global.remedy_config_credentials')
        ->and($this->fake->calls())->toBe([]);
});

it('never answers a new secret with the grant of the old one', function () {
    $old = ($this->stored)()['access_token'];
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'new-secret-for-tests-0002');

    $saved = $this->s['manager']->setCredentials($this->connection->id(), ['client_secret' => 'new-secret-for-tests-0002']);

    expect($saved->connection->status())->toBe('active')
        ->and(($this->stored)()['access_token'])->not->toBe($old);
});

it('lifts needs_reauth only with a grant requested now, even while a cached one is still valid', function () {
    $this->s['repo']->transitionStatus($this->connection->id(), 'needs_reauth', 'access_refused');
    $this->fake->client(FakeFakturoid::CLIENT_ID, null)->clearJournal();

    $still = $this->s['manager']->test($this->connection->id());

    expect($still->connection->status())->toBe('needs_reauth')
        ->and(($this->grants)())->toBe(1);

    $this->fake->client(FakeFakturoid::CLIENT_ID, 'new-secret-for-tests-0002');
    $fixed = $this->s['manager']->setCredentials($this->connection->id(), ['client_secret' => 'new-secret-for-tests-0002']);

    expect($fixed->connection->status())->toBe('active')
        ->and(($this->grants)())->toBe(2);
});

it('keeps needs_reauth when the new client cannot be verified for an outage', function () {
    $this->s['repo']->transitionStatus($this->connection->id(), 'needs_reauth', 'access_refused');
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::serverError(503), 'POST', 'oauth/token');

    $saved = $this->s['manager']->test($this->connection->id());

    expect($saved->connection->status())->toBe('needs_reauth')
        ->and($saved->check->message)->toContain('could not be verified');
});

it('keeps the grant, the secret and the Authorization header out of logs, checks, status reasons and the fake journal', function () {
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001');
    fakturoidTravel($this->fake, 7200);
    fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $this->fake->client(FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET);
    $this->s['manager']->test($this->connection->id());
    $grant = ($this->stored)()['access_token'];
    $this->s['clients']->forConnection($this->s['repo']->get($this->connection->id()))->get('invoices.json');
    $row = DB::table('afina_connections')->where('id', $this->connection->id())->first();

    $everything = json_encode([
        $this->s['logger']->records,
        $this->fake->toArray()['journal'],
        $row->health,
        $row->status_reason,
        $row->config,
    ]);

    expect($grant)->toStartWith('fake-access-')
        ->and($everything)->not->toContain($grant)
        ->and($everything)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($everything)->not->toContain(base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET))
        ->and($everything)->not->toContain('Bearer ')
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('documents the renewal margin and the default lifetime', function () {
    expect([ClientCredentialsTokens::RENEW_BEFORE, ClientCredentialsTokens::DEFAULT_TTL])->toBe([300, 7200]);
});
