<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
});

it('declares the §5.2 fields with the secrets write-only', function () {
    $schema = $this->s['manager']->schema('fakturoid');

    expect([$schema->provider, $schema->type, $schema->environments])->toBe(['fakturoid', 'invoicing', ['live', 'test']])
        ->and(array_map(fn ($f) => $f->key, $schema->fields))->toBe(['label', 'account_slug', 'contact_email', 'client_id', 'client_secret', 'vat_payer', 'plan'])
        ->and($schema->secretKeys())->toBe(['client_id', 'client_secret'])
        ->and($schema->requiredSecretKeys())->toBe(['client_id', 'client_secret'])
        ->and($schema->field('vat_payer')->options)->toBe(['auto', 'yes', 'no', 'identified'])
        ->and($schema->field('plan')->options)->toBe(['auto', 'zdarma', 'na_lehko', 'na_kazdy_den', 'na_maximum', 'test'])
        ->and($schema->field('client_id')->help)->toBe('aFinaFakturoid::global.field_client_id_help')
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::get('field_client_id_help'))->toContain('OAuth 2 pro tvůrce aplikací');
});

it('declares Fakturoid\'s OAuth profile: authorization code without PKCE or scopes, HTTP Basic, the User-Agent, no rotation', function () {
    $connection = fakturoidConnection($this->s, connect: false);
    $profile = $this->s['manager']->oauthProfile($connection);

    expect($profile)->toBeInstanceOf(OAuthProfile::class)
        ->and([$profile->authorizeUrl, $profile->tokenUrl, $profile->revokeUrl])->toBe([
            'https://app.fakturoid.cz/api/v3/oauth', 'https://app.fakturoid.cz/api/v3/oauth/token', 'https://app.fakturoid.cz/api/v3/oauth/revoke',
        ])
        ->and([$profile->pkce, $profile->clientAuth, $profile->rotatesRefreshToken, $profile->scopes, $profile->resource, $profile->registration])
        ->toBe([OAuthProfile::PKCE_NONE, OAuthProfile::CLIENT_BASIC, false, [], null, null])
        ->and($profile->headers)->toBe(['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')'])
        ->and($this->fake->calls())->toBe([]);
});

it('declares none of the credential keys the kernel keeps an OAuth grant under', function () {
    $keys = array_map(fn ($f) => $f->key, $this->s['manager']->schema('fakturoid')->fields);

    expect(array_intersect($keys, OAuthCredentials::KEYS))->toBe([])
        ->and(FakturoidConnectionSource::SECRETS)->toBe([OAuthCredentials::DECLARED_CLIENT_ID, OAuthCredentials::DECLARED_CLIENT_SECRET]);
});

it('takes the profile\'s endpoints from the connection\'s base URL, and none for another provider', function () {
    $connection = fakturoidConnection($this->s, environment: 'test', connect: false);
    $settings = new \Elcreator\aFinaFakturoid\Support\Settings(fakturoidPackage(['http' => ['base_url' => 'http://127.0.0.1:8098/api/v3']]));
    $clients = new \Elcreator\aFinaFakturoid\Http\FakturoidClients($this->s['repo'], $this->s['http'], $settings, $this->s['quota'], $this->s['snapshots']);
    $source = new FakturoidConnectionSource(fn () => $clients);
    $other = new \Elcreator\aFina\Connections\Connection('0192a4f0-7c1e-7d3a-9b1e-000000000009', 'books', 'invoicing', 'live', 'x', 'active', [], 1, 1, null, false);

    expect($source->oauthProfile($connection)->tokenUrl)->toBe('http://127.0.0.1:8098/api/v3/oauth/token')
        ->and($source->oauthProfile($other))->toBeNull();
});

it('still answers a profile when the settings make no client, so the card and the form keep working', function () {
    $connection = fakturoidConnection($this->s, connect: false);
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', $connection->accountKey(), $connection->status(),
        ['contact_email' => 'not-an-email'] + $connection->config(), $connection->configRevision()));
    $broken = $this->s['repo']->get($connection->id());
    $profile = $this->s['manager']->oauthProfile($broken);

    expect($profile->tokenUrl)->toBe('https://app.fakturoid.cz/api/v3/oauth/token')
        ->and($profile->headers)->toBe([])
        ->and($this->s['manager']->storedSecretKeys($broken->id()))->toEqualCanonicalizing(['client_id', 'client_secret'])
        ->and($this->s['manager']->test($broken->id())->check->message)->toContain('contact email')
        ->and(fakturoidCatch(fn () => $this->s['clients']->tokens($broken)))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ConfigurationError::class)
        ->and($this->fake->calls())->toBe([]);
});

