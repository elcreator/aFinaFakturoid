<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Invoice\Amounts;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Invoice\InvoiceContext;
use Elcreator\aFinaFakturoid\Invoice\InvoiceDraft;
use Elcreator\aFinaFakturoid\Invoice\InvoicePayloadEvent;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Tax\TaxResolver;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

/** Money of the suite's orders in minor units. */
function fakturoidMoney(int $minor, string $currency = 'CZK'): Money
{
    return new Money($minor, $currency);
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->events = null;

    // The builder for a connection of `$slug`, with a subject in the fake for the round trip.
    $this->builder = function (string $slug, array $package = [], array $mappings = []): InvoiceBuilder {
        $this->slug = $slug;
        $this->s = fakturoidServices($this->fake, $package);
        $this->connection = $this->s['repo']->find('fakturoid', $slug, 'live') ?? fakturoidConnection($this->s, ['account_slug' => $slug]);
        $this->subjectId ??= fakturoidSubject($this->fake, [], $slug);

        foreach ($mappings as [$domain, $key, $value]) {
            fakturoidMapping($this->connection, $domain, $key, $value);
        }

        $map = new FakturoidMappings(new MappingRepository(), $this->s['settings']);

        return new InvoiceBuilder(new TaxResolver($map, $this->s['settings']), $map, $this->s['settings'], $this->events);
    };
    $this->context = fn (array $o = []) => new InvoiceContext(
        $o['subjectId'] ?? $this->subjectId,
        $o['now'] ?? new DateTimeImmutable('2026-12-08T23:30:00Z'),
        array_key_exists('paymentDate', $o) ? $o['paymentDate'] : new DateTimeImmutable('2026-12-08T22:30:00Z'),
        $o['triggerDate'] ?? null,
        $o['trigger'] ?? null,
        $o['paymentMethodCode'] ?? null,
        $o['links'] ?? [],
        $o['sharedSubject'] ?? false,
    );
    $this->build = function (string $slug, OrderSnapshot $order, array $package = [], array $mappings = [], array $context = []): InvoiceDraft {
        $builder = ($this->builder)($slug, $package, $mappings);

        return $builder->build($this->connection, $order, ($this->context)($context));
    };
    // Creates the payload in the fake, as FK05 will, and answers the invoice Fakturoid computed.
    $this->create = function (InvoiceDraft $draft): array {
        $response = $this->fake->handle('POST', "https://app.fakturoid.cz/api/v3/accounts/{$this->slug}/invoices.json", fakturoidFakeHeaders($this->fake), (string) json_encode($draft->payload));

        expect($response->status)->toBe(201, $response->body);

        return json_decode($response->body, true);
    };
});

/** [name, quantity, unit_price, vat_rate or null] of each payload line. */
function fakturoidLineRows(array $payload): array
{
    return array_map(static fn (array $l) => [$l['name'], $l['quantity'], $l['unit_price'], $l['vat_rate'] ?? null], $payload['lines']);
}

// ---- Scenarios -------------------------------------------------------------------------------------------------

