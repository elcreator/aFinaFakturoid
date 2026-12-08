<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaFakturoid\Console\MappingsCheckCommand;
use Elcreator\aFinaFakturoid\Console\MappingsExportCommand;
use Elcreator\aFinaFakturoid\Console\MappingsImportCommand;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappingValidator;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidServices($this->fake);
    $this->validator = new FakturoidMappingValidator($this->s['clients']);
    $this->transfer = new MappingTransfer(new MappingRepository(), $this->validator, 2);
    $this->cz = fakturoidConnection($this->s);
    $this->sk = fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT]);
    $this->rules = fn ($connection) => $this->validator->domains($connection);
    $this->file = function (array $data): string {
        $path = fakturoidTempDir('mappings') . '/export.json';
        file_put_contents($path, json_encode($data));

        return $path;
    };
});

// ---- Local rules ---------------------------------------------------------------------------------------------

it('accepts the keys and values of each domain and normalizes them', function (string $domain, string $key, array $value, ?array $normalized) {
    $check = ($this->rules)($this->cz)->check($domain, $key, $value);

    expect($check->ok)->toBeTrue()
        ->and($check->normalized ? $check->value : null)->toBe($normalized);
})->with([
    'vat rate by rate' => ['fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21'], null],
    'vat rate as a number' => ['fakturoid.vat_rate', 'code:standard', ['vat_rate' => 12], ['vat_rate' => '12']],
    'vat rate with zeros' => ['fakturoid.vat_rate', 'shipping', ['vat_rate' => '21.00'], ['vat_rate' => '21']],
    'vat rate wildcard' => ['fakturoid.vat_rate', '*', ['vat_rate' => '0'], null],
    'item' => ['fakturoid.item', 'sku:FLT-100 BLUE', ['inventory_item_id' => '701'], ['inventory_item_id' => 701]],
    'payment by code' => ['fakturoid.payment_method', 'bank-transfer', ['payment_method' => 'bank'], null],
    'payment by kind' => ['fakturoid.payment_method', 'kind:cash_on_delivery', ['payment_method' => 'cod'], null],
    'custom payment' => ['fakturoid.payment_method', '*', ['payment_method' => 'custom', 'custom_payment_method' => 'Voucher'], null],
    'number format' => ['fakturoid.number_format', 'currency:EUR', ['number_format_id' => 601], null],
    'bank account' => ['fakturoid.bank_account', '*', ['bank_account_id' => 501], null],
    'language' => ['fakturoid.language', 'sk', ['language' => 'sk'], null],
    'tax scenario' => ['fakturoid.tax_scenario', 'country:DE', ['oss' => 'goods', 'transferred_tax_liability' => false], null],
    'reverse charge' => ['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true, 'supply_code' => '3'], null],
]);