it('creates an active connection through the kernel ConnectionManager, the secrets encrypted', function () {
    $connection = fakturoidConnection($this->s, ['label' => 'Shop']);
    $row = DB::table('afina_connections')->where('id', $connection->id())->first();

    expect([$connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $connection->status()])
        ->toBe(['fakturoid', 'invoicing', 'live', 'demo-shop', 'active'])
        ->and($this->s['manager']->lastCheck($connection->id()))->toMatchArray(['status' => 'active', 'checked' => true])
        ->and((string) $row->config)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and((string) $row->credentials)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($this->s['connections']->find('demo-shop', 'live')?->id())->toBe($connection->id())
        ->and($this->s['connections']->find('demo-shop', 'test'))->toBeNull();
});

it('refuses a secret passed as a setting', function () {
    $e = fakturoidCatch(fn () => fakturoidConnection($this->s, ['client_secret' => 'x']));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->field)->toBe('config.client_secret')
        ->and(DB::table('afina_connections')->count())->toBe(0);
});

it('stays pending_auth without secrets and names what is missing, without calling Fakturoid', function () {
    $saved = $this->s['manager']->create('fakturoid', '', 'live', 'demo-shop', ['account_slug' => 'demo-shop', 'contact_email' => FAKTUROID_TEST_CONTACT], ['client_id' => FakeFakturoid::CLIENT_ID]);

    expect($saved->connection->status())->toBe('pending_auth')
        ->and($saved->missing)->toBe(['client_secret'])
        ->and($saved->check->checks)->toMatchArray(['client' => false, 'missing' => 'client_secret'])
        ->and($saved->check->message)->toContain('Missing: client_secret')
        ->and($this->fake->calls())->toBe([]);
});

it('validates the settings before anything is stored', function (array $config, string $environment, string $field) {
    $e = fakturoidCatch(fn () => fakturoidConnection($this->s, $config, null, $environment, 'demo-shop'));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->field)->toBe('config.' . $field)
        ->and(DB::table('afina_connections')->count())->toBe(0)
        ->and($this->fake->calls())->toBe([]);
})->with([
    'upper-case slug' => [['account_slug' => 'Demo-Shop'], 'live', 'account_slug'],
    'slug with a space' => [['account_slug' => 'demo shop'], 'live', 'account_slug'],
    'email' => [['contact_email' => 'not-an-email'], 'live', 'contact_email'],
    'test plan on live' => [['plan' => 'test'], 'live', 'plan'],
]);

it('takes the test plan on a test connection', function () {
    expect(fakturoidConnection($this->s, ['plan' => 'test'], null, 'test')->status())->toBe('active')
        ->and($this->s['manager']->lastCheck($this->s['connections']->find('demo-shop', 'test')->id())['checks'])->toMatchArray(['plan' => 'test', 'quota_limit' => 3000]);
});

it('refuses another slug for a stored connection, and an account key that differs from the slug', function () {
    $connection = fakturoidConnection($this->s);
    $e = fakturoidCatch(fn () => $this->s['manager']->update($connection->id(), $this->s['repo']->get($connection->id())->configRevision(), ['account_slug' => 'free-shop', 'contact_email' => FAKTUROID_TEST_CONTACT]));
    // One stored before aFina took the account key from the slug.
    $stored = $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', $connection->type(), 'live', 'shop-two', 'active', ['account_slug' => 'free-shop', 'contact_email' => FAKTUROID_TEST_CONTACT]));
    $this->s['repo']->replaceCredentials($stored->id(), 0, fakturoidSecrets());
    $other = $this->s['manager']->test($stored->id())->connection;

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->field)->toBe('config.account_slug')
        ->and($other->status())->toBe('error')
        ->and($this->s['manager']->lastCheck($other->id())['message'])->toContain('account key');
});

