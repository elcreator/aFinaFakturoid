<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * aFinaFakturoid defaults, merged under `cms.settings.aFinaFakturoid`. Override them in
 * `core/custom/config/cms/settings/aFinaFakturoid.php`; one connection overrides them under its setting
 * `overrides`. Secrets never go here: client id, client secret and webhook token are connection credentials.
 */
return [
    // false: the package registers nothing in the kernel (no consumers, jobs, webhooks, connection kind, reviews, schedules).
    'enabled' => (bool) env('AFINAFAKTUROID_ENABLED', true),

    // Part of every custom_id the package writes: evo:<site>:<order source>:order:<id>.
    'site' => 'default',

    // The time zone Fakturoid dates (issued_on, paid_on, taxable dates) are written in.
    'fakturoid' => ['timezone' => 'Europe/Prague'],

    'http' => [
        'timeout' => 30,
        'connect_timeout' => 10,
        // At or below this many requests left in the window the client waits for the reset (up to 10 s) or defers.
        'reserve' => 5,
        // Only for the fake server; refused on live connections unless allow_custom_base_url is true.
        'base_url' => null,
        'allow_custom_base_url' => false,
        // User-Agent: "<app_name> (<connection contact email>)", required by Fakturoid.
        'app_name' => 'aFinaFakturoid',
    ],

    // Which connection takes an order when several are active in one environment.
    'routing' => ['rules' => []],

    // cancelled_statuses: the shop's own status codes of a cancelled order. 9 is sCommerce's; a list set here replaces the
    // default, and an explicit [] means no status cancels an order. Orders that had a status before it was listed go to a person.
    // commerce_source: the order source id of the shop, e.g. 'scommerce'; null takes orders of every source.
    // cancel_reason: the reason the full correction of a cancelled order states (LB-CZ-VAT-45-1), per invoice language.
    // cancel_payment_wait_days: how many days a cancelled order waits for a payment still open before a person decides;
    // a whole number from 1 up, anything else counts as 10. A Czech VAT payer has 15 days for the correction (LB-CZ-VAT-42).
    'orders' => ['cancelled_statuses' => [9], 'commerce_source' => null, 'cancel_reason' => ['en' => 'Order cancelled'], 'cancel_payment_wait_days' => 10],

    'subjects' => [
        'mode' => 'per_customer',           // per_customer|catch_all
        'catch_all_subject_id' => null,
        'update' => 'never',                // never|on_change
        'ares' => 'inherit',
        'country_map' => [],
    ],

    'items' => [
        'mode' => 'adhoc',                  // adhoc|sku|mapped
        'require_inventory' => false,
        'unit_name' => 'ks',
        'discount_line_name' => ['en' => 'Discount'],
    ],

    'tax' => [
        // Per country (LB-CZ-VAT-RATES, LB-SK-VAT-RATES); under OSS add the destination's rates too (e.g. 'DE' => ['0', '7', '19']).
        'allowed_rates' => ['CZ' => ['0', '12', '21'], 'SK' => ['0', '5', '19', '23']],
        // true or false when the shop does not say whether its prices include VAT; null refuses such orders.
        'prices_include_tax_default' => null,
    ],

    'rounding' => ['tolerance_minor' => 1, 'tolerance_max_minor' => 5, 'line_name' => ['en' => 'Rounding']],

    // none|fixed. fixed: units of the account currency per unit, e.g. ['EUR' => '25.10']; the accountant chooses.
    'currency' => ['rate_source' => 'none', 'fixed' => []],

    'shipping' => ['line_name' => []],

    'invoice' => [
        'trigger' => 'on_payment',          // on_payment|on_status|manual
        'taxable_date' => 'payment_date',
        'supply_statuses' => [],            // the shop's status codes
        'due_days' => 14,
        'note' => [],
        // Lock the invoice in Fakturoid once it is paid in full.
        'lock_after_paid' => false,
        // A cancelled order's unpaid invoice of a VAT payer: correction (a full correction, LB-CZ-VAT-42) or review (a
        // person decides). A non-payer's is cancelled (LB-CZ-VAT-NON-PAYER); documents are never deleted (LB-CZ-ACC-NO-DELETE).
        'cancel_mode' => 'correction',
        // With aFina 0.1.91+ none of the email settings here has an effect: aFina's E-mail tab decides. Before it,
        // true: Fakturoid emails each new invoice (a final invoice too) to its contact, once, with the account's own text.
        // Needs a paid plan. The same for proforma.email and refunds.email; documents issued before are never emailed.
        'email' => false,
    ],

    // Without effect since aFina 0.1.91 (see invoice.email).
    'payments' => ['thank_you_email' => false],

    'proforma' => [
        'trigger' => 'manual',
        'methods' => [],
        // fakturoid: the number Fakturoid gives. order: the order number when it is 1 to 10 digits, else fakturoid.
        'variable_symbol' => 'fakturoid',
        // order needs this true: Fakturoid documents no exact filter by variable symbol, and whether its full-text
        // search finds one is not verified (A.41). Until it is, order-mode proformas are refused (VS_CHECK_UNAVAILABLE).
        'vs_search_verified' => false,
        'due_days' => 7,
        'deposit_from_schedule' => false,
        'email' => false,
    ],

    'advance' => [
        // final_on_payment|tax_document|manual. null: final_on_payment for a non-VAT payer, tax_document for a VAT
        // payer with a Czech account, none (proformas refused) for a VAT payer elsewhere. The shop's accountant confirms it.
        'scenario' => null,
        'final_trigger' => 'on_status',
        // Deadline of a tax document for a received payment, by the account's country, over the built-in rules
        // (Advances::DEADLINES), dated by the day of receipt: CZ 15 days (LB-CZ-VAT-28-8); SK 15 days or the month end,
        // the later, before 2027 (LB-SK-VAT-73-1B), 15 days from 2027 (LB-SK-VAT-85O-6), 10 days from 2030-07-01
        // (LB-SK-VAT-73-2030); none elsewhere. An override applies to every day: e.g. ['DE' => ['days' => 10]],
        // ['SK' => ['days' => 15, 'or_month_end' => true]]; a country set to null has no deadline. See docs/legal-basis.md.
        'document_deadlines' => [],
        // business: DUE/OVERDUE alerts only for a business buyer (IČO, DIČ or VAT id, or marked a company), as the duty
        // covers supplies to businesses (LB-CZ-VAT-28-1D, LB-SK-VAT-72); all: for every buyer. Both settings also drive
        // the alerts on refunds still to be corrected (RefundDeadlines: LB-CZ-VAT-42, LB-SK-VAT-73-1E).
        'deadline_alerts' => 'business',
        'alert_days' => 3,
    ],

    'refunds' => [
        // lines: the refunded order lines when the refund names them (aFina sends none yet), else one line; single_line:
        // always one line at the invoice's single VAT rate (several rates: REFUND_MIXED_RATES).
        'mode' => 'lines',
        'line_name' => ['en' => 'Refund'],
        // The reason a correction states (LB-CZ-VAT-45-1), per invoice language.
        'reason' => ['en' => 'Refund of a payment'],
        // Emails every correction, also a cancelled order's (see invoice.email).
        'email' => false,
    ],

    'poll' => ['min_minutes' => 5, 'budget_share' => 0.2],

    // monthly: auto reads the account's api_calls_limit; on_exhausted: continue|defer.
    'quota' => ['monthly' => 'auto', 'on_exhausted' => 'continue'],

    'operations' => ['absent_margin_seconds' => 120],

    // The fakturoid.* tools of eMCP (evolution-cms/emcp), when it is installed. server: null is aFina's MCP server.
    'mcp' => ['enabled' => true, 'server' => null],
];