it('refuses bad domains, keys and values with a translated message', function (string $domain, string $key, mixed $value, string $messageKey) {
    $check = ($this->rules)($this->cz)->check($domain, $key, $value);

    expect($check->ok)->toBeFalse()
        ->and($check->messageKey)->toBe('aFinaFakturoid::global.' . $messageKey)
        ->and($check->message)->not->toBe('')->not->toStartWith('aFinaFakturoid::');
})->with([
    'unknown domain' => ['fakturoid.nothing', '*', [], 'mapping_domain_unknown'],
    'vat key' => ['fakturoid.vat_rate', 'rate:abc', ['vat_rate' => '21'], 'mapping_key_invalid'],
    'payment kind' => ['fakturoid.payment_method', 'kind:barter', ['payment_method' => 'cash'], 'mapping_key_invalid'],
    'number format key' => ['fakturoid.number_format', 'credit_note', ['number_format_id' => 1], 'mapping_key_invalid'],
    'list value' => ['fakturoid.vat_rate', '*', ['21'], 'mapping_value_object'],
    'scalar value' => ['fakturoid.language', '*', 'cz', 'mapping_value_object'],
    'extra key' => ['fakturoid.vat_rate', '*', ['vat_rate' => '21', 'note' => 'x'], 'mapping_value_keys'],
    'rate over 100' => ['fakturoid.vat_rate', '*', ['vat_rate' => '121'], 'mapping_vat_rate_number'],
    'rate of another country' => ['fakturoid.vat_rate', 'rate:23', ['vat_rate' => '23'], 'mapping_vat_rate_not_allowed'],
    'zero id' => ['fakturoid.item', 'sku:A', ['inventory_item_id' => 0], 'mapping_id_positive'],
    'payment method' => ['fakturoid.payment_method', '*', ['payment_method' => 'barter'], 'mapping_payment_method'],
    'custom without name' => ['fakturoid.payment_method', '*', ['payment_method' => 'custom'], 'mapping_custom_payment_method'],
    'name without custom' => ['fakturoid.payment_method', '*', ['payment_method' => 'bank', 'custom_payment_method' => 'x'], 'mapping_custom_payment_method_only'],
    'language' => ['fakturoid.language', '*', ['language' => 'xx'], 'mapping_language'],
    'scenario without bool' => ['fakturoid.tax_scenario', '*', ['oss' => 'goods', 'transferred_tax_liability' => 'no'], 'mapping_tax_scenario'],
    'supply code' => ['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true, 'supply_code' => '§ 92a'], 'mapping_supply_code'],
    'oss and reverse charge' => ['fakturoid.tax_scenario', 'country:DE', ['oss' => 'goods', 'transferred_tax_liability' => true], 'mapping_tax_scenario_both'],
    'destination key without its rates' => ['fakturoid.vat_rate', 'country:DE:rate:21', ['vat_rate' => '19'], 'mapping_vat_rate_not_allowed'],
    'destination prefix of a lower-case country' => ['fakturoid.vat_rate', 'country:de:*', ['vat_rate' => '19'], 'mapping_key_invalid'],
]);

it('checks a destination VAT rate key (OSS) against the rates of that country, not the account\'s', function () {
    $rules = new MappingDomains(['CZ' => ['0', '10', '12', '21'], 'DE' => ['0', '7', '19']], 'CZ');

    expect($rules->check('fakturoid.vat_rate', 'country:DE:rate:21', ['vat_rate' => '19'])->ok)->toBeTrue()
        ->and($rules->check('fakturoid.vat_rate', 'country:DE:code:reduced', ['vat_rate' => '7'])->ok)->toBeTrue()
        ->and($rules->check('fakturoid.vat_rate', 'country:DE:shipping', ['vat_rate' => '19'])->ok)->toBeTrue()
        ->and($rules->check('fakturoid.vat_rate', 'country:DE:*', ['vat_rate' => '21'])->replace)->toMatchArray(['country' => 'DE', 'rates' => '0, 7, 19'])
        ->and($rules->check('fakturoid.vat_rate', 'rate:19', ['vat_rate' => '19'])->replace)->toMatchArray(['country' => 'CZ'])
        ->and($rules->allowedRates('AT'))->toBe([])
        ->and(MappingDomains::destination('country:DE:rate:21'))->toBe('DE')
        ->and(MappingDomains::destination('rate:21'))->toBeNull();
});

it('checks VAT rates against the account country: Slovak rates on a Slovak account, Czech ones refused there', function () {
    $sk = ($this->rules)($this->sk);
    $cz = ($this->rules)($this->cz);

    expect($sk->check('fakturoid.vat_rate', 'rate:23', ['vat_rate' => '23'])->ok)->toBeTrue()
        ->and($sk->check('fakturoid.vat_rate', 'rate:5', ['vat_rate' => '5'])->ok)->toBeTrue()
        ->and($sk->check('fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21'])->replace)->toMatchArray(['country' => 'SK', 'rates' => '0, 5, 19, 23'])
        ->and($cz->check('fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21'])->ok)->toBeTrue()
        ->and((new MappingDomains(['CZ' => ['21'], 'SK' => ['23']]))->allowedRates())->toBe(['21', '23']);
});