it('takes the account key from the slug and refuses another one', function () {
    $input = ['account_slug' => 'free-shop', 'contact_email' => FAKTUROID_TEST_CONTACT];
    $e = fakturoidCatch(fn () => $this->s['manager']->create('fakturoid', '', 'live', 'shop-two', $input, fakturoidSecrets()));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->field)->toBe('account')
        ->and($this->s['manager']->create('fakturoid', '', 'live', '', $input, fakturoidSecrets())->connection->accountKey())->toBe('free-shop');
})->skip(!property_exists(\Elcreator\aFina\Connections\ConnectionSchema::class, 'accountField'), 'Needs aFina 0.1.72.');

it('reports a wrong slug as an error that points to fakturoid:accounts', function () {
    $connection = fakturoidConnection($this->s, ['account_slug' => 'no-such-shop']);
    $check = $this->s['manager']->lastCheck($connection->id());

    expect($connection->status())->toBe('error')
        ->and($check['message'])->toContain('fakturoid:accounts ' . $connection->id())
        ->and($check['checks'])->toMatchArray(['access' => true, 'account' => false]);
});

it('degrades a connection whose account has no bank account', function () {
    $this->fake->setBankAccounts(FakeFakturoid::ACCOUNT, []);

    $connection = fakturoidConnection($this->s);

    expect($connection->status())->toBe('degraded')
        ->and($this->s['manager']->lastCheck($connection->id())['checks'])->toMatchArray(['bank_account' => false, 'codes' => 'no_bank_account,no_pairing']);
});

it('keeps the free plan active and says what it leaves out', function () {
    $connection = fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::FREE_ACCOUNT]);
    $check = $this->s['manager']->lastCheck($connection->id());

    expect($connection->status())->toBe('active')
        ->and($check['checks'])->toMatchArray(['plan' => 'zdarma', 'webhooks' => false, 'pairing' => false, 'peppol' => false, 'quota_limit' => 1500, 'codes' => 'no_webhooks,no_pairing'])
        ->and($check['message'])->toBe('Connected to the Fakturoid account free-shop. The plan has no webhooks, so changes are read from Fakturoid at intervals. Bank transfers are not paired automatically: match them by hand in Fakturoid.');
});

it('says on the free plan that emails need a paid one once an email setting is on, and stays active', function () {
    $s = fakturoidServices($this->fake, ['proforma' => ['email' => true]]);
    $connection = fakturoidConnection($s, ['account_slug' => FakeFakturoid::FREE_ACCOUNT]);
    $check = $s['manager']->lastCheck($connection->id());

    expect($connection->status())->toBe('active')
        ->and($check['checks'])->toMatchArray(['messages' => false, 'codes' => 'no_webhooks,no_pairing,no_messages'])
        ->and($check['message'])->toEndWith('The plan sends no emails, so documents are not emailed to buyers: that needs a paid Fakturoid plan.');
});

it('activates Na maximum and Na každý den with a paired bank account', function (array $account, string $plan) {
    $this->fake->updateAccount(FakeFakturoid::ACCOUNT, $account);

    $connection = fakturoidConnection($this->s);

    expect($connection->status())->toBe('active')
        ->and($this->s['manager']->lastCheck($connection->id())['checks'])->toMatchArray(['plan' => $plan, 'webhooks' => true, 'pairing' => true, 'codes' => ''])
        ->and($this->s['manager']->lastCheck($connection->id())['message'])->toBe('Connected to the Fakturoid account demo-shop.');
})->with([
    'na maximum' => [['plan' => 'Na maximum', 'api_calls_limit' => 20000], 'na_maximum'],
    'na každý den' => [[], 'na_kazdy_den'],
    'unknown plan string, limit 20000' => [['plan' => 'Business XL', 'api_calls_limit' => 20000], 'na_maximum'],
]);

it('degrades on inventory and the advance scenario only when the settings need them', function () {
    $s = fakturoidServices($this->fake, ['items' => ['mode' => 'sku'], 'proforma' => ['trigger' => 'on_order']]);
    $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['vat_mode' => null]);

    $connection = fakturoidConnection($s);

    expect($s['manager']->lastCheck($connection->id())['checks']['codes'])->toBe('no_inventory,advance_scenario_unset');
});

