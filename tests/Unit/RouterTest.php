<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->router = function (array $rules = []): Router {
        $this->s = fakturoidServices($this->fake, ['routing' => ['rules' => $rules]]);

        return new Router($this->s['connections'], new ExternalReferenceRepository(), $this->s['settings']);
    };
    $this->s = fakturoidServices($this->fake);
    $this->connect = fn (string $slug, string $env = 'live') => fakturoidConnection($this->s, ['account_slug' => $slug], null, $env);
});

it('routes to the only connection of the environment without rules', function () {
    $cz = ($this->connect)('demo-shop');
    $calls = count($this->fake->calls());

    $decision = ($this->router)()->route(fakturoidOrder());

    expect($decision->connectionId)->toBe($cz->id())
        ->and($decision->rule)->toBe('single')
        ->and($decision->pinned)->toBeFalse()
        ->and($decision->isFor($cz))->toBeTrue()
        ->and($this->fake->calls())->toHaveCount($calls)
        ->and(DB::table('afina_external_refs')->count())->toBe(0);
});

it('applies the first matching rule on currency, language, domain or billing country', function (array $match, array $order, string $expected) {
    $cz = ($this->connect)('demo-shop');
    $sk = ($this->connect)('sk-shop');
    $router = ($this->router)([
        ['match' => $match, 'connection' => 'sk-shop'],
        ['match' => [], 'connection' => $cz->id()],
    ]);

    $decision = $router->route(fakturoidOrder($order));

    expect($decision->connectionId)->toBe($expected === 'sk' ? $sk->id() : $cz->id())
        ->and($decision->rule)->toBe($expected === 'sk' ? 'rule:0' : 'rule:1');
})->with([
    'currency' => [['currency' => 'EUR'], ['currency' => 'EUR'], 'sk'],
    'currency, case and list' => [['currency' => ['usd', 'eur']], ['currency' => 'EUR'], 'sk'],
    'language' => [['lang' => 'sk'], ['lang' => 'SK'], 'sk'],
    'domain' => [['domain' => 'sk.example.test'], ['domain' => 'sk.example.test'], 'sk'],
    'billing country' => [['country' => 'SK'], ['billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Bratislava'])], 'sk'],
    'all of them must match' => [['currency' => 'EUR', 'country' => 'SK'], ['currency' => 'EUR'], 'cz'],
    'a field the order lacks' => [['lang' => 'sk'], [], 'cz'],
]);