// ---- Checks against the account -------------------------------------------------------------------------------

it('checks number formats, bank accounts and inventory items against the account', function () {
    $czLookups = $this->validator->lookups($this->cz);
    $skLookups = $this->validator->lookups($this->sk);
    $check = fn ($c, $l, string $domain, string $key, array $value) => $this->validator->check($c, $domain, $key, $value, $l);

    expect($check($this->cz, $czLookups, 'fakturoid.number_format', 'invoice', ['number_format_id' => 601])->ok)->toBeTrue()
        ->and($check($this->cz, $czLookups, 'fakturoid.number_format', 'invoice', ['number_format_id' => 999])->messageKey)->toEndWith('mapping_number_format_unknown')
        ->and($check($this->cz, $czLookups, 'fakturoid.bank_account', 'currency:EUR', ['bank_account_id' => 502])->ok)->toBeTrue()
        ->and($check($this->cz, $czLookups, 'fakturoid.bank_account', 'currency:EUR', ['bank_account_id' => 501])->replace)->toMatchArray(['currency' => 'CZK', 'expected' => 'EUR'])
        ->and($check($this->cz, $czLookups, 'fakturoid.bank_account', '*', ['bank_account_id' => 7])->messageKey)->toEndWith('mapping_bank_account_unknown')
        ->and($check($this->sk, $skLookups, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 701])->ok)->toBeTrue()
        ->and($check($this->sk, $skLookups, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 799])->messageKey)->toEndWith('mapping_item_unknown')
        ->and($check($this->cz, $czLookups, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 701])->messageKey)->toEndWith('mapping_item_plan')
        ->and($this->fake->calls('GET', 'accounts/demo-shop/number_formats/invoices.json'))->toHaveCount(2);
});

it('answers the kernel contract for a mapping value check', function () {
    $check = $this->validator->validateMapping($this->sk, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 702]);

    expect($check->ok)->toBeTrue();
});

// ---- Use -------------------------------------------------------------------------------------------------------

it('picks the payment method by method code, then kind, then wildcard, then the kind default', function () {
    $mappings = new FakturoidMappings(new MappingRepository(), $this->s['settings']);
    $order = fn (?PaymentMethod $m) => fakturoidOrder(['paymentMethod' => $m]);

    $byDefault = $mappings->paymentMethod($this->cz, $order(new PaymentMethod('wire', PaymentMethod::BANK_TRANSFER)));
    $none = $mappings->paymentMethod($this->cz, $order(new PaymentMethod('wallet-x', PaymentMethod::WALLET)));
    $noMethod = $mappings->paymentMethod($this->cz, $order(null));
    fakturoidMapping($this->cz, 'fakturoid.payment_method', '*', ['payment_method' => 'custom', 'custom_payment_method' => 'Other']);
    fakturoidMapping($this->cz, 'fakturoid.payment_method', 'kind:card', ['payment_method' => 'card']);
    fakturoidMapping($this->cz, 'fakturoid.payment_method', 'paypal-checkout', ['payment_method' => 'paypal']);

    expect($byDefault)->toBe(['payment_method' => 'bank'])
        ->and($none)->toBeNull()
        ->and($noMethod)->toBeNull()
        ->and($mappings->paymentMethod($this->cz, $order(new PaymentMethod('paypal-checkout', PaymentMethod::WALLET))))->toBe(['payment_method' => 'paypal'])
        ->and($mappings->paymentMethod($this->cz, $order(new PaymentMethod('stripe-card', PaymentMethod::CARD))))->toBe(['payment_method' => 'card'])
        ->and($mappings->paymentMethod($this->cz, $order(new PaymentMethod('wire', PaymentMethod::BANK_TRANSFER))))->toBe(['payment_method' => 'custom', 'custom_payment_method' => 'Other'])
        ->and($mappings->paymentMethod($this->cz, $order(null)))->toBe(['payment_method' => 'custom', 'custom_payment_method' => 'Other'])
        // The capture's method code comes first; a code that is no valid key is ignored.
        ->and($mappings->paymentMethod($this->cz, $order(new PaymentMethod('stripe-card', PaymentMethod::CARD)), 'paypal-checkout'))->toBe(['payment_method' => 'paypal'])
        ->and($mappings->paymentMethod($this->cz, $order(new PaymentMethod('stripe-card', PaymentMethod::CARD)), 'kind:wallet'))->toBe(['payment_method' => 'card']);
});