it('takes the advance scenario from the VAT status unless it is set', function (array $config, array $package, ?string $scenario) {
    $s = fakturoidServices($this->fake, ['proforma' => ['trigger' => 'on_order']] + $package);

    $connection = fakturoidConnection($s, $config);
    $checks = $s['manager']->lastCheck($connection->id())['checks'];

    expect($checks['advance_scenario'])->toBe($scenario)
        ->and($checks['codes'])->not->toContain('advance_scenario_unset');
})->with([
    'VAT payer' => [['vat_payer' => 'yes'], [], 'tax_document'],
    'not a VAT payer' => [['vat_payer' => 'no'], [], 'final_on_payment'],
    'set by the accountant' => [['vat_payer' => 'yes'], ['advance' => ['scenario' => 'manual']], 'manual'],
]);

it('reports an unknown advance scenario, where the scenario came from, and on_order without the payment method on orders', function () {
    $invalid = fakturoidServices($this->fake, ['advance' => ['scenario' => 'deposit']]);
    $checks = $invalid['manager']->lastCheck(fakturoidConnection($invalid)->id())['checks'];

    expect($checks['codes'])->toBe('advance_scenario_invalid')
        ->and($checks['advance_scenario'])->toBeNull()
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('code_advance_scenario_invalid'))->toBeTrue();

    \Elcreator\aFinaFakturoid\Proforma\ProformaTrigger::$supportOverride = false;

    try {
        $s = fakturoidServices($this->fake, ['proforma' => ['trigger' => 'on_order']]);
        $checks = $s['manager']->lastCheck(fakturoidConnection($s, ['account_slug' => FakeFakturoid::FREE_ACCOUNT, 'vat_payer' => 'yes'])->id())['checks'];
    } finally {
        \Elcreator\aFinaFakturoid\Proforma\ProformaTrigger::$supportOverride = null;
    }

    // The free plan adds its own codes.
    expect(explode(',', $checks['codes']))->toContain('payment_method_unknown')
        ->and($checks['advance_scenario_source'])->toBe('vat_status')
        ->and($checks['proforma_trigger'])->toBe('manual')
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('code_payment_method_unknown'))->toBeTrue();
});

it('has no advance scenario by default for a VAT payer outside Czechia', function () {
    $this->fake->updateAccount(FakeFakturoid::SK_ACCOUNT, ['vat_mode' => 'vat_payer']);
    $s = fakturoidServices($this->fake, ['proforma' => ['trigger' => 'on_order']]);

    $checks = $s['manager']->lastCheck(fakturoidConnection($s, ['account_slug' => FakeFakturoid::SK_ACCOUNT])->id())['checks'];

    expect($checks['advance_scenario'])->toBeNull()
        ->and($checks['codes'])->toContain('advance_scenario_unset');
});

it('reads overrides of one connection over the package settings', function () {
    $connection = fakturoidConnection($this->s);
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', 'live', 'demo-shop', $connection->status(),
        $connection->config() + ['overrides' => ['items' => ['require_inventory' => true]]], $connection->configRevision()));

    $saved = $this->s['manager']->test($connection->id());

    expect($saved->check->checks['codes'])->toBe('no_inventory');
});

it('flags a quota used to 80 % as quota_low', function () {
    $this->fake->setApiCallsUsed(FakeFakturoid::ACCOUNT, 2400);

    $connection = fakturoidConnection($this->s);

    expect($connection->status())->toBe('degraded')
        ->and($this->s['manager']->lastCheck($connection->id())['checks'])->toMatchArray(['codes' => 'quota_low', 'quota_limit' => 3000]);
});

it('degrades a blocked account and moves no further', function () {
    $connection = fakturoidConnection($this->s);
    $this->fake->inject(Fault::accountBlocked(), 'GET', 'accounts/*/account.json');

    $saved = $this->s['manager']->test($connection->id());

    expect($saved->connection->status())->toBe('degraded')
        ->and($saved->check->checks['codes'])->toBe('account_blocked');
});

it('degrades the connection on a 402 of a business call, and the next good check lifts it', function () {
    $connection = fakturoidConnection($this->s);
    $this->fake->inject(Fault::accountBlocked(), 'GET', 'accounts/*/invoices.json');

    fakturoidCatch(fn () => $this->s['clients']->forConnection($connection)->get('invoices.json'));
    $blocked = $this->s['repo']->get($connection->id());
    $saved = $this->s['manager']->test($connection->id());

    expect([$blocked->status(), $blocked->statusReason()])->toBe(['degraded', 'account_blocked'])
        ->and($saved->connection->status())->toBe('active');
});

