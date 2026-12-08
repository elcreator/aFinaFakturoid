<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** aFina's one OAuth callback, on a nip.io host: Fakturoid does not allow localhost. */
const FAKTUROID_TEST_REDIRECT = 'https://shop.127.0.0.1.nip.io/manager/modules/0960e823c33df0a4b9dcdf50e7a7dcb1/oauth/callback';

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->fake->client(FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET, FAKTUROID_TEST_REDIRECT);
    $this->connect = Container::getInstance()->make(OAuthConnect::class);
    $this->connection = fakturoidConnection($this->s, connect: false);
    $this->start = fn (?string $id = null, int $user = 7, string $redirect = FAKTUROID_TEST_REDIRECT) => $this->connect->start($id ?? $this->connection->id(), $user, $redirect);
    $this->complete = fn (array $query, int $user = 7) => $this->connect->complete($query, $user, FAKTUROID_TEST_REDIRECT);
    $this->exchanges = fn () => array_values(array_filter($this->fake->calls('POST', 'oauth/token'), fn ($c) => ($c->body['grant_type'] ?? null) === 'authorization_code'));
    // The owner approves on Fakturoid's page: the browser comes back with the callback's query.
    $this->approve = function (string $url): array {
        $location = $this->fake->handle('GET', $url, ['User-Agent' => 'Mozilla/5.0'])->headers['Location'];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    };
    $this->connected = fn (?string $id = null) => ($this->complete)(($this->approve)(($this->start)($id)->url));
});

it('stays pending_auth after the app is entered and until Fakturoid grants access, without calling Fakturoid', function () {
    expect($this->connection->status())->toBe('pending_auth')
        ->and($this->s['manager']->oauthConnected($this->connection->id()))->toBeFalse()
        ->and($this->s['manager']->test($this->connection->id())->check->checks)->toMatchArray(['client' => true, 'authorization' => false, 'missing' => 'authorization'])
        ->and($this->fake->calls())->toBe([]);
});

it('starts at Fakturoid\'s authorize page without PKCE or scopes, with a one-time state stored only as a hash', function () {
    $started = ($this->start)();
    parse_str((string) parse_url($started->url, PHP_URL_QUERY), $query);
    $row = DB::table(OAuthStates::TABLE)->first();

    expect($started->outcome)->toBe(OAuthConnect::REDIRECT)
        ->and(strtok($started->url, '?'))->toBe('https://app.fakturoid.cz/api/v3/oauth')
        ->and($query)->toMatchArray(['client_id' => FakeFakturoid::CLIENT_ID, 'redirect_uri' => FAKTUROID_TEST_REDIRECT, 'response_type' => 'code'])
        ->and($query)->not->toHaveKeys(['code_challenge', 'code_challenge_method', 'scope', 'resource'])
        ->and($query['state'])->toMatch('~^[A-Za-z0-9_-]{43}$~')
        ->and($row->state_hash)->toBe(hash('sha256', $query['state']))
        ->and(json_encode(DB::table(OAuthStates::TABLE)->get()))->not->toContain($query['state'])
        ->and([$row->connection_id, (int) $row->user_id, $row->verifier])->toBe([$this->connection->id(), 7, null])
        ->and($this->fake->calls())->toBe([]);
});

it('refuses to start without an absolute redirect URL, without the app, for a disabled or an unknown connection', function () {
    $other = fakturoidConnection($this->s, ['account_slug' => 'free-shop'], ['client_id' => FakeFakturoid::CLIENT_ID], connect: false);
    $disabled = fakturoidConnection($this->s, ['account_slug' => 'third-shop'], connect: false);
    $this->s['manager']->disable($disabled->id());

    expect(($this->start)(null, 7, '/manager/modules/x/oauth/callback')->outcome)->toBe(OAuthConnect::NO_SITE_URL)
        ->and(($this->start)($other->id())->outcome)->toBe(OAuthConnect::MISSING_CLIENT)
        ->and(($this->start)($disabled->id())->outcome)->toBe(OAuthConnect::DISABLED)
        ->and(($this->start)('0192a4f0-7c1e-7d3a-9b1e-000000000009')->outcome)->toBe(OAuthConnect::NOT_FOUND)
        ->and(($this->start)(null, 0)->outcome)->toBe(OAuthConnect::NO_SESSION)
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0);
});