it('parks the order when the matching rule names a connection that cannot take it, never trying the next rule', function () {
    $cz = ($this->connect)('demo-shop');
    $sk = ($this->connect)('sk-shop');
    $this->s['repo']->transitionStatus($sk->id(), 'paused', 'owner');
    $router = ($this->router)([
        ['match' => ['currency' => 'EUR'], 'connection' => 'sk-shop'],
        ['match' => [], 'connection' => $cz->id()],
    ]);

    $error = fakturoidCatch(fn () => $router->route(fakturoidOrder(['currency' => 'EUR'])));
    $outcome = (new OutcomeMapper())->map($error);

    expect($error)->toBeInstanceOf(WaitingFor::class)
        ->and($error->errorCode)->toBe('ROUTING_NO_CONNECTION')
        ->and($error->getMessage())->toContain('sk-shop')->toContain('paused')
        ->and($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('ROUTING_NO_CONNECTION')
        ->and($outcome->wakeOn)->toBe([])
        ->and($outcome->remedy)->toBe('aFinaFakturoid::global.remedy_routing_no_connection');
});

it('parks when a rule names no connection of the environment', function () {
    ($this->connect)('demo-shop');

    $error = fakturoidCatch(fn () => ($this->router)([['match' => ['currency' => 'CZK'], 'connection' => 'typo-shop']])->route(fakturoidOrder()));

    expect($error)->toBeInstanceOf(WaitingFor::class)->and($error->getMessage())->toContain('typo-shop');
});

it('parks every order while a routing rule is malformed, instead of dropping a field and matching more orders', function (mixed $rule, string $mentions) {
    ($this->connect)('demo-shop');
    ($this->connect)('sk-shop');

    $error = fakturoidCatch(fn () => ($this->router)([$rule, ['match' => [], 'connection' => 'demo-shop']])->route(fakturoidOrder(['currency' => 'CZK'])));
    $outcome = (new OutcomeMapper())->map($error);

    expect($error)->toBeInstanceOf(WaitingFor::class)
        ->and($error->errorCode)->toBe('ROUTING_RULES_INVALID')
        ->and($error->getMessage())->toContain('rule 0')->toContain($mentions)
        ->and($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->remedy)->toBe('aFinaFakturoid::global.remedy_routing_rules_invalid');
})->with([
    'misspelled field' => [['match' => ['curency' => 'EUR'], 'connection' => 'sk-shop'], 'curency'],
    'known and misspelled field' => [['match' => ['currency' => 'CZK', 'contry' => 'SK'], 'connection' => 'sk-shop'], 'contry'],
    'no connection' => [['match' => ['currency' => 'EUR']], 'connection'],
    'match not a list of fields' => [['match' => 'EUR', 'connection' => 'sk-shop'], 'match'],
    'value not text' => [['match' => ['currency' => [['EUR']]], 'connection' => 'sk-shop'], 'currency'],
    'not a rule' => ['sk-shop', 'rule'],
]);

it('parks when no connection is left, and when the only one cannot take orders', function () {
    $none = fakturoidCatch(fn () => ($this->router)()->route(fakturoidOrder()));
    $cz = ($this->connect)('demo-shop');
    $this->s['repo']->transitionStatus($cz->id(), 'needs_reauth', 'access_refused');
    $broken = fakturoidCatch(fn () => ($this->router)()->route(fakturoidOrder()));

    expect($none)->toBeInstanceOf(WaitingFor::class)
        ->and($none->errorCode)->toBe('ROUTING_NO_CONNECTION')
        ->and($broken)->toBeInstanceOf(WaitingFor::class)
        ->and($broken->getMessage())->toContain('needs_reauth');
});

it('refuses two candidates without a rule as ROUTING_AMBIGUOUS, a permanent failure with a remedy', function () {
    ($this->connect)('demo-shop');
    ($this->connect)('sk-shop');

    $error = fakturoidCatch(fn () => ($this->router)()->route(fakturoidOrder()));
    $outcome = (new OutcomeMapper())->map($error);

    expect($error)->toBeInstanceOf(OrderRefused::class)
        ->and($error->errorCode)->toBe('ROUTING_AMBIGUOUS')
        ->and($error->getMessage())->toContain('demo-shop')->toContain('sk-shop')
        ->and($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->remedy)->toBe('aFinaFakturoid::global.remedy_routing_ambiguous');
});

it('falls back to the one connection no rule targets when no rule matches', function () {
    $cz = ($this->connect)('demo-shop');
    ($this->connect)('sk-shop');

    $decision = ($this->router)([['match' => ['currency' => 'EUR'], 'connection' => 'sk-shop']])->route(fakturoidOrder(['currency' => 'CZK']));

    expect($decision->connectionId)->toBe($cz->id())->and($decision->rule)->toBe('fallback');
});

it('never looks at another environment and leaves disabled connections out', function () {
    $live = ($this->connect)('demo-shop');
    $test = ($this->connect)('demo-shop', 'test');
    $sk = ($this->connect)('sk-shop');
    $this->s['manager']->disable($sk->id(), null, 'not used');

    $liveDecision = ($this->router)()->route(fakturoidOrder());
    $testDecision = ($this->router)()->route(fakturoidOrder(['environment' => 'test']));

    expect($liveDecision->connectionId)->toBe($live->id())
        ->and($testDecision->connectionId)->toBe($test->id())
        ->and($testDecision->isFor($live))->toBeFalse();
});

it('keeps a pinned decision whatever the rules say later, and pinning twice keeps the first', function () {
    $cz = ($this->connect)('demo-shop');
    $sk = ($this->connect)('sk-shop');
    $order = fakturoidOrder(['currency' => 'EUR']);
    $router = ($this->router)([['match' => ['currency' => 'EUR'], 'connection' => 'demo-shop']]);
    $pinned = $router->pin($order, $router->route($order));

    $later = ($this->router)([['match' => ['currency' => 'EUR'], 'connection' => 'sk-shop']]);
    $again = $later->pin($order, $later->route($order));

    expect($pinned->connectionId)->toBe($cz->id())
        ->and($later->route($order)->connectionId)->toBe($cz->id())
        ->and($later->route($order)->pinned)->toBeTrue()
        ->and($later->route($order)->rule)->toBe('rule:0')
        ->and($again->connectionId)->toBe($cz->id())
        ->and($later->route(fakturoidOrder(['currency' => 'EUR', 'localId' => '1002']))->connectionId)->toBe($sk->id());
});