it('keeps the connection usable as degraded when Fakturoid does not answer', function () {
    $connection = fakturoidConnection($this->s);
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/account.json');

    $saved = $this->s['manager']->test($connection->id());

    expect($saved->connection->status())->toBe('degraded')
        ->and($saved->check->message)->toContain('Fakturoid did not answer');
});

it('does not call Fakturoid for a disabled connection and keeps it disabled', function () {
    $connection = fakturoidConnection($this->s);
    $this->s['manager']->disable($connection->id());
    $this->fake->clearJournal();

    $saved = $this->s['manager']->test($connection->id());

    expect($saved->connection->status())->toBe('disabled')
        ->and($saved->check->checked)->toBeFalse()
        ->and($this->fake->calls())->toBe([]);
});

it('stores the account snapshot as an undeclared setting without names, company ids or bank numbers', function () {
    $connection = fakturoidConnection($this->s);
    $stored = AccountSnapshots::stored($this->s['repo']->get($connection->id()));
    $view = $this->s['snapshots']->view($this->s['repo']->get($connection->id()));

    expect($stored)->toBe([
        'plan' => 'Na každý den', 'api_calls_limit' => 3000, 'vat_mode' => 'vat_payer', 'currency' => 'CZK', 'country' => 'CZ',
        'vat_price_mode' => 'without_vat', 'invoice_language' => 'cz', 'invoice_proforma' => true, 'send_thank_you_email' => false,
        'bank_accounts' => [
            ['id' => 501, 'currency' => 'CZK', 'pairing' => true, 'default' => true],
            ['id' => 502, 'currency' => 'EUR', 'pairing' => false, 'default' => false],
        ],
        'number_formats' => [['id' => 601, 'format' => '#yyyy#-#dddd#', 'default' => true]],
    ])
        ->and($view)->toMatchArray(['api_calls_used' => 4, 'synced_at' => '2026-12-08T10:00:00Z'])
        ->and(json_encode($stored))->not->toContain('12345679')->not->toContain('Demo Shop')->not->toContain('CZ0001')->not->toContain('example.test')
        ->and(AccountSnapshots::plan($this->s['repo']->get($connection->id())))->toBe('na_kazdy_den')
        ->and(AccountSnapshots::vatPayer($this->s['repo']->get($connection->id())))->toBeTrue();
});

it('lets vat_payer and plan override what the account says', function () {
    $connection = fakturoidConnection($this->s, ['vat_payer' => 'no', 'plan' => 'na_maximum']);
    $current = $this->s['repo']->get($connection->id());

    expect(AccountSnapshots::vatPayer($current))->toBeFalse()
        ->and(AccountSnapshots::plan($current))->toBe('na_maximum')
        ->and($this->s['quota']->limit($current))->toBe(3000);
});

it('keeps the snapshot through an owner save and writes it again only when it changed', function () {
    $connection = $this->s['repo']->get(fakturoidConnection($this->s)->id());
    $revision = $connection->configRevision();

    $this->s['manager']->test($connection->id());
    $unchanged = $this->s['repo']->get($connection->id());
    $this->s['manager']->update($connection->id(), $unchanged->configRevision(), ['label' => 'Renamed', 'account_slug' => 'demo-shop', 'contact_email' => FAKTUROID_TEST_CONTACT]);
    $saved = $this->s['repo']->get($connection->id());

    expect($unchanged->configRevision())->toBe($revision)
        ->and($saved->config()['label'])->toBe('Renamed')
        ->and(AccountSnapshots::stored($saved))->toBe(AccountSnapshots::stored($connection));

    $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['plan' => 'Na maximum', 'api_calls_limit' => 20000]);
    $this->s['manager']->test($connection->id());
    $changed = $this->s['repo']->get($connection->id());

    expect($changed->configRevision())->toBe($saved->configRevision() + 1)
        ->and(AccountSnapshots::stored($changed)['plan'])->toBe('Na maximum');
});