it('connects on the callback: exchanges the code once with HTTP Basic, stores the grant and activates the connection', function () {
    $result = ($this->connected)();
    $credentials = $this->s['repo']->credentials($this->connection->id());
    $exchange = ($this->exchanges)()[0];

    expect([$result->outcome, $result->connectionId, $result->status])->toBe([OAuthConnect::CONNECTED, $this->connection->id(), 'active'])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active')
        ->and(($this->exchanges)())->toHaveCount(1)
        ->and($exchange->auth)->toBe('basic')
        ->and($exchange->body)->toMatchArray(['grant_type' => 'authorization_code', 'code' => FakeFakturoid::MASK, 'redirect_uri' => FAKTUROID_TEST_REDIRECT])
        ->and($exchange->body)->not->toHaveKeys(['code_verifier', 'client_secret'])
        ->and($credentials['refresh_token'])->toStartWith('fake-refresh-')
        ->and($credentials[OAuthCredentials::GRANT_CLIENT])->toBe(OAuthCredentials::clientHash(FakeFakturoid::CLIENT_ID))
        ->and($credentials[OAuthCredentials::EXPIRES_AT])->toBe((string) ($this->fake->now()->getTimestamp() + FakeFakturoid::TOKEN_TTL))
        ->and($credentials)->toHaveKey('access_token')
        ->and($this->s['manager']->oauthConnected($this->connection->id()))->toBeTrue()
        ->and($this->s['manager']->storedSecretKeys($this->connection->id()))->toEqualCanonicalizing(['client_id', 'client_secret']);
});