it('prefers a mapping of the order source over the connection-wide one, key by key, then the wildcard, then the default', function () {
    $mappings = new FakturoidMappings(new MappingRepository(), $this->s['settings']);
    $put = fn (string $domain, string $key, array $value, string $source = '') => (new MappingRepository())->put(
        new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $this->cz->id(), 'live', $source));
    $card = fn (string $source) => fakturoidOrder(['source' => $source, 'paymentMethod' => new PaymentMethod('stripe-card', PaymentMethod::CARD)]);

    $put('fakturoid.language', 'sk', ['language' => 'sk']);
    $put('fakturoid.language', 'sk', ['language' => 'en'], 'b2b');
    $put('fakturoid.language', '*', ['language' => 'de'], 'b2b');
    $put('fakturoid.payment_method', 'stripe-card', ['payment_method' => 'paypal'], 'b2b');
    $put('fakturoid.payment_method', 'kind:card', ['payment_method' => 'bank']);
    $put('fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 702], 'b2b');

    expect($mappings->language($this->cz, 'sk', 'b2b'))->toBe('en')
        ->and($mappings->language($this->cz, 'sk', 'shop'))->toBe('sk')
        ->and($mappings->language($this->cz, 'sk'))->toBe('sk')
        ->and($mappings->language($this->cz, 'pl', 'b2b'))->toBe('de')
        ->and($mappings->language($this->cz, 'pl', 'shop'))->toBeNull()
        ->and($mappings->paymentMethod($this->cz, $card('b2b')))->toBe(['payment_method' => 'paypal'])
        ->and($mappings->paymentMethod($this->cz, $card('shop')))->toBe(['payment_method' => 'bank'])
        ->and($mappings->inventoryItemId($this->cz, 'FLT-100', 'b2b'))->toBe(702)
        ->and($mappings->inventoryItemId($this->cz, 'FLT-100', 'shop'))->toBeNull();
});

it('refuses a broken stored value on use as MAPPING_INVALID naming the key', function () {
    fakturoidMapping($this->cz, 'fakturoid.language', '*', ['language' => 'klingon']);

    $error = fakturoidCatch(fn () => (new FakturoidMappings(new MappingRepository(), $this->s['settings']))->language($this->cz, 'cs'));

    expect($error)->toBeInstanceOf(OrderRefused::class)
        ->and($error->errorCode)->toBe('MAPPING_INVALID')
        ->and($error->getMessage())->toContain('fakturoid.language:*');
});

// ---- Export, import and check ------------------------------------------------------------------------------------

it('exports every mapping across pages and imports them into another connection unchanged', function () {
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21']);
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'shipping', ['vat_rate' => '21']);
    fakturoidMapping($this->cz, 'fakturoid.language', 'sk', ['language' => 'sk']);
    fakturoidMapping($this->cz, 'fakturoid.payment_method', 'kind:card', ['payment_method' => 'card']);
    fakturoidMapping($this->cz, 'other.domain', 'x', ['y' => 1]);
    $test = fakturoidConnection($this->s, [], null, 'test');

    $export = $this->transfer->export($this->cz);
    $plan = $this->transfer->plan($test, json_decode(json_encode($export), true), null);
    $written = $this->transfer->apply($test, $plan, 'console');

    expect($export['format'])->toBe('afinafakturoid.mappings')
        ->and($export['mappings'])->toHaveCount(4)
        ->and(array_column($plan, 'status'))->toBe(['create', 'create', 'create', 'create'])
        ->and($written)->toBe(4)
        ->and(array_map(fn ($r) => [$r['domain'], $r['key'], $r['value']], $this->transfer->export($test)['mappings']))
        ->toBe(array_map(fn ($r) => [$r['domain'], $r['key'], $r['value']], $export['mappings']));
});