it('builds an invoice that adds up to the order total and carries an explicit VAT rate on every line of a VAT payer', function (array $case) {
    $draft = ($this->build)($case['slug'], $case['order'], $case['package'] ?? [], $case['mappings'] ?? []);
    $payload = $draft->payload;
    $payer = $case['slug'] === FakeFakturoid::ACCOUNT;
    $invoice = ($this->create)($draft);

    expect(fakturoidLineRows($payload))->toBe($case['lines'])
        ->and($payload['vat_price_mode'] ?? null)->toBe($case['mode'])
        ->and($draft->roundingMinor)->toBe($case['rounding'] ?? 0)
        ->and($draft->total)->toEqual($case['order']->total)
        // Never 0 % by Fakturoid's default: a VAT payer's lines all name their rate, others name none.
        ->and(array_map(static fn (array $l) => array_key_exists('vat_rate', $l), $payload['lines']))->each->toBe($payer)
        ->and(array_key_exists('oss', $payload))->toBe($payer)
        ->and($payload['round_total'])->toBeFalse()
        ->and($payload)->not->toHaveKeys(['number', 'variable_symbol'])
        ->and($payload)->toMatchArray($case['header'] ?? [])
        // The fake computes the same total from the payload as the order holds.
        ->and($invoice['total'])->toBe((float) $case['order']->total->toDecimalString());
})->with([
    'CZ VAT payer, prices without VAT' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 24200, 'lines' => [fakturoidLine(['quantity' => '2'])]]),
        'mode' => 'without_vat',
        'lines' => [['Water filter', '2', '100.00', '21']],
        'header' => ['oss' => 'disabled', 'transferred_tax_liability' => false, 'currency' => 'CZK'],
    ]],
    'CZ VAT payer, prices with VAT' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 24200, 'lines' => [fakturoidLine(['pricesIncludeTax' => true, 'unit' => 12100, 'net' => 10000, 'gross' => 12100, 'quantity' => '2.000'])]]),
        'mode' => 'from_total_with_vat',
        'lines' => [['Water filter', '2', '121.00', '21']],
    ]],
    'SK identified person: no VAT rate, no price mode' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'total' => 6000, 'billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Bratislava']),
            'lines' => [fakturoidLine(['currency' => 'EUR', 'unit' => 2000, 'quantity' => '3', 'taxRate' => null, 'pricesIncludeTax' => true])]]),
        'mode' => null,
        'lines' => [['Water filter', '3', '20.00', null]],
        'header' => ['currency' => 'EUR', 'client_country' => 'SK'],
    ]],
    'CZ seller that is no VAT payer, ignoring the shop rate' => [fn () => [
        'slug' => FakeFakturoid::FREE_ACCOUNT,
        'order' => fakturoidOrder(['total' => 15000, 'lines' => [fakturoidLine(['unit' => 15000, 'gross' => 15000, 'net' => 12397])]]),
        'mode' => null,
        'lines' => [['Water filter', '1', '150.00', null]],
    ]],
    'line discount and order discount' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 20570, 'totals' => new OrderTotals(discountGross: fakturoidMoney(1210)),
            'lines' => [fakturoidLine(['quantity' => '2', 'discount' => 2000])]]),
        'mode' => 'without_vat',
        'lines' => [['Water filter', '2', '100.00', '21'], ['Discount: Water filter', '1', '-20.00', '21'], ['Discount', '1', '-10.00', '21']],
    ]],
    'shipping at its stored rate, named by the method' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 18150, 'shipping' => ['method' => 'courier'],
            'totals' => new OrderTotals(shippingNet: fakturoidMoney(5000), shippingGross: fakturoidMoney(6050), shippingTaxRate: '21', pricesIncludeTax: true),
            'lines' => [fakturoidLine(['pricesIncludeTax' => null, 'unit' => 12100])]]),
        'mode' => 'from_total_with_vat',
        'lines' => [['Water filter', '1', '121.00', '21'], ['courier', '1', '60.50', '21']],
    ]],
    'shipping by the shipping mapping, named by the setting' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 24200, 'lang' => 'en', 'shipping' => ['method' => 'courier'], 'totals' => new OrderTotals(shippingNet: fakturoidMoney(10000))]),
        'package' => ['shipping' => ['line_name' => ['en' => 'Delivery', 'cs' => 'Doprava']]],
        'mappings' => [['fakturoid.vat_rate', 'shipping', ['vat_rate' => '21']]],
        'mode' => 'without_vat',
        'lines' => [['Water filter', '1', '100.00', '21'], ['Delivery', '1', '100.00', '21']],
    ]],
    'EUR on a CZK account with a fixed exchange rate' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'total' => 1210, 'lines' => [fakturoidLine(['currency' => 'EUR', 'unit' => 1000])]]),
        'package' => ['currency' => ['rate_source' => 'fixed', 'fixed' => ['EUR' => '25.10']]],
        'mode' => 'without_vat',
        'lines' => [['Water filter', '1', '10.00', '21']],
        'header' => ['currency' => 'EUR', 'exchange_rate' => '25.10'],
    ]],
    'OSS: the destination rate from a country mapping' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 11900, 'billing' => fakturoidAddress(['country' => 'DE', 'city' => 'Berlin', 'postcode' => '10115'])]),
        'package' => ['tax' => ['allowed_rates' => ['DE' => ['0', '7', '19']]]],
        'mappings' => [
            ['fakturoid.tax_scenario', 'country:DE', ['oss' => 'goods', 'transferred_tax_liability' => false]],
            ['fakturoid.vat_rate', 'country:DE:rate:21', ['vat_rate' => '19']],
            ['fakturoid.vat_rate', 'rate:21', ['vat_rate' => '12']],
        ],
        'mode' => 'without_vat',
        'lines' => [['Water filter', '1', '100.00', '19']],
        'header' => ['oss' => 'goods', 'transferred_tax_liability' => false, 'client_country' => 'DE'],
    ]],
    'reverse charge with an order discount taken as charged' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 7900, 'customer' => fakturoidCustomer(['company' => 'Ukážka s.r.o.', 'vatId' => 'SK2020123402']),
            'billing' => fakturoidAddress(['country' => 'SK']), 'totals' => new OrderTotals(discountGross: fakturoidMoney(12100)),
            'lines' => [fakturoidLine(['quantity' => '2'])]]),
        'mappings' => [['fakturoid.tax_scenario', 'country:SK', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'mode' => 'without_vat',
        'lines' => [['Water filter', '2', '100.00', '21'], ['Discount', '1', '-121.00', '21']],
        'header' => ['transferred_tax_liability' => true],
    ]],
    'reverse charge: net prices, no VAT in the total' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 10000, 'customer' => fakturoidCustomer(['company' => 'Ukážka s.r.o.', 'vatId' => 'SK2020123402']),
            'billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Bratislava']), 'lines' => [fakturoidLine(['pricesIncludeTax' => null, 'net' => 10000, 'unit' => 12100])]]),
        'mappings' => [['fakturoid.tax_scenario', 'country:SK', ['oss' => 'disabled', 'transferred_tax_liability' => true, 'supply_code' => '1']]],
        'mode' => 'without_vat',
        'lines' => [['Water filter', '1', '100.00', '21']],
        'header' => ['transferred_tax_liability' => true, 'supply_code' => '1', 'client_vat_no' => 'SK2020123402'],
    ]],
    'reverse charge of the Slovak identified person: net prices, no VAT rate' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'total' => 10000, 'customer' => fakturoidCustomer(['vatId' => 'CZ12345679']),
            'billing' => fakturoidAddress(['country' => 'CZ']), 'lines' => [fakturoidLine(['currency' => 'EUR', 'unit' => 10000, 'taxRate' => '0', 'pricesIncludeTax' => true])]]),
        'mappings' => [['fakturoid.tax_scenario', 'country:CZ', ['oss' => 'disabled', 'transferred_tax_liability' => true, 'supply_code' => '3']]],
        'mode' => null,
        'lines' => [['Water filter', '1', '100.00', null]],
        'header' => ['transferred_tax_liability' => true, 'supply_code' => '3', 'client_vat_no' => 'CZ12345679'],
    ]],
    'reverse charge of the Slovak identified person: shipping stored only with VAT, at 0 %' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'total' => 10500, 'customer' => fakturoidCustomer(['vatId' => 'CZ12345679']),
            'billing' => fakturoidAddress(['country' => 'CZ']), 'shipping' => ['method' => 'Courier'], 'deliveryRequired' => true,
            'totals' => new OrderTotals(shippingGross: new Elcreator\aFina\Events\Money(500, 'EUR'), shippingTaxRate: '0'),
            'lines' => [fakturoidLine(['currency' => 'EUR', 'unit' => 10000, 'taxRate' => '0', 'pricesIncludeTax' => true])]]),
        'mappings' => [['fakturoid.tax_scenario', 'country:CZ', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'mode' => null,
        'lines' => [['Water filter', '1', '100.00', null], ['Courier', '1', '5.00', null]],
        'header' => ['transferred_tax_liability' => true],
    ]],
    'rounding within the tolerance: a visible 0 % line' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 12100, 'lines' => [fakturoidLine(['quantity' => '3', 'unit' => 3333])]]),
        'mode' => 'without_vat',
        'lines' => [['Water filter', '3', '33.33', '21'], ['Rounding', '1', '0.01', '0']],
        'rounding' => 1,
    ]],
    'rounding for a seller without VAT carries no rate' => [fn () => [
        'slug' => FakeFakturoid::FREE_ACCOUNT,
        'order' => fakturoidOrder(['total' => 10001, 'lines' => [fakturoidLine(['pricesIncludeTax' => true])]]),
        'mode' => null,
        'lines' => [['Water filter', '1', '100.00', null], ['Rounding', '1', '0.01', null]],
        'rounding' => 1,
    ]],
]);

