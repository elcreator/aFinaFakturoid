<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->link = function (array $items, array $line = [], string $slug = FakeFakturoid::SK_ACCOUNT): array {
        $s = fakturoidServices($this->fake, ['items' => $items]);
        $this->connection = $s['repo']->find('fakturoid', $slug, 'live') ?? fakturoidConnection($s, ['account_slug' => $slug]);
        $this->calls = count($this->fake->calls());
        $lines = new LineItems(new FakturoidMappings(new MappingRepository(), $s['settings']), $s['settings']);

        return $lines->link($this->connection, FAKTUROID_TEST_SOURCE, fakturoidLine($line), $s['clients']->forConnection($this->connection));
    };
});

it('links nothing in adhoc mode', function () {
    expect(($this->link)(['mode' => 'adhoc']))->toBe([])->and($this->fake->calls())->toHaveCount($this->calls);
});

it('refuses every line as UNMAPPED_PRODUCT when inventory is required but the mode links none', function (string $mode) {
    $error = fakturoidCatch(fn () => ($this->link)(['mode' => $mode, 'require_inventory' => true], ['sku' => 'FLT-100']));

    expect($error)->toBeInstanceOf(OrderRefused::class)
        ->and($error->errorCode)->toBe('UNMAPPED_PRODUCT')
        ->and($error->getMessage())->toContain('items.mode')->toContain($mode);
})->with(['adhoc', 'skus']);

it('sends the variant SKU, else the SKU, in sku mode without asking Fakturoid', function () {
    expect(($this->link)(['mode' => 'sku'], ['variantSku' => 'FLT-100-BLUE']))->toBe(['sku' => 'FLT-100-BLUE'])
        ->and(($this->link)(['mode' => 'sku'], ['sku' => 'NOT-IN-FAKTUROID']))->toBe(['sku' => 'NOT-IN-FAKTUROID'])
        ->and($this->fake->calls())->toHaveCount($this->calls);
});

it('looks the SKU up first when inventory is required, and refuses a missing item', function () {
    $found = ($this->link)(['mode' => 'sku', 'require_inventory' => true], ['sku' => 'FLT-100']);
    $error = fakturoidCatch(fn () => ($this->link)(['mode' => 'sku', 'require_inventory' => true], ['sku' => 'FLT-1']));

    expect($found)->toBe(['sku' => 'FLT-100'])
        ->and($error)->toBeInstanceOf(OrderRefused::class)
        ->and($error->errorCode)->toBe('UNMAPPED_PRODUCT')
        ->and($error->getMessage())->toContain('fakturoid.item:sku:FLT-1')
        ->and($error->remedy())->toBe('aFinaFakturoid::global.remedy_unmapped_product');
});

it('links the mapped inventory item in mapped mode, and goes ad hoc or refuses without a mapping', function () {
    ($this->link)(['mode' => 'mapped']);
    fakturoidMapping($this->connection, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => '701']);

    (new MappingRepository())->put(new \Elcreator\aFina\Mappings\MappingChange('fakturoid.item', 'sku:FLT-100-BLUE', ['inventory_item_id' => 702], $this->connection->id(), 'live', FAKTUROID_TEST_SOURCE));

    expect(($this->link)(['mode' => 'mapped']))->toBe(['inventory_item_id' => 701])
        ->and(($this->link)(['mode' => 'mapped'], ['variantSku' => 'FLT-100-BLUE']))->toBe(['inventory_item_id' => 702])
        ->and(($this->link)(['mode' => 'mapped'], ['sku' => 'OTHER']))->toBe([])
        ->and(fakturoidCatch(fn () => ($this->link)(['mode' => 'mapped', 'require_inventory' => true], ['sku' => 'OTHER']))->errorCode)->toBe('UNMAPPED_PRODUCT');
});

it('refuses a broken stored mapping value, naming the key', function () {
    ($this->link)(['mode' => 'mapped']);
    fakturoidMapping($this->connection, 'fakturoid.item', 'sku:FLT-100', ['inventory_item_id' => 'abc']);

    $error = fakturoidCatch(fn () => ($this->link)(['mode' => 'mapped']));

    expect($error->errorCode)->toBe('MAPPING_INVALID')->and($error->getMessage())->toContain('fakturoid.item:sku:FLT-100');
});

it('goes ad hoc on a plan without inventory, and refuses when inventory is required', function () {
    $adhoc = ($this->link)(['mode' => 'sku'], [], FakeFakturoid::ACCOUNT);
    $error = fakturoidCatch(fn () => ($this->link)(['mode' => 'sku', 'require_inventory' => true], [], FakeFakturoid::ACCOUNT));

    expect($adhoc)->toBe([])
        ->and($error->errorCode)->toBe('PLAN_UPGRADE_REQUIRED')
        ->and($this->fake->calls('GET', 'accounts/*/inventory_items.json'))->toHaveCount(0);
});
