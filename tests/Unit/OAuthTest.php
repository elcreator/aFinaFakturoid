<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Auth\Authorization;
use Elcreator\aFinaFakturoid\Auth\AuthorizationCodeTokens;
use Elcreator\aFinaFakturoid\Auth\OAuthStates;
use Elcreator\aFinaFakturoid\Manager\ConnectController;
use Elcreator\aFinaFakturoid\Manager\ManagerGate;
use Elcreator\aFinaFakturoid\Manager\ManagerUrls;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

const FAKTUROID_TEST_MANAGER_URL = 'https://shop.example.test/manager/';

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->urls = new ManagerUrls(FAKTUROID_TEST_MANAGER_URL);
    $this->fake->client(FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET, $this->urls->callback());
    $this->states = new OAuthStates(new Clock(fn () => $this->fake->now()));
    $this->auth = new Authorization($this->s['clients'], $this->states, $this->s['manager'], $this->urls, $this->s['logger']);
    $this->connection = fakturoidConnection($this->s, connect: false);
    $this->exchanges = fn () => array_values(array_filter($this->fake->calls('POST', 'oauth/token'), fn ($c) => ($c->body['grant_type'] ?? null) === 'authorization_code'));
    // The owner approves on Fakturoid's page: the browser comes back with the callback's query.
    $this->approve = function (string $url): array {
        $location = $this->fake->handle('GET', $url, ['User-Agent' => 'Mozilla/5.0'])->headers['Location'];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    };
    $this->gate = fn (int $user, array $permissions) => new class ($user, $permissions) extends ManagerGate {
        public function __construct(private readonly int $user, private readonly array $permissions)
        {
        }

        public function userId(): int
        {
            return $this->user;
        }

        public function can(string $permission): bool
        {
            return $this->user > 0 && in_array($permission, $this->permissions, true);
        }
    };
    $this->controller = fn (int $user = 7, array $permissions = [ManagerGate::VIEW, ManagerGate::MANAGE])
        => new ConnectController($this->s['connections'], $this->auth, ($this->gate)($user, $permissions), $this->urls);
});

it('stays pending_auth after the app is entered and until Fakturoid grants access, without calling Fakturoid', function () {
    expect($this->connection->status())->toBe('pending_auth')
        ->and($this->s['manager']->test($this->connection->id())->check->checks)->toMatchArray(['client' => true, 'authorization' => false, 'missing' => 'authorization'])
        ->and($this->fake->calls())->toBe([]);
});

it('starts at Fakturoid\'s authorize page with a one-time state stored only as a hash', function () {
    $started = $this->auth->start($this->connection->id(), 7);
    parse_str((string) parse_url($started['url'], PHP_URL_QUERY), $query);
    $row = DB::table(OAuthStates::TABLE)->first();

    expect($started['error'])->toBeNull()
        ->and(strtok($started['url'], '?'))->toBe('https://app.fakturoid.cz/api/v3/oauth')
        ->and($query)->toMatchArray(['client_id' => FakeFakturoid::CLIENT_ID, 'redirect_uri' => FAKTUROID_TEST_MANAGER_URL . 'modules/' . md5('aFinaFakturoid') . '/oauth/callback', 'response_type' => 'code'])
        ->and($query['state'])->toMatch('~^[A-Za-z0-9_-]{43}$~')
        ->and($row->state_hash)->toBe(hash('sha256', $query['state']))
        ->and(json_encode(DB::table(OAuthStates::TABLE)->get()))->not->toContain($query['state'])
        ->and([$row->connection_id, (int) $row->user_id, $row->expires_at])->toBe([$this->connection->id(), 7, '2026-12-08 10:10:00']);
});

it('refuses to start without an absolute redirect URL or with an incomplete connection', function () {
    $relative = new Authorization($this->s['clients'], $this->states, $this->s['manager'], new ManagerUrls('/manager/'));
    $broken = fakturoidConnection($this->s, ['account_slug' => 'free-shop'], connect: false);
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', 'free-shop', $broken->status(),
        ['contact_email' => 'not-an-email'] + $broken->config(), $broken->configRevision()));

    expect($relative->start($this->connection->id(), 7))->toBe(['url' => null, 'error' => Authorization::NO_SITE_URL])
        ->and($this->auth->start($broken->id(), 7))->toBe(['url' => null, 'error' => Authorization::CONFIGURATION])
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0);
});