it('sends a difference beyond the rounding tolerance to review with both totals, never adjusting it', function () {
    $error = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 12150])));

    expect($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->errorCode)->toBe('TOTAL_MISMATCH')
        ->and($error->subjectKey)->toBe('order:shop:1001')
        ->and($error->details)->toBe(['expected_minor' => 12150, 'computed_minor' => 12100, 'difference_minor' => 50, 'tolerance_minor' => 1, 'currency' => 'CZK'])
        ->and($error->getMessage())->toContain('121.00')->toContain('121.50')
        ->and($error->remedy())->toBe('aFinaFakturoid::global.remedy_total_mismatch');
});

it('caps the rounding tolerance at the maximum, whatever the number of lines', function () {
    $lines = array_map(static fn (int $i) => fakturoidLine(['lineKey' => "l{$i}", 'quantity' => '3', 'unit' => 3333]), range(1, 8));
    $within = ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 8 * 12099 + 5, 'lines' => $lines]));
    $beyond = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 8 * 12099 + 6, 'lines' => $lines])));

    expect($within->roundingMinor)->toBe(5)
        ->and($beyond)->toBeInstanceOf(ReviewRequired::class)
        ->and($beyond->details['tolerance_minor'])->toBe(5);
});

// ---- Refusals ----------------------------------------------------------------------------------------------------