it('reports unchanged, update and conflict rows, and writes nothing on a dry run', function () {
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21']);
    fakturoidMapping($this->cz, 'fakturoid.language', '*', ['language' => 'cz']);
    fakturoidMapping($this->cz, 'fakturoid.bank_account', '*', ['bank_account_id' => 501], 'config');
    $path = ($this->file)(['format' => 'afinafakturoid.mappings', 'version' => 1, 'mappings' => [
        ['domain' => 'fakturoid.vat_rate', 'key' => 'rate:21', 'value' => ['vat_rate' => '21.0']],
        ['domain' => 'fakturoid.language', 'key' => '*', 'value' => ['language' => 'en']],
        ['domain' => 'fakturoid.bank_account', 'key' => '*', 'value' => ['bank_account_id' => 502]],
    ]]);

    [$code, $output] = fakturoidRun(new MappingsImportCommand(), ['connection' => 'demo-shop', 'file' => $path, '--dry-run' => true], $this->s['connections'], $this->transfer, $this->validator);
    $stored = (new MappingRepository())->getExact(new MappingQuery('fakturoid.language', '*', $this->cz->id(), 'live'));

    expect($code)->toBe(1)
        ->and($output)->toContain('unchanged')->toContain('update')->toContain('conflict')->toContain('Dry run')
        ->and($stored->value)->toBe(['language' => 'cz']);
});

it('writes nothing when a mapping changes between the check and the write, and says so', function () {
    fakturoidMapping($this->cz, 'fakturoid.language', '*', ['language' => 'cz']);
    $path = ($this->file)(['format' => 'afinafakturoid.mappings', 'version' => 1, 'mappings' => [
        ['domain' => 'fakturoid.language', 'key' => 'en', 'value' => ['language' => 'en']],
        ['domain' => 'fakturoid.language', 'key' => '*', 'value' => ['language' => 'sk']],
    ]]);
    $plan = $this->transfer->plan($this->cz, json_decode((string) file_get_contents($path), true), null);
    $repo = new MappingRepository();
    $current = $repo->getExact(new MappingQuery('fakturoid.language', '*', $this->cz->id(), 'live'));
    $repo->put(new \Elcreator\aFina\Mappings\MappingChange('fakturoid.language', '*', ['language' => 'de'], $this->cz->id(), 'live', '', $current->revision));

    $error = fakturoidCatch(fn () => $this->transfer->apply($this->cz, $plan, 'console'));

    expect(array_column($plan, 'status'))->toBe(['create', 'update'])
        ->and($error)->toBeInstanceOf(\Elcreator\aFina\Mappings\MappingException::class)
        ->and($repo->getExact(new MappingQuery('fakturoid.language', 'en', $this->cz->id(), 'live')))->toBeNull()
        ->and($repo->getExact(new MappingQuery('fakturoid.language', '*', $this->cz->id(), 'live'))->value)->toBe(['language' => 'de']);
});

it('writes nothing when one row is invalid, and names it', function () {
    $path = ($this->file)(['format' => 'afinafakturoid.mappings', 'version' => 1, 'mappings' => [
        ['domain' => 'fakturoid.language', 'key' => 'en', 'value' => ['language' => 'en']],
        ['domain' => 'fakturoid.number_format', 'key' => 'invoice', 'value' => ['number_format_id' => 999]],
        ['domain' => 'fakturoid.language', 'key' => 'en', 'value' => ['language' => 'en']],
    ]]);

    [$code, $output] = fakturoidRun(new MappingsImportCommand(), ['connection' => $this->cz->id(), 'file' => $path], $this->s['connections'], $this->transfer, $this->validator);

    expect($code)->toBe(1)
        ->and($output)->toContain('no number format 999')->toContain('repeats')->toContain('Nothing was imported')
        ->and((new MappingRepository())->list($this->cz->id(), 'live'))->toBe([]);
});