it('refuses to start without the app, for a disabled or an unknown connection', function () {
    $other = fakturoidConnection($this->s, ['account_slug' => 'free-shop'], ['client_id' => FakeFakturoid::CLIENT_ID], connect: false);
    $disabled = fakturoidConnection($this->s, ['account_slug' => 'third-shop'], connect: false);
    $this->s['manager']->disable($disabled->id());

    expect($this->auth->start($other->id(), 7))->toBe(['url' => null, 'error' => Authorization::MISSING_CLIENT])
        ->and($this->auth->start($disabled->id(), 7))->toBe(['url' => null, 'error' => Authorization::DISABLED])
        ->and($this->auth->start('0192a4f0-7c1e-7d3a-9b1e-000000000009', 7))->toBe(['url' => null, 'error' => Authorization::NOT_FOUND])
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0);
});

it('connects on the callback: exchanges the code once, stores the authorization and activates the connection', function () {
    $query = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);

    $result = $this->auth->callback($query, 7);
    $credentials = $this->s['repo']->credentials($this->connection->id());
    $exchange = ($this->exchanges)()[0];

    expect($result)->toBe(['connection_id' => $this->connection->id(), 'outcome' => Authorization::CONNECTED, 'status' => 'active'])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active')
        ->and(($this->exchanges)())->toHaveCount(1)
        ->and($exchange->body)->toMatchArray(['grant_type' => 'authorization_code', 'code' => FakeFakturoid::MASK, 'redirect_uri' => $this->urls->callback()])
        ->and($credentials['refresh_token'])->toStartWith('fake-refresh-')
        ->and($credentials['grant_client'])->toBe(AuthorizationCodeTokens::appKey(FakeFakturoid::CLIENT_ID))
        ->and($credentials)->toHaveKeys(['access_token', 'expires_at']);
});

it('refuses a malformed, unknown, reused or expired state without exchanging anything', function () {
    $query = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);
    $late = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);

    $malformed = $this->auth->callback(['state' => 'short', 'code' => 'x'], 7);
    $unknown = $this->auth->callback(['state' => str_repeat('A', 43), 'code' => 'x'], 7);
    $first = $this->auth->callback($query, 7);
    $reused = $this->auth->callback($query, 7);
    fakturoidTravel($this->fake, OAuthStates::TTL);
    $expired = $this->auth->callback($late, 7);

    expect([$malformed['outcome'], $unknown['outcome']])->toBe([OAuthStates::INVALID, OAuthStates::INVALID])
        ->and($first['outcome'])->toBe(Authorization::CONNECTED)
        ->and($reused)->toBe(['connection_id' => null, 'outcome' => OAuthStates::USED, 'status' => null])
        ->and($expired['outcome'])->toBe(OAuthStates::EXPIRED)
        ->and(($this->exchanges)())->toHaveCount(1);
});

it('refuses a callback in another manager\'s session and burns the state', function (int $user) {
    $query = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);

    $other = $this->auth->callback($query, $user);
    $owner = $this->auth->callback($query, 7);

    expect($other['outcome'])->toBe(Authorization::USER_MISMATCH)
        ->and($owner['outcome'])->toBe(OAuthStates::USED)
        ->and(($this->exchanges)())->toBe([])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
})->with(['another manager' => 8, 'no session' => 0]);