it('refuses what it cannot decide, with a code and a remedy, sending nothing', function (array $case) {
    if (isset($case['account'])) {
        $this->fake->updateAccount($case['slug'], $case['account']);
    }

    $error = fakturoidCatch(fn () => ($this->build)($case['slug'], $case['order'], $case['package'] ?? [], $case['mappings'] ?? [], $case['context'] ?? []));

    expect($error)->toBeInstanceOf(OrderRefused::class)
        ->and($error->errorCode)->toBe($case['code'])
        ->and($error->getMessage())->toContain($case['message'] ?? '')
        ->and($error->remedy())->not->toBeNull()
        ->and($this->fake->writes('accounts/*/invoices.json'))->toBe([]);
})->with([
    'no rate at all, never 0 %' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['taxRate' => null, 'taxCode' => 'std'])]]),
        'code' => 'MAPPING_INVALID',
        'message' => 'fakturoid.vat_rate:code:std, fakturoid.vat_rate:*',
    ]],
    'a rate the country does not have' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['taxRate' => '20'])]]),
        'code' => 'INVALID_VAT_RATE',
        'message' => '0, 12, 21',
    ]],
    'a Czech rate on a Slovak VAT payer' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'account' => ['vat_mode' => 'vat_payer'],
        'order' => fakturoidOrder(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])], 'billing' => fakturoidAddress(['country' => 'SK'])]),
        'code' => 'INVALID_VAT_RATE',
        'message' => 'for SK',
    ]],
    'unknown price mode' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['pricesIncludeTax' => null])]]),
        'code' => 'PRICE_MODE_UNKNOWN',
    ]],
    'mixed price modes' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['pricesIncludeTax' => true]), fakturoidLine(['lineKey' => 'l2', 'pricesIncludeTax' => false])]]),
        'code' => 'PRICE_MODE_MIXED',
    ]],
    'an order discount over several rates' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['totals' => new OrderTotals(discountGross: fakturoidMoney(1000)), 'lines' => [fakturoidLine(), fakturoidLine(['lineKey' => 'l2', 'taxRate' => '12'])]]),
        'code' => 'DISCOUNT_MIXED_RATES',
    ]],
    'a foreign currency without a rate' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])]]),
        'code' => 'EXCHANGE_RATE_REQUIRED',
    ]],
    'a fixed source without a rate for the currency' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])]]),
        'package' => ['currency' => ['rate_source' => 'fixed', 'fixed' => ['USD' => '23.0']]],
        'code' => 'EXCHANGE_RATE_REQUIRED',
    ]],
    'reverse charge without a VAT id' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(),
        'mappings' => [['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'code' => 'REVERSE_CHARGE_NO_VAT_ID',
    ]],
    'reverse charge with only gross prices' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['customer' => fakturoidCustomer(['vatId' => 'CZ12345679']), 'lines' => [fakturoidLine(['pricesIncludeTax' => true])]]),
        'mappings' => [['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'code' => 'PRICE_MISSING',
    ]],
    'OSS on the Slovak identified person' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])], 'billing' => fakturoidAddress(['country' => 'DE'])]),
        'mappings' => [['fakturoid.tax_scenario', 'country:DE', ['oss' => 'goods', 'transferred_tax_liability' => false]]],
        'code' => 'TAX_SCENARIO_UNSUPPORTED',
        'message' => 'identified_person',
    ]],
    'reverse charge of the Slovak identified person at home' => [fn () => [
        'slug' => FakeFakturoid::SK_ACCOUNT,
        'order' => fakturoidOrder(['currency' => 'EUR', 'lines' => [fakturoidLine(['currency' => 'EUR'])], 'customer' => fakturoidCustomer(['vatId' => 'SK2020123402']),
            'billing' => fakturoidAddress(['country' => 'SK'])]),
        'mappings' => [['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'code' => 'TAX_SCENARIO_UNSUPPORTED',
        'message' => "the account's own (SK)",
    ]],
    'reverse charge of a seller that is no VAT payer' => [fn () => [
        'slug' => FakeFakturoid::FREE_ACCOUNT,
        'order' => fakturoidOrder(['customer' => fakturoidCustomer(['vatId' => 'SK2020123402']), 'billing' => fakturoidAddress(['country' => 'SK'])]),
        'mappings' => [['fakturoid.tax_scenario', '*', ['oss' => 'disabled', 'transferred_tax_liability' => true]]],
        'code' => 'TAX_SCENARIO_UNSUPPORTED',
        'message' => 'non_vat_payer',
    ]],
    'OSS for a buyer in the account\'s own country' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(),
        'mappings' => [['fakturoid.tax_scenario', '*', ['oss' => 'goods', 'transferred_tax_liability' => false]]],
        'code' => 'TAX_SCENARIO_UNSUPPORTED',
        'message' => "the account's own (CZ)",
    ]],
    'OSS to a country without configured rates' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['billing' => fakturoidAddress(['country' => 'AT'])]),
        'mappings' => [['fakturoid.tax_scenario', 'country:AT', ['oss' => 'goods', 'transferred_tax_liability' => false]]],
        'code' => 'INVALID_VAT_RATE',
        'message' => 'for AT (none configured)',
    ]],
    'an account whose VAT mode is not known' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'account' => ['vat_mode' => null],
        'order' => fakturoidOrder(),
        'code' => 'VAT_STATUS_UNKNOWN',
    ]],
    'a payment date the trigger did not give' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['total' => 12100]),
        'context' => ['paymentDate' => null],
        'code' => 'TAXABLE_DATE_UNKNOWN',
        'message' => 'payment_date',
    ]],
    'shipping only without VAT on a gross invoice' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['totals' => new OrderTotals(shippingNet: fakturoidMoney(5000)), 'lines' => [fakturoidLine(['pricesIncludeTax' => true])]]),
        'code' => 'PRICE_MISSING',
        'message' => 'shipping',
    ]],
    'a net-only price on an account without VAT' => [fn () => [
        'slug' => FakeFakturoid::FREE_ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['net' => 10000])]]),
        'code' => 'PRICE_MISSING',
        'message' => 'no gross unit price',
    ]],
    'net-only shipping on an account without VAT' => [fn () => [
        'slug' => FakeFakturoid::FREE_ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['pricesIncludeTax' => true])], 'totals' => new OrderTotals(shippingNet: fakturoidMoney(5000), shippingTaxRate: '21')]),
        'code' => 'PRICE_MISSING',
        'message' => 'shipping cost',
    ]],
    'a quantity with too many places' => [fn () => [
        'slug' => FakeFakturoid::ACCOUNT,
        'order' => fakturoidOrder(['lines' => [fakturoidLine(['quantity' => '1.0000001'])]]),
        'code' => 'LINE_AMOUNT_INVALID',
    ]],
]);

// ---- Rates -------------------------------------------------------------------------------------------------------