it('imports a valid file, and refuses a file that is no export', function () {
    $path = ($this->file)(['format' => 'afinafakturoid.mappings', 'version' => 1, 'mappings' => [
        ['domain' => 'fakturoid.item', 'key' => 'sku:FLT-100', 'value' => ['inventory_item_id' => '701']],
    ]]);

    [$code, $output] = fakturoidRun(new MappingsImportCommand(), ['connection' => 'sk-shop', 'file' => $path], $this->s['connections'], $this->transfer, $this->validator);
    [$bad, $why] = fakturoidRun(new MappingsImportCommand(), ['connection' => 'sk-shop', 'file' => ($this->file)(['mappings' => []])], $this->s['connections'], $this->transfer, $this->validator);

    expect($code)->toBe(0)
        ->and($output)->toContain('Wrote 1')
        ->and((new MappingRepository())->getExact(new MappingQuery('fakturoid.item', 'sku:FLT-100', $this->sk->id(), 'live'))->value)->toBe(['inventory_item_id' => 701])
        ->and($bad)->toBe(1)
        ->and($why)->toContain('not a mapping export');
});

it('prints the export as JSON and refuses an unknown domain', function () {
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21']);
    fakturoidMapping($this->cz, 'fakturoid.language', 'sk', ['language' => 'sk']);

    [$code, $output] = fakturoidRun(new MappingsExportCommand(), ['connection' => 'demo-shop', '--domain' => ['fakturoid.language']], $this->s['connections'], $this->transfer);
    [$bad] = fakturoidRun(new MappingsExportCommand(), ['connection' => 'demo-shop', '--domain' => ['vat']], $this->s['connections'], $this->transfer);

    expect($code)->toBe(0)
        ->and(json_decode($output, true)['mappings'])->toBe([['domain' => 'fakturoid.language', 'key' => 'sk', 'value' => ['language' => 'sk']]])
        ->and($output)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($bad)->toBe(1);
});

it('checks every stored mapping and exits with 1 when one is broken', function () {
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'rate:21', ['vat_rate' => '21']);
    [$ok, $fine] = fakturoidRun(new MappingsCheckCommand(), ['connection' => 'demo-shop'], $this->s['connections'], $this->transfer, $this->validator);
    fakturoidMapping($this->cz, 'fakturoid.bank_account', 'currency:EUR', ['bank_account_id' => 501]);
    fakturoidMapping($this->cz, 'fakturoid.vat_rate', 'rate:20', ['vat_rate' => '20']);
    [$code, $output] = fakturoidRun(new MappingsCheckCommand(), ['connection' => 'demo-shop'], $this->s['connections'], $this->transfer, $this->validator);
    [$local, $localOutput] = fakturoidRun(new MappingsCheckCommand(), ['connection' => 'demo-shop', '--no-remote' => true], $this->s['connections'], $this->transfer, $this->validator);

    expect($ok)->toBe(0)
        ->and($fine)->toContain('All 1 mapping(s) are valid')
        ->and($code)->toBe(1)
        ->and($output)->toContain('currency:EUR')->toContain('rate:20')->toContain('2 mapping(s) are not valid')
        ->and($local)->toBe(1)
        ->and($localOutput)->toContain('1 mapping(s) are not valid');
});

it('writes every rate in one canonical form', function (mixed $rate, ?string $canonical) {
    expect(MappingDomains::rate($rate))->toBe($canonical);
})->with([
    'leading zeros with a fraction' => ['023.0', '23'],
    'leading zeros kept short' => ['005.25', '5.25'],
    'zero fraction' => ['0.50', '0.5'],
    'zeros only' => ['00', '0'],
    'zero with zeros' => ['0.0', '0'],
    'integer' => [21, '21'],
    'over 100' => ['100.5', null],
]);