it('changes nothing when the owner declines in Fakturoid', function () {
    $state = ($this->approve)($this->auth->start($this->connection->id(), 7)['url'])['state'];

    $result = $this->auth->callback(['state' => $state, 'error' => 'access_denied'], 7);

    expect($result['outcome'])->toBe(Authorization::ACCESS_DENIED)
        ->and(($this->exchanges)())->toBe([])
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('reports a code Fakturoid refuses (expired after 5 minutes) and changes nothing', function () {
    $query = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);
    fakturoidTravel($this->fake, FakeFakturoid::CODE_TTL);

    $result = $this->auth->callback($query, 7);

    expect($result['outcome'])->toBe(Authorization::CODE_REFUSED)
        ->and($this->s['repo']->credentials($this->connection->id()))->not->toHaveKey('refresh_token')
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('pending_auth');
});

it('reconnects a connection whose authorization was revoked', function () {
    $connected = fakturoidConnection($this->s, ['account_slug' => 'free-shop']);
    $this->fake->revokeGrants();
    $refused = $this->s['manager']->test($connected->id());
    $query = ($this->approve)($this->auth->start($connected->id(), 7)['url']);

    $result = $this->auth->callback($query, 7);

    expect($refused->connection->status())->toBe('needs_reauth')
        ->and($result['status'])->toBe('degraded')
        ->and($this->s['repo']->get($connected->id())->statusReason())->not->toBe('invalid_grant')
        ->and($this->s['repo']->credentials($connected->id())['refresh_token'])->not->toBe(FakeFakturoid::REFRESH_TOKEN);
});

it('keeps the code, the state and the grants out of logs, checks and status reasons', function () {
    $query = ($this->approve)($this->auth->start($this->connection->id(), 7)['url']);
    $this->auth->callback($query, 7);
    $this->auth->callback($query, 7);
    $credentials = $this->s['repo']->credentials($this->connection->id());
    $row = DB::table('afina_connections')->where('id', $this->connection->id())->first();
    // Fakturoid's own journal of the fake legitimately saw the state in the authorize URL; the package's records not.
    $ours = json_encode([$this->s['logger']->records, $row->health, $row->status_reason, $row->config]);
    $everything = json_encode([$ours, $this->fake->toArray()['journal']]);

    expect($this->s['logger']->records)->not->toBe([])
        ->and($everything)->not->toContain($query['code'])
        ->and($ours)->not->toContain($query['state'])
        ->and($everything)->not->toContain($credentials['refresh_token'])
        ->and($everything)->not->toContain($credentials['access_token'])
        ->and($everything)->not->toContain(FakeFakturoid::CLIENT_SECRET);
});

it('serves the module page: connections, Connect buttons with the CSRF field, the redirect URL, escaped', function () {
    $this->s['manager']->update($this->connection->id(), $this->connection->configRevision(), ['label' => '<b>Main</b>'] + $this->connection->config());

    $_SESSION['_token'] = 'csrf-token-of-the-session';
    $page = ($this->controller)()->index(Request::create('/x', 'GET', ['oauth' => 'connected']));
    unset($_SESSION['_token']);
    $viewOnly = ($this->controller)(8, [ManagerGate::VIEW])->index(Request::create('/x'));
    $nobody = ($this->controller)(0, [])->index(Request::create('/x'));

    expect($page->getStatusCode())->toBe(200)
        ->and($page->getContent())->toContain('&lt;b&gt;Main&lt;/b&gt;')
        ->and($page->getContent())->not->toContain('<b>Main</b>')
        ->and($page->getContent())->toContain($this->urls->callback())
        ->and($page->getContent())->toContain('/connections/' . $this->connection->id() . '/connect')
        ->and($page->getContent())->toContain('name="_token" value="csrf-token-of-the-session"')
        ->and($page->getContent())->toContain('Fakturoid granted access')
        ->and($viewOnly->getContent())->not->toContain('/connect"')
        ->and($nobody->getStatusCode())->toBe(403);
});

it('connects through the manager endpoints and lands on the module page with the outcome', function () {
    $connect = ($this->controller)()->connect(Request::create('/x', 'POST'), $this->connection->id());
    $query = ($this->approve)($connect->getTargetUrl());
    $callback = ($this->controller)()->callback(Request::create('/x', 'GET', $query));

    expect(strtok($connect->getTargetUrl(), '?'))->toBe('https://app.fakturoid.cz/api/v3/oauth')
        ->and($callback->getTargetUrl())->toBe($this->urls->module() . '?oauth=connected&connection=' . $this->connection->id())
        ->and($callback->headers->get('Cache-Control'))->toContain('no-store')
        ->and($callback->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($this->s['repo']->get($this->connection->id())->status())->toBe('active');
});

it('needs afina_manage to connect and for the callback', function () {
    $connect = ($this->controller)(8, [ManagerGate::VIEW])->connect(Request::create('/x', 'POST'), $this->connection->id());
    $query = ($this->approve)($this->auth->start($this->connection->id(), 8)['url']);
    $callback = ($this->controller)(8, [ManagerGate::VIEW])->callback(Request::create('/x', 'GET', $query));

    expect($connect->getTargetUrl())->toBe($this->urls->module() . '?oauth=forbidden&connection=' . $this->connection->id())
        ->and($callback->getTargetUrl())->toBe($this->urls->module() . '?oauth=forbidden')
        ->and(($this->exchanges)())->toBe([]);
});