it('takes a line rate from the code mapping, then the rate mapping, then the shop, then the wildcard', function () {
    $rate = function (array $line, array $mappings) {
        // 10 % (abolished in 2024, LB-CZ-VAT-RATES) is allowed here by the site, only to keep the wildcard's value distinct.
        $draft = ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 0, 'lines' => [fakturoidLine(['unit' => 0] + $line)]]),
            ['tax' => ['allowed_rates' => ['CZ' => ['0', '10', '12', '21']]]], $mappings);

        return $draft->payload['lines'][0]['vat_rate'];
    };
    $all = [
        ['fakturoid.vat_rate', 'code:books', ['vat_rate' => '12']],
        ['fakturoid.vat_rate', 'rate:20', ['vat_rate' => '21']],
        ['fakturoid.vat_rate', '*', ['vat_rate' => '10']],
    ];

    // The mappings stay stored after the first call.
    expect($rate(['taxRate' => '20', 'taxCode' => 'books'], $all))->toBe('12')
        ->and($rate(['taxRate' => '20', 'taxCode' => 'food'], []))->toBe('21')
        // The wildcard never overrides a rate the shop stored.
        ->and($rate(['taxRate' => '12.0', 'taxCode' => null], []))->toBe('12')
        ->and($rate(['taxRate' => '21'], []))->toBe('21')
        ->and($rate(['taxRate' => null], []))->toBe('10')
        ->and($rate(['taxRate' => '0'], []))->toBe('0');
});

it('maps every rate the shop may store, including four decimals and 100', function () {
    $rate = function (string $shop, string $key) {
        $order = fakturoidOrder(['total' => 0, 'lines' => [fakturoidLine(['unit' => 0, 'taxRate' => $shop, 'taxCode' => null])]]);

        return ($this->build)(FakeFakturoid::ACCOUNT, $order, [], [['fakturoid.vat_rate', $key, ['vat_rate' => '21']]])->payload['lines'][0]['vat_rate'];
    };

    expect($rate('8.875', 'rate:8.875'))->toBe('21')
        ->and($rate('100', 'rate:100'))->toBe('21');
});

it('lets a code mapping win over a broken stored rate, which fails only when it is used', function () {
    $order = fakturoidOrder(['total' => 11200, 'lines' => [fakturoidLine(['taxRate' => '150', 'taxCode' => 'books'])]]);

    $refused = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, $order));
    $draft = ($this->build)(FakeFakturoid::ACCOUNT, $order, [], [['fakturoid.vat_rate', 'code:books', ['vat_rate' => '12']]]);

    expect($refused)->toBeInstanceOf(OrderRefused::class)
        ->and($refused->errorCode)->toBe('INVALID_VAT_RATE')
        ->and($refused->getMessage())->toContain('not a percentage')
        ->and($draft->payload['lines'][0]['vat_rate'])->toBe('12');
});

it('uses only destination keys under OSS: a domestic wildcard does not apply', function () {
    $package = ['tax' => ['allowed_rates' => ['DE' => ['0', '7', '19']]]];
    $order = fakturoidOrder(['total' => 10700, 'billing' => fakturoidAddress(['country' => 'DE']), 'lines' => [fakturoidLine(['taxRate' => null])]]);
    $mappings = [
        ['fakturoid.tax_scenario', 'country:DE', ['oss' => 'goods', 'transferred_tax_liability' => false]],
        ['fakturoid.vat_rate', '*', ['vat_rate' => '21']],
    ];

    $refused = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, $order, $package, $mappings));
    fakturoidMapping($this->connection, 'fakturoid.vat_rate', 'country:DE:*', ['vat_rate' => '7']);

    expect($refused->errorCode)->toBe('MAPPING_INVALID')
        ->and($refused->getMessage())->toContain('fakturoid.vat_rate:country:DE:*')->not->toContain('fakturoid.vat_rate:*,')
        ->and(($this->build)(FakeFakturoid::ACCOUNT, $order, $package)->payload['lines'][0]['vat_rate'])->toBe('7');
});

// ---- Header ------------------------------------------------------------------------------------------------------

it('fills the header: custom_id with the source, dates in Fakturoid\'s time zone, mapped ids, note and buyer', function () {
    $order = fakturoidOrder([
        'total' => 12100,
        'lang' => 'cs',
        'paymentMethod' => new PaymentMethod('wire', PaymentMethod::BANK_TRANSFER),
        'customer' => fakturoidCustomer(['company' => 'Ukážka s.r.o.', 'name' => 'Ján Príklad', 'companyId' => '27182819', 'taxId' => '2020123402', 'vatId' => 'SK2020123402']),
        'billing' => fakturoidAddress(['country' => 'SK', 'line1' => 'Vzorová 3', 'line2' => 'byt 4', 'city' => 'Bratislava', 'postcode' => '81101']),
    ]);
    $draft = ($this->build)(FakeFakturoid::ACCOUNT, $order, ['invoice' => ['note' => ['cs' => 'Objednávka {reference}', 'en' => 'Order {reference}']]], [
        ['fakturoid.payment_method', 'stripe-card', ['payment_method' => 'card']],
        ['fakturoid.number_format', 'currency:CZK', ['number_format_id' => 601]],
        ['fakturoid.bank_account', 'currency:CZK', ['bank_account_id' => 501]],
        ['fakturoid.language', 'cs', ['language' => 'cz']],
    ], ['paymentMethodCode' => 'stripe-card', 'links' => ['l1' => ['sku' => 'FLT-100', 'other' => 'x']]]);

    expect($draft->payload)->toMatchArray([
        'custom_id' => 'evo:default:shop:order:1001',
        'subject_id' => $this->subjectId,
        'document_type' => 'invoice',
        'order_number' => 'DEMO-1001',
        'issued_on' => '2026-12-09',
        'taxable_fulfillment_due' => '2026-12-08',
        'due' => 0,
        'payment_method' => 'card',
        'language' => 'cz',
        'number_format_id' => 601,
        'bank_account_id' => 501,
        'note' => 'Objednávka DEMO-1001',
        'client_name' => 'Ukážka s.r.o.',
        'client_street' => 'Vzorová 3, byt 4',
        'client_city' => 'Bratislava',
        'client_zip' => '81101',
        'client_country' => 'SK',
        'client_registration_no' => '27182819',
        'client_vat_no' => 'SK2020123402',
        'client_local_vat_no' => '2020123402',
    ])
        ->and($draft->payload)->not->toHaveKeys(['exchange_rate', 'custom_payment_method'])
        ->and($draft->payload['lines'][0])->toBe(['name' => 'Water filter', 'quantity' => '1', 'unit_name' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '21', 'sku' => 'FLT-100'])
        ->and($draft->exchangeRate)->toBeNull();
});

