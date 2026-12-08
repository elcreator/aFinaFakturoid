<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->connection = fakturoidConnection($this->s);
    $this->grants = fn () => count($this->fake->calls('POST', 'oauth/token'));
    $this->stored = fn () => $this->s['repo']->credentials($this->connection->id());
    $this->clearAccess = fn () => $this->s['repo']->replaceCredentials($this->connection->id(), $this->s['repo']->get($this->connection->id())->credentialsRevision(), ['access_token' => null, 'expires_at' => null]);
});

it('refreshes once with the stored refresh grant and serves the access grant from the cache after that', function () {
    $tokens = $this->s['clients']->tokens($this->connection);
    ($this->clearAccess)();
    $this->fake->clearJournal();

    $first = $tokens->token();
    $second = $tokens->token();
    $call = $this->fake->calls('POST', 'oauth/token')[0];

    expect($first)->toBe($second)
        ->and(($this->grants)())->toBe(1)
        ->and($call->auth)->toBe('basic')
        ->and($call->body)->toMatchArray(['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::MASK])
        ->and(($this->stored)())->toMatchArray(['access_token' => $first, 'expires_at' => (string) ($this->fake->now()->getTimestamp() + 7200), 'refresh_token' => FakeFakturoid::REFRESH_TOKEN]);
});

it('refreshes 5 minutes before the access grant expires, not earlier', function () {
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

it('refreshes on expiry and goes on with the business call', function () {
    $client = $this->s['clients']->forConnection($this->connection);
    $client->get('invoices.json');
    fakturoidTravel($this->fake, 7200);
    $this->fake->clearJournal();

    $response = $client->get('invoices.json');

    expect($response->status)->toBe(200)
        ->and(($this->grants)())->toBe(1)
        ->and(array_map(fn ($c) => $c->status, $this->fake->calls('GET', 'accounts/*/invoices.json')))->toBe([200]);
});

it('lets two processes share one access grant: one refresh between them', function () {
    $this->fake->clearJournal();
    fakturoidTravel($this->fake, 7200);
    $a = $this->s['clients']->tokens($this->connection);
    $b = $this->s['clients']->tokens($this->connection);

    $fromA = $a->token();
    $fromB = $b->token();

    expect($fromA)->toBe($fromB)->and(($this->grants)())->toBe(1);
});

it('clears the stored access grant on invalidate only if it is still the one handed out', function () {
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
        ->and(($this->stored)()['access_token'])->toBe($new)
        ->and(($this->stored)()['refresh_token'])->toBe(FakeFakturoid::REFRESH_TOKEN);
});

it('answers a 401 on a business call with exactly one refresh and one repeat', function () {
    $client = $this->s['clients']->forConnection($this->connection);
    $client->get('account.json');
    $this->fake->expireTokens()->clearJournal();

    $response = $client->get('account.json');

    expect($response->status)->toBe(200)
        ->and(($this->grants)())->toBe(1)
        ->and(array_map(fn ($c) => $c->status, $this->fake->calls('GET')))->toBe([401, 200])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('moves the connection to needs_reauth when the owner revoked the access in Fakturoid', function (string $how) {
    $how === 'revoked' ? $this->fake->revokeGrants() : $this->fake->inject(Fault::grantRevoked(), 'POST', 'oauth/token');
    ($this->clearAccess)();

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection($this->connection)->get('invoices.json'));
    $connection = $this->s['repo']->get($this->connection->id());

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and([$connection->status(), $connection->statusReason()])->toBe(['needs_reauth', 'invalid_grant'])
        ->and((new OutcomeMapper())->map($e)->code)->toBe('inactive')
        ->and($this->fake->calls('GET', 'accounts/*/invoices.json'))->toBe([])
        ->and(($this->stored)())->not->toHaveKey('access_token')
        ->and(($this->stored)()['refresh_token'])->toBe(FakeFakturoid::REFRESH_TOKEN);
})->with(['revoked', 'injected fault']);

it('moves the connection to needs_reauth when Fakturoid refuses the app', function () {
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001');
    fakturoidTravel($this->fake, 7200);

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('needs_reauth');
});

it('moves the connection to needs_reauth on a second 401 of a business call', function () {
    // Grants the API never accepts: the refresh after the first 401 is refused again.
    $refused = new \Elcreator\aFinaFakturoid\Http\StaticTokenProvider('fake-access-never-valid-1', 'fake-access-never-valid-2');

    $e = fakturoidCatch(fn () => $this->s['clients']->forConnection($this->connection, $refused)->get('invoices.json'));

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($refused->refused)->toBe(['fake-access-never-valid-2'])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('needs_reauth')
        ->and($this->s['repo']->get($this->connection->id())->statusReason())->toBe('access_refused');
});

it('reports a second 401 to the kernel with the refreshed token: the grant is dropped and the connection needs_reauth', function () {
    $client = $this->s['clients']->forConnection($this->connection);
    $client->get('account.json');
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::unauthorized(), 'GET', 'accounts/*/invoices.json', 2)->clearJournal();

    $e = fakturoidCatch(fn () => $client->get('invoices.json'));
    $connection = $this->s['repo']->get($this->connection->id());

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and(($this->grants)())->toBe(1)
        ->and(array_map(fn ($c) => $c->status, $this->fake->calls('GET')))->toBe([401, 401])
        ->and([$connection->status(), $connection->statusReason()])->toBe(['needs_reauth', 'access_refused'])
        ->and(($this->stored)())->not->toHaveKey('access_token')
        ->and(($this->stored)()['refresh_token'])->toBe(FakeFakturoid::REFRESH_TOKEN);
});

it('ignores a late 401 report for a token the kernel no longer holds', function () {
    $tokens = $this->s['clients']->tokens($this->connection);
    $old = $tokens->token();
    $tokens->invalidate();
    $new = $tokens->token();

    $tokens->refused($old);

    expect($new)->not->toBe($old)
        ->and(($this->stored)()['access_token'])->toBe($new)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('waits for a new connect when the grant was stored by 0.1.3 or earlier, sending nothing', function () {
    // The package's own formula before the kernel's connect: such a grant counts as none.
    $this->s['repo']->replaceOAuthCredentials($this->connection->id(), [
        'grant_client' => substr(hash('sha256', 'fakturoid-app:' . FakeFakturoid::CLIENT_ID), 0, 16),
        'access_token' => null,
        'expires_at' => null,
    ]);
    $this->fake->clearJournal();

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $checked = $this->s['manager']->test($this->connection->id());

    expect($e)->toBeInstanceOf(NotConnected::class)
        ->and($checked->connection->status())->toBe('pending_auth')
        ->and($checked->check->checks)->toMatchArray(['client' => true, 'authorization' => false, 'missing' => 'authorization'])
        ->and($this->fake->calls())->toBe([]);
});

it('refreshes nothing for a disabled connection and never moves it', function () {
    $this->s['manager']->disable($this->connection->id());
    fakturoidTravel($this->fake, 7200);
    $this->fake->revokeGrants()->clearJournal();

    $inactive = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $forCheck = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection, true)->token());

    expect($inactive)->toBeInstanceOf(ConnectionInactive::class)
        ->and((new OutcomeMapper())->map($inactive)->code)->toBe('inactive')
        ->and($forCheck)->toBeInstanceOf(ConnectionInactive::class)
        ->and(($this->grants)())->toBe(0)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('disabled');
});

it('refuses without the OAuth app, sending nothing', function () {
    $this->s['repo']->replaceCredentials($this->connection->id(), $this->s['repo']->get($this->connection->id())->credentialsRevision(), ['client_secret' => null, 'access_token' => null]);
    $this->fake->clearJournal();

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());

    expect($e)->toBeInstanceOf(ConfigurationError::class)
        ->and($e->errorCode)->toBe('CONFIG_CREDENTIALS')
        ->and($e->remedy())->toBe('aFinaFakturoid::global.remedy_config_credentials')
        ->and($this->fake->calls())->toBe([]);
});

it('waits as not connected without a refresh grant, sending nothing', function () {
    $connection = fakturoidConnection($this->s, accountKey: 'other-key', config: ['account_slug' => 'other-key'], connect: false);
    $this->fake->clearJournal();

    $e = fakturoidCatch(fn () => $this->s['clients']->tokens($connection)->token());

    expect($e)->toBeInstanceOf(NotConnected::class)
        ->and((new OutcomeMapper())->map($e)->code)->toBe('inactive')
        ->and($e->remedy())->toBe('aFinaFakturoid::global.remedy_not_connected')
        ->and($this->fake->calls())->toBe([]);
});

it('keeps the authorization for a new secret of the same app, and asks for a new connect for another app', function () {
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'new-secret-for-tests-0002');
    $secret = $this->s['manager']->setCredentials($this->connection->id(), ['client_secret' => 'new-secret-for-tests-0002']);
    $this->fake->client('another-app-0002', 'another-secret-0002');
    $other = $this->s['manager']->setCredentials($this->connection->id(), ['client_id' => 'another-app-0002', 'client_secret' => 'another-secret-0002']);

    expect($secret->connection->status())->toBe('active')
        ->and($other->connection->status())->toBe('pending_auth')
        ->and($other->check->checks)->toMatchArray(['client' => true, 'authorization' => false, 'missing' => 'authorization']);
});

it('lifts needs_reauth only with a refresh done now, even while a cached access grant is still valid', function () {
    $this->s['repo']->transitionStatus($this->connection->id(), 'needs_reauth', 'invalid_grant');
    $this->fake->revokeGrants(FakeFakturoid::CLIENT_ID)->clearJournal();
    // The cached access grant is still stored; only a refresh can prove the authorization.
    $this->fake->issueToken();

    $still = $this->s['manager']->test($this->connection->id());

    expect($still->connection->status())->toBe('needs_reauth')
        ->and(($this->grants)())->toBe(1);
});

it('keeps needs_reauth when the authorization cannot be verified for an outage', function () {
    $this->s['repo']->transitionStatus($this->connection->id(), 'needs_reauth', 'invalid_grant');
    $this->fake->inject(Fault::serverError(503), 'POST', 'oauth/token');

    $saved = $this->s['manager']->test($this->connection->id());

    expect($saved->connection->status())->toBe('needs_reauth')
        ->and($saved->check->message)->toContain('could not be verified');
});

it('keeps the grants, the secret and the Authorization header out of logs, checks, status reasons and the fake journal', function () {
    $this->fake->inject(Fault::grantRevoked(), 'POST', 'oauth/token');
    fakturoidTravel($this->fake, 7200);
    fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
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
        ->and($everything)->not->toContain(FakeFakturoid::REFRESH_TOKEN)
        ->and($everything)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($everything)->not->toContain(base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET))
        ->and($everything)->not->toContain('Bearer ')
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('documents the renewal margin and Fakturoid\'s lifetime', function () {
    expect([OAuthTokens::DEFAULT_REFRESH_BEFORE, FakeFakturoid::TOKEN_TTL])->toBe([300, 7200])
        ->and(($this->stored)()[OAuthCredentials::GRANT_CLIENT])->toBe(OAuthCredentials::clientHash(FakeFakturoid::CLIENT_ID));
});

it('reports a 429 from the token endpoint as a rate limit with the package default delay, a 5xx as an outage', function () {
    ($this->clearAccess)();
    $this->fake->inject(Fault::rateLimited(30), 'POST', 'oauth/token')->clearJournal();

    $limited = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());
    $this->fake->inject(Fault::serverError(503), 'POST', 'oauth/token');
    $down = fakturoidCatch(fn () => $this->s['clients']->tokens($this->connection)->token());

    // The kernel does not pass Retry-After on, so the package's default applies.
    expect($limited)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\RateLimited::class)
        ->and($limited->retryAfterSeconds)->toBe(\Elcreator\aFinaFakturoid\Http\ErrorMap::DEFAULT_RETRY_SECONDS)
        ->and($limited->httpStatus)->toBe(429)
        ->and($down)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\Transient::class)
        ->and($down->httpStatus)->toBe(503)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});