it('sends the connection\'s User-Agent to the token endpoint: Fakturoid refuses a grant request without it', function () {
    $profile = $this->s['manager']->oauthProfile($this->connection);

    expect($profile->headers)->toBe(['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')'])
        ->and(($this->connected)()->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(array_map(fn ($c) => $c->status, $this->fake->calls('POST', 'oauth/token')))->toBe([200, 200]);
});

it('refuses a malformed, unknown, reused or expired state without exchanging anything', function () {
    $query = ($this->approve)(($this->start)()->url);

    $malformed = ($this->complete)(['state' => 'short', 'code' => 'x']);
    $unknown = ($this->complete)(['state' => str_repeat('A', 43), 'code' => 'x']);
    $first = ($this->complete)($query);
    $reused = ($this->complete)($query);
    $late = ($this->approve)(($this->start)()->url);
    fakturoidTravel($this->fake, OAuthStates::TTL);
    $expired = ($this->complete)($late);

    expect([$malformed->outcome, $unknown->outcome])->toBe([OAuthStates::INVALID, OAuthStates::INVALID])
        ->and($first->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and([$reused->outcome, $reused->connectionId])->toBe([OAuthStates::USED, null])
        ->and($expired->outcome)->toBe(OAuthStates::EXPIRED)
        ->and(($this->exchanges)())->toHaveCount(1);
});

it('lets a newer connect of the same connection use up the older one', function () {
    $older = ($this->approve)(($this->start)()->url);
    $newer = ($this->approve)(($this->start)()->url);

    expect(($this->complete)($older)->outcome)->toBe(OAuthStates::USED)
        ->and(($this->complete)($newer)->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(($this->exchanges)())->toHaveCount(1);
});

it('refuses a callback in another manager\'s session or without one, and burns the state', function (int $user, string $outcome) {
    $query = ($this->approve)(($this->start)()->url);

    $other = ($this->complete)($query, $user);
    $owner = ($this->complete)($query);

    expect($other->outcome)->toBe($outcome)
        ->and($owner->outcome)->toBe(OAuthStates::USED)
        ->and(($this->exchanges)())->toBe([])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
})->with(['another manager' => [8, OAuthConnect::USER_MISMATCH], 'no session' => [0, OAuthConnect::NO_SESSION]]);

it('changes nothing when the owner declines in Fakturoid', function () {
    $state = ($this->approve)(($this->start)()->url)['state'];

    $result = ($this->complete)(['state' => $state, 'error' => 'access_denied']);

    expect($result->outcome)->toBe(OAuthConnect::ACCESS_DENIED)
        ->and(($this->exchanges)())->toBe([])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('reports a code Fakturoid refuses (expired after 5 minutes) and changes nothing', function () {
    $query = ($this->approve)(($this->start)()->url);
    fakturoidTravel($this->fake, FakeFakturoid::CODE_TTL);

    $result = ($this->complete)($query);

    expect($result->outcome)->toBe(OAuthConnect::CODE_REFUSED)
        ->and($this->s['repo']->credentials($this->connection->id()))->not->toHaveKey('refresh_token')
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('reports a refused app and keeps a working connection\'s grant', function () {
    ($this->connected)();
    $before = $this->s['repo']->credentials($this->connection->id())['refresh_token'];
    $query = ($this->approve)(($this->start)()->url);
    $this->fake->client(FakeFakturoid::CLIENT_ID, 'rotated-in-fakturoid-0001', FAKTUROID_TEST_REDIRECT);

    $result = ($this->complete)($query);

    expect($result->outcome)->toBe(OAuthConnect::CLIENT_REFUSED)
        ->and($this->s['repo']->credentials($this->connection->id())['refresh_token'])->toBe($before)
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('reconnects a connection whose authorization was revoked', function () {
    $connected = fakturoidConnection($this->s, ['account_slug' => 'free-shop']);
    $this->fake->revokeGrants();
    $refused = $this->s['manager']->test($connected->id());

    $result = ($this->connected)($connected->id());

    expect($refused->connection->status())->toBe('needs_reauth')
        ->and($result->status)->toBe('degraded')
        ->and($this->s['repo']->get($connected->id())->statusReason())->not->toBe('invalid_grant')
        ->and($this->s['repo']->credentials($connected->id())['refresh_token'])->not->toBe(FakeFakturoid::REFRESH_TOKEN);
});

it('disconnects: revokes the grant at Fakturoid, drops it and waits for a new connect', function () {
    ($this->connected)();
    $refresh = $this->s['repo']->credentials($this->connection->id())['refresh_token'];

    OAuthTokens::for($this->connection)->disconnect();
    $revoke = $this->fake->calls('POST', 'oauth/revoke');

    expect($revoke)->toHaveCount(1)
        ->and($revoke[0]->auth)->toBe('basic')
        ->and($this->fake->state()->grants)->not->toHaveKey($refresh)
        ->and($this->s['repo']->credentials($this->connection->id()))->not->toHaveKeys(['refresh_token', 'access_token', 'grant_client'])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('needs a manager with afina_manage in the manager, and never connects through the agent tools', function () {
    \FakturoidTestCore::$manager = 7;
    \FakturoidTestCore::$permissions = [Permissions::VIEW];
    $viewer = fakturoidCatch(fn () => (new ConnectionAdmin(Container::getInstance(), Access::current(Access::MANAGER)))->oauthStart(['connection' => $this->connection->id()], FAKTUROID_TEST_REDIRECT));
    $agent = fakturoidCatch(fn () => (new ConnectionAdmin(Container::getInstance(), new Access(7, Access::MCP)))->oauthStart(['connection' => $this->connection->id()], FAKTUROID_TEST_REDIRECT));
    \FakturoidTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
    $manager = (new ConnectionAdmin(Container::getInstance(), Access::current(Access::MANAGER)))->oauthStart(['connection' => $this->connection->id()], FAKTUROID_TEST_REDIRECT);
    \FakturoidTestCore::$permissions = [Permissions::VIEW];
    $viewerBack = fakturoidCatch(fn () => (new ConnectionAdmin(Container::getInstance(), Access::current(Access::MANAGER)))->oauthCallback(($this->approve)($manager['url']), FAKTUROID_TEST_REDIRECT));

    expect($viewer)->toBeInstanceOf(AdminFailure::class)
        ->and($viewer->error)->toBe('forbidden')
        ->and($viewerBack)->toBeInstanceOf(AdminFailure::class)
        ->and($viewerBack->error)->toBe('forbidden')
        ->and(($this->exchanges)())->toBe([])
        ->and($agent)->toBeInstanceOf(AdminFailure::class)
        ->and($agent->error)->toBe('refused')
        ->and($manager['outcome'])->toBe(OAuthConnect::REDIRECT)
        ->and(strtok($manager['url'], '?'))->toBe('https://app.fakturoid.cz/api/v3/oauth');
});

it('stores nothing when a connection whose settings make no client is connected: the token call has no contact User-Agent', function () {
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', $this->connection->accountKey(), $this->connection->status(),
        ['contact_email' => 'not-an-email'] + $this->connection->config(), $this->connection->configRevision()));

    $result = ($this->connected)();
    $token = $this->fake->calls('POST', 'oauth/token');

    expect($result->outcome)->toBe(OAuthConnect::CODE_REFUSED)
        ->and(array_map(fn ($c) => $c->status, $token))->toBe([400])
        ->and($this->s['repo']->credentials($this->connection->id()))->not->toHaveKeys(['refresh_token', 'access_token', 'grant_client'])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('never gets a code back to a localhost redirect URL, which Fakturoid does not allow', function () {
    $local = 'http://localhost/manager/modules/0960e823c33df0a4b9dcdf50e7a7dcb1/oauth/callback';
    $this->fake->client(FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET, $local);

    $page = $this->fake->handle('GET', ($this->start)(null, 7, $local)->url, ['User-Agent' => 'Mozilla/5.0']);

    expect($page->status)->toBe(400)
        ->and($page->headers)->not->toHaveKey('Location');
});

it('keeps the code, the state and the grants out of logs, checks and status reasons', function () {
    $query = ($this->approve)(($this->start)()->url);
    ($this->complete)($query);
    ($this->complete)($query);
    $credentials = $this->s['repo']->credentials($this->connection->id());
    $row = DB::table('afina_connections')->where('id', $this->connection->id())->first();
    // Fakturoid's own journal of the fake legitimately saw the state in the authorize URL; the package's records not.
    $ours = json_encode([$this->s['logger']->records, $row->health, $row->status_reason, $row->config]);
    $everything = json_encode([$ours, $this->fake->toArray()['journal']]);

    expect($everything)->not->toContain($query['code'])
        ->and($ours)->not->toContain($query['state'])
        ->and($everything)->not->toContain($credentials['refresh_token'])
        ->and($everything)->not->toContain($credentials['access_token'])
        ->and($everything)->not->toContain(FakeFakturoid::CLIENT_SECRET);
});