it('takes the due days and the taxable date from the settings and the trigger', function () {
    $order = fakturoidOrder(['total' => 12100, 'createdAt' => '2026-12-01T23:30:00Z']);
    $draft = fn (array $package, array $context = []) => ($this->build)(FakeFakturoid::ACCOUNT, $order, $package, [], $context)->payload;

    expect($draft(['invoice' => ['trigger' => 'manual', 'due_days' => 10]]))->toMatchArray(['due' => 10, 'taxable_fulfillment_due' => '2026-12-08'])
        ->and($draft([], ['trigger' => 'on_status']))->toMatchArray(['due' => 14])
        ->and($draft(['invoice' => ['taxable_date' => 'order_date']]))->toMatchArray(['taxable_fulfillment_due' => '2026-12-02'])
        ->and($draft(['invoice' => ['taxable_date' => 'issue_date']]))->toMatchArray(['taxable_fulfillment_due' => '2026-12-09'])
        ->and($draft(['invoice' => ['taxable_date' => 'trigger_date']], ['triggerDate' => new DateTimeImmutable('2026-12-05T08:00:00Z')]))->toMatchArray(['taxable_fulfillment_due' => '2026-12-05'])
        ->and(fakturoidCatch(fn () => $draft(['invoice' => ['taxable_date' => 'delivery_date']]))->errorCode)->toBe('TAXABLE_DATE_UNKNOWN');
});

it('records the exchange rate and its source for the document metadata', function () {
    $draft = ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['currency' => 'EUR', 'total' => 1210, 'lines' => [fakturoidLine(['currency' => 'EUR', 'unit' => 1000])]]),
        ['currency' => ['rate_source' => 'fixed', 'fixed' => ['EUR' => '25.10']]]);

    expect($draft->exchangeRate)->toBe(['rate' => '25.10', 'source' => 'fixed', 'date' => null]);
});

it('bounds a long custom_id as subjects do', function () {
    $draft = ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 12100, 'localId' => str_repeat('9', 300)]));

    expect(strlen($draft->payload['custom_id']))->toBe(255)
        ->and($draft->payload['custom_id'])->toStartWith('evo:default:shop:order:999');
});

// ---- A shared subject -----------------------------------------------------------------------------------------

it('sends every buyer field to a shared contact, empty where the order has none, so no data of another buyer prints', function () {
    $this->subjectId = fakturoidSubject($this->fake, ['name' => 'Private buyers', 'street' => 'Sdílená 1', 'city' => 'Brno', 'zip' => '60200',
        'country' => 'CZ', 'registration_no' => '12345679', 'vat_no' => 'CZ12345679']);
    $order = fakturoidOrder(['total' => 12100, 'billing' => null]);
    $shared = ['subjects' => ['mode' => 'catch_all', 'catch_all_subject_id' => $this->subjectId]];
    $empty = ['client_street' => '', 'client_city' => '', 'client_zip' => '', 'client_country' => '', 'client_registration_no' => '', 'client_vat_no' => '', 'client_local_vat_no' => ''];

    $draft = ($this->build)(FakeFakturoid::ACCOUNT, $order, $shared);
    $invoice = ($this->create)($draft);
    $byContext = ($this->build)(FakeFakturoid::ACCOUNT, $order, [], [], ['sharedSubject' => true]);
    $own = ($this->build)(FakeFakturoid::ACCOUNT, $order);
    $this->fake->switch('client_empty_overrides', false);
    $inherited = ($this->create)($draft);

    expect($draft->payload)->toMatchArray(['client_name' => 'Jana Example'] + $empty)
        ->and($invoice)->toMatchArray(['client_name' => 'Jana Example'] + $empty)
        ->and($byContext->payload)->toMatchArray($empty)
        // An own contact keeps the order's fields only; Fakturoid fills the rest from it.
        ->and($own->payload)->not->toHaveKeys(array_keys($empty))
        // Where Fakturoid ignored "", the shared contact's data would print: the switch shows it.
        ->and($inherited)->toMatchArray(['client_street' => 'Sdílená 1', 'client_registration_no' => '12345679']);
});

// ---- Purity ------------------------------------------------------------------------------------------------------