it('keeps the snapshot and the authorization through afina:connections:sync', function () {
    $env = ['FK_ID' => FakeFakturoid::CLIENT_ID, 'FK_SECRET' => FakeFakturoid::CLIENT_SECRET];
    $sync = new ConnectionConfigSync($this->s['repo'], $this->s['manager'], fn (string $name) => $env[$name] ?? null);
    $entry = ['key' => 'fakturoid-main', 'provider' => 'fakturoid', 'environment' => 'live', 'account_key' => 'demo-shop',
        'config' => ['account_slug' => 'demo-shop', 'contact_email' => FAKTUROID_TEST_CONTACT, 'label' => 'Main'],
        'credentials_env' => ['client_id' => 'FK_ID', 'client_secret' => 'FK_SECRET']];

    $first = $sync->sync([$entry]);
    $pending = $this->s['repo']->getByConfigKey('fakturoid-main');
    fakturoidGrant($this->s, $pending);
    $connection = $this->s['manager']->test($pending->id())->connection;
    $credentials = $this->s['repo']->credentials($connection->id());
    $entry['config']['label'] = 'Main shop';
    $second = $sync->sync([$entry]);
    $after = $this->s['repo']->get($connection->id());
    $kept = $this->s['repo']->credentials($connection->id());

    expect($first['created'])->toBe(['fakturoid-main'])
        ->and($pending->status())->toBe('pending_auth')
        ->and($connection->status())->toBe('active')
        ->and($connection->managedBy())->toBe('config')
        ->and(AccountSnapshots::stored($connection))->not->toBeNull()
        ->and($credentials)->toHaveKeys(['refresh_token', 'grant_client', 'access_token', 'expires_at'])
        ->and($second['updated'])->toBe(['fakturoid-main'])
        ->and($after->config()['label'])->toBe('Main shop')
        ->and(AccountSnapshots::stored($after))->toBe(AccountSnapshots::stored($connection))
        ->and([$kept['refresh_token'], $kept['access_token'], $kept['expires_at']])->toBe([$credentials['refresh_token'], $credentials['access_token'], $credentials['expires_at']])
        ->and($sync->sync([$entry])['unchanged'])->toBe(['fakturoid-main']);
});

it('counts proformas as enabled only when they are issued automatically or for payment methods', function (array $proforma, bool $enabled) {
    expect(FakturoidConnectionSource::proformasEnabled(['proforma' => $proforma]))->toBe($enabled);
})->with([
    'default manual' => [['trigger' => 'manual', 'methods' => []], false],
    'on order' => [['trigger' => 'on_order', 'methods' => []], true],
    'methods' => [['trigger' => 'manual', 'methods' => ['bank_transfer']], true],
    'off with methods' => [['trigger' => 'off', 'methods' => ['bank_transfer']], false],
]);

it('has no delete blockers of its own', function () {
    expect((new FakturoidConnectionSource(fn () => $this->s['clients']))->deleteBlockers(fakturoidConnection($this->s)))->toBe([]);
});

it('reports vs_check_unavailable while order-mode variable symbols wait for a verified search, and not for Fakturoid\'s', function () {
    $id = fakturoidConnection(fakturoidServices($this->fake), ['vat_payer' => 'no'])->id();
    $codes = fn (array $proforma): array => explode(',', (string) fakturoidServices($this->fake, ['proforma' => $proforma])['manager']->test($id)->check->checks['codes']);

    expect($codes(['variable_symbol' => 'order']))->toContain('vs_check_unavailable')
        ->and($codes(['variable_symbol' => 'order', 'vs_search_verified' => true]))->not->toContain('vs_check_unavailable')
        ->and($codes(['variable_symbol' => 'fakturoid']))->not->toContain('vs_check_unavailable')
        ->and($codes(['variable_symbol' => 'order', 'trigger' => 'off']))->not->toContain('vs_check_unavailable')
        ->and(\Elcreator\aFinaFakturoid\Support\Lang::has('code_vs_check_unavailable'))->toBeTrue();
});

it('takes the VAT status from the account, or from the connection setting', function (string $setting, ?string $mode, ?bool $payer) {
    $connection = fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT, 'vat_payer' => $setting]);

    expect(Elcreator\aFinaFakturoid\Account\AccountSnapshots::vatMode($connection))->toBe($mode)
        ->and(Elcreator\aFinaFakturoid\Account\AccountSnapshots::vatPayer($connection))->toBe($payer);
})->with([['auto', 'identified_person', false], ['identified', 'identified_person', false], ['no', 'non_vat_payer', false], ['yes', 'vat_payer', true]]);
