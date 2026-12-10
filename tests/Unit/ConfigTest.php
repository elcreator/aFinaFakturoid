<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** The shipped defaults are spec §21, and hold no secret. */

it('ships the §21 defaults', function () {
    $config = require fakturoidPath('config/aFinaFakturoid.php');

    expect(array_keys($config))->toBe([
        'enabled', 'site', 'fakturoid', 'http', 'routing', 'orders', 'subjects', 'items', 'tax', 'rounding', 'currency', 'shipping',
        'invoice', 'payments', 'proforma', 'advance', 'refunds', 'peppol', 'poll', 'quota', 'operations', 'mcp',
    ])
        ->and($config['enabled'])->toBeTrue()
        ->and($config['site'])->toBe('default')
        ->and($config['fakturoid'])->toBe(['timezone' => 'Europe/Prague'])
        ->and($config['http'])->toBe(['timeout' => 30, 'connect_timeout' => 10, 'reserve' => 5, 'base_url' => null, 'allow_custom_base_url' => false, 'app_name' => 'aFinaFakturoid'])
        ->and($config['orders'])->toBe(['cancelled_statuses' => [], 'commerce_source' => null, 'cancel_reason' => ['en' => 'Order cancelled']])
        ->and($config['subjects'])->toBe(['mode' => 'per_customer', 'catch_all_subject_id' => null, 'update' => 'never', 'ares' => 'inherit', 'country_map' => []])
        ->and($config['items'])->toBe(['mode' => 'adhoc', 'require_inventory' => false, 'unit_name' => 'ks', 'discount_line_name' => ['en' => 'Discount']])
        // LB-CZ-VAT-RATES, LB-SK-VAT-RATES
        ->and($config['tax'])->toBe(['allowed_rates' => ['CZ' => ['0', '12', '21'], 'SK' => ['0', '5', '19', '23']], 'prices_include_tax_default' => null])
        ->and($config['rounding'])->toBe(['tolerance_minor' => 1, 'tolerance_max_minor' => 5, 'line_name' => ['en' => 'Rounding']])
        ->and($config['currency'])->toBe(['rate_source' => 'none', 'fixed' => []])
        ->and($config['invoice'])->toBe(['trigger' => 'on_payment', 'taxable_date' => 'payment_date', 'supply_statuses' => [], 'due_days' => 14,
            'note' => [], 'lock_after_paid' => false, 'cancel_mode' => 'correction'])
        ->and($config['payments'])->toBe(['thank_you_email' => false])
        ->and($config['proforma'])->toBe(['trigger' => 'manual', 'methods' => [], 'variable_symbol' => 'fakturoid', 'vs_search_verified' => false, 'due_days' => 7, 'email' => false, 'deposit_from_schedule' => false])
        ->and($config['advance'])->toBe(['scenario' => null, 'final_trigger' => 'on_status', 'document_deadlines' => [], 'deadline_alerts' => 'business', 'alert_days' => 3])
        ->and($config['refunds'])->toBe(['mode' => 'lines', 'line_name' => ['en' => 'Refund'], 'reason' => ['en' => 'Refund of a payment']])
        ->and($config['peppol'])->toBe(['supplier_sk_vat_payer' => null, 'excluded_scenarios' => [], 'block_on_unknown' => false, 'status_alert_days' => 2])
        ->and($config['poll'])->toBe(['min_minutes' => 5, 'budget_share' => 0.2])
        ->and($config['quota'])->toBe(['monthly' => 'auto', 'on_exhausted' => 'continue'])
        ->and($config['operations'])->toBe(['absent_margin_seconds' => 120])
        ->and($config['mcp'])->toBe(['enabled' => true, 'server' => null])
        ->and($config['routing'])->toBe(['rules' => []])
        ->and($config['shipping'])->toBe(['line_name' => []]);
});

it('holds no secret and no contact address', function () {
    $flat = json_encode(require fakturoidPath('config/aFinaFakturoid.php'));

    expect($flat)->not->toMatch('~secret|token|password|client_id|@~i');
});