it('sends nothing and builds the same payload twice', function () {
    $order = fakturoidOrder(['total' => 12100]);
    $builder = ($this->builder)(FakeFakturoid::ACCOUNT);
    $calls = count($this->fake->calls());

    $first = $builder->build($this->connection, $order, ($this->context)());
    $second = $builder->build($this->connection, $order, ($this->context)());

    expect($this->fake->calls())->toHaveCount($calls)
        ->and($second)->toEqual($first);
});

// ---- The payload hook --------------------------------------------------------------------------------------------

it('lets a listener add fields and checks its result again', function (Closure $listener, ?string $why) {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, $listener);

    if ($why === null) {
        $draft = ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 12100]));

        expect($draft->payload['footer_note'])->toBe('Thank you. order:1001');

        return;
    }

    $error = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 12100])));

    expect($error->errorCode)->toBe('PAYLOAD_HOOK_INVALID')
        ->and($error->getMessage())->toContain($why);
})->with([
    'adds a field' => [function (InvoicePayloadEvent $e) {
        $e->payload['footer_note'] = 'Thank you. order:' . $e->order->localId;
    }, null],
    'changes the custom_id' => [function (InvoicePayloadEvent $e) {
        $e->payload['custom_id'] = 'other';
    }, 'changed custom_id'],
    'turns on the rounding of Fakturoid' => [function (InvoicePayloadEvent $e) {
        $e->payload['round_total'] = true;
    }, 'changed round_total'],
    'sets a variable symbol' => [function (InvoicePayloadEvent $e) {
        $e->payload['variable_symbol'] = '1001';
    }, 'variable_symbol'],
    'drops a VAT rate' => [function (InvoicePayloadEvent $e) {
        unset($e->payload['lines'][0]['vat_rate']);
    }, 'changed the VAT rate of a line'],
    'changes a VAT rate' => [function (InvoicePayloadEvent $e) {
        $e->payload['lines'][0]['vat_rate'] = '12';
    }, 'changed the VAT rate of a line'],
    'removes the price mode' => [function (InvoicePayloadEvent $e) {
        unset($e->payload['vat_price_mode']);
    }, 'changed vat_price_mode'],
    'turns OSS on' => [function (InvoicePayloadEvent $e) {
        $e->payload['oss'] = 'goods';
    }, 'changed oss'],
    'turns reverse charge on' => [function (InvoicePayloadEvent $e) {
        $e->payload['transferred_tax_liability'] = true;
    }, 'changed transferred_tax_liability'],
    'adds a line at another rate' => [function (InvoicePayloadEvent $e) {
        $e->payload['lines'][] = ['name' => 'Gift wrap', 'quantity' => '1', 'unit_price' => '0.00', 'vat_rate' => '0'];
    }, 'added a line without a VAT rate of the invoice'],
    'breaks the total' => [function (InvoicePayloadEvent $e) {
        $e->payload['lines'][0]['unit_price'] = '90.00';
    }, 'no longer add up'],
    'throws' => [function () {
        throw new RuntimeException('jana@example.test');
    }, 'RuntimeException'],
]);

it('rejects a VAT rate a listener changes on a gross invoice, though the gross total stays the same', function () {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $e) {
        $e->payload['lines'][0]['vat_rate'] = '0';
    });
    $order = fakturoidOrder(['total' => 12100, 'lines' => [fakturoidLine(['pricesIncludeTax' => true, 'unit' => 12100])]]);

    $error = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, $order));

    expect($error->errorCode)->toBe('PAYLOAD_HOOK_INVALID')
        ->and($error->getMessage())->toContain('changed the VAT rate of a line');
});

it('rejects reverse charge a listener removes, and lets it add a line at a rate the invoice has', function () {
    $this->events = new Dispatcher(new Container());
    $order = fakturoidOrder(['total' => 10000, 'customer' => fakturoidCustomer(['vatId' => 'SK2020123402']), 'billing' => fakturoidAddress(['country' => 'SK']),
        'lines' => [fakturoidLine(['net' => 10000])]]);
    $mappings = [['fakturoid.tax_scenario', 'country:SK', ['oss' => 'disabled', 'transferred_tax_liability' => true]]];
    $this->events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $e) {
        $e->payload['lines'][] = ['name' => 'Gift wrap', 'quantity' => '1', 'unit_price' => '0.00', 'vat_rate' => '0'];
    });

    $draft = ($this->build)(FakeFakturoid::ACCOUNT, $order, [], $mappings);
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $e) {
        unset($e->payload['transferred_tax_liability']);
    });

    expect(array_column($draft->payload['lines'], 'name'))->toBe(['Water filter', 'Gift wrap'])
        ->and(fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, $order))->getMessage())->toContain('changed transferred_tax_liability');
});

it('builds an account without VAT from a gross price, a price known to include VAT, or a 0 % price', function (array $line) {
    $draft = ($this->build)(FakeFakturoid::FREE_ACCOUNT, fakturoidOrder(['total' => 12100, 'lines' => [fakturoidLine($line)]]));

    expect($draft->payload['lines'][0]['unit_price'])->toBe('121.00');
})->with([
    'gross price' => [['unit' => 10000, 'net' => 10000, 'gross' => 12100]],
    'price including VAT' => [['unit' => 12100, 'pricesIncludeTax' => true]],
    'price at 0 %' => [['unit' => 12100, 'taxRate' => '0']],
]);

it('locks the exchange rate against a listener: changed, removed or added', function (string $currency, Closure $listener) {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, $listener);
    $order = fakturoidOrder(['currency' => $currency, 'total' => 1210, 'lines' => [fakturoidLine(['currency' => $currency, 'unit' => 1000])]]);

    $error = fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, $order, ['currency' => ['rate_source' => 'fixed', 'fixed' => ['EUR' => '25.10']]]));

    expect($error->errorCode)->toBe('PAYLOAD_HOOK_INVALID')
        ->and($error->getMessage())->toContain('changed exchange_rate');
})->with([
    'changed' => ['EUR', function (InvoicePayloadEvent $e) {
        $e->payload['exchange_rate'] = '24.00';
    }],
    'removed' => ['EUR', function (InvoicePayloadEvent $e) {
        unset($e->payload['exchange_rate']);
    }],
    'added' => ['CZK', function (InvoicePayloadEvent $e) {
        $e->payload['exchange_rate'] = '1.0';
    }],
]);

it('keeps a listener exception message out of the refusal', function () {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, fn () => throw new RuntimeException('jana@example.test'));

    expect(fakturoidCatch(fn () => ($this->build)(FakeFakturoid::ACCOUNT, fakturoidOrder(['total' => 12100])))->getMessage())->not->toContain('jana@');
});

// ---- Amounts -----------------------------------------------------------------------------------------------------

it('computes line amounts, VAT and net parts exactly in minor units, half away from zero', function () {
    expect(Amounts::times(3333, '3'))->toBe(9999)
        ->and(Amounts::times(5, '0.5'))->toBe(3)
        ->and(Amounts::times(-5, '0.5'))->toBe(-3)
        ->and(Amounts::times(1999, '1.25'))->toBe(2499)
        ->and(Amounts::vat(9999, '21'))->toBe(2100)
        ->and(Amounts::vat(1000, '8.5'))->toBe(85)
        ->and(Amounts::netOf(1210, '21'))->toBe(1000)
        ->and(Amounts::netOf(1000, '0'))->toBe(1000)
        ->and(Amounts::quantity('002.500'))->toBe('2.5')
        ->and(Amounts::quantity('0.000'))->toBe('0')
        ->and(Amounts::total([['unit_price' => '33.33', 'quantity' => '3', 'vat_rate' => '21'], ['unit_price' => '0.01', 'quantity' => '1', 'vat_rate' => '0']], 'CZK', true))->toBe(12100)
        ->and(fakturoidCatch(fn () => Amounts::times(PHP_INT_MAX, '2'))->errorCode)->toBe('LINE_AMOUNT_INVALID')
        ->and(fakturoidCatch(fn () => Amounts::minor('1.005', 'CZK'))->errorCode)->toBe('LINE_AMOUNT_INVALID');
});

it('has an English message and remedy for every tax and invoice code', function () {
    $codes = ['VAT_STATUS_UNKNOWN', 'INVALID_VAT_RATE', 'PRICE_MODE_UNKNOWN', 'PRICE_MODE_MIXED', 'PRICE_MISSING', 'DISCOUNT_MIXED_RATES', 'EXCHANGE_RATE_REQUIRED',
        'REVERSE_CHARGE_NO_VAT_ID', 'TAX_SCENARIO_UNSUPPORTED', 'TAXABLE_DATE_UNKNOWN', 'LINE_AMOUNT_INVALID', 'PAYLOAD_HOOK_INVALID', 'TOTAL_MISMATCH'];
    $missing = array_filter($codes, static fn (string $c) => !\Elcreator\aFinaFakturoid\Support\Lang::has('error_' . strtolower($c)) || !\Elcreator\aFinaFakturoid\Support\Lang::has('remedy_' . strtolower($c)));

    expect($missing)->toBe([]);
});

it('sends the resolved follow-up document of a proforma whatever a listener set', function () {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $e) {
        $e->payload['proforma_followup_document'] = 'none';
    });
    $builder = ($this->builder)(FakeFakturoid::ACCOUNT);
    $context = new InvoiceContext(subjectId: $this->subjectId, now: new DateTimeImmutable('2026-12-08T10:00:00Z'), documentType: 'proforma',
        customId: 'evo:default:shop:order:1001:proforma', followupDocument: 'tax_document');

    $draft = $builder->build($this->connection, fakturoidOrder(['total' => 12100]), $context);

    expect($draft->payload['proforma_followup_document'])->toBe('tax_document')
        ->and($draft->payload['payment_method'])->toBe('bank');
});

it('refuses a listener that changes or adds the payment method of a proforma or an invoice', function (string $type) {
    $this->events = new Dispatcher(new Container());
    $this->events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $e) {
        $e->payload['payment_method'] = 'cash';
    });
    $builder = ($this->builder)(FakeFakturoid::ACCOUNT);
    $context = new InvoiceContext(subjectId: $this->subjectId, now: new DateTimeImmutable('2026-12-08T10:00:00Z'), paymentDate: new DateTimeImmutable('2026-12-08T09:00:00Z'),
        documentType: $type, followupDocument: $type === 'proforma' ? 'tax_document' : null);

    $error = fakturoidCatch(fn () => $builder->build($this->connection, fakturoidOrder(['total' => 12100]), $context));

    expect($error->errorCode)->toBe('PAYLOAD_HOOK_INVALID')
        ->and($error->getMessage())->toContain('changed payment_method');
})->with(['proforma', 'invoice']);
