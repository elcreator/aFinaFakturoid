<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const FAKTUROID_TABLES = ['fakturoid_advances', 'fakturoid_payment_intents', 'fakturoid_quota', 'fakturoid_reviews'];

beforeEach(function () {
    $this->app = fakturoidBoot(migrate: false);

    foreach (fakturoidMigrations('aFina') as $file) {
        (require $file)->up();
    }

    $this->migration = fn () => require fakturoidPath('database/migrations/2026_12_08_100001_create_fakturoid_tables.php');
});

/** @return list<string> */
function fakturoidTablesNow(): array
{
    return array_map(static fn ($row) => $row->name, DB::select("select name from sqlite_master where type = 'table' and name like 'fakturoid_%' order by name"));
}

function fakturoidReview(array $override = []): array
{
    return $override + [
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001',
        'environment' => 'live',
        'code' => 'SUBJECT_AMBIGUOUS',
        'subject_key' => 'order:813',
        'details' => '{"candidates":2}',
        'created_at' => '2026-12-08 10:00:00',
        'updated_at' => '2026-12-08 10:00:00',
    ];
}

it('ships the table migration and the quota warning day, and creates the four §22 tables with their columns', function () {
    expect(array_map('basename', fakturoidMigrations()))->toBe([
        '2026_12_08_100001_create_fakturoid_tables.php',
        '2026_12_08_100002_add_fakturoid_quota_warned_on.php',
        '2026_12_08_100003_create_fakturoid_oauth_states.php',
        '2026_12_08_100004_drop_fakturoid_oauth_states.php',
        '2026_12_08_100005_add_fakturoid_payment_intents_finance_payment.php',
        '2026_12_08_100006_create_fakturoid_locks.php',
        '2026_12_08_100007_create_fakturoid_documents.php',
        '2026_12_08_100008_add_fakturoid_payment_intents_sent_at.php',
        '2026_12_08_100009_create_fakturoid_issue_intents.php',
        '2026_12_08_100010_add_fakturoid_advances_tracking.php',
        '2026_12_08_100011_create_fakturoid_refunds.php',
        '2026_12_08_100012_add_fakturoid_refunds_review_id.php',
        '2026_12_08_100013_link_fakturoid_refunds_legacy_reviews.php',
        '2026_12_08_100014_add_fakturoid_refunds_resolution.php',
        '2026_12_08_100015_add_fakturoid_payment_intents_event_id.php',
        '2026_12_08_100016_add_fakturoid_refunds_split.php',
        '2026_12_10_200001_unlink_fakturoid_refunds_ambiguous_reviews.php',
        '2026_12_11_100001_add_fakturoid_refunds_decision.php',
        '2026_12_11_100002_create_fakturoid_subject_updates.php',
        '2026_12_14_100001_add_fakturoid_subject_updates_claim.php',
        '2026_12_19_100001_create_fakturoid_cancellation_waits.php',
        '2026_12_21_100001_add_fakturoid_refunds_allocation.php',
        '2026_12_22_100001_add_fakturoid_advances_ledger_movement.php',
        '2026_12_22_100002_add_fakturoid_payment_intents_export_unended.php',
        '2026_12_22_100003_split_fakturoid_refunds_allocation_decision.php',
        '2026_12_24_100001_add_fakturoid_advances_day_changed.php',
        '2026_12_28_100001_add_fakturoid_event_times.php',
    ]);

    ($this->migration)()->up();

    expect(fakturoidTablesNow())->toBe(FAKTUROID_TABLES)
        ->and(Schema::getColumnListing('fakturoid_quota'))->toEqualCanonicalizing(['id', 'connection_id', 'month', 'used', 'limit', 'synced_at'])
        ->and(Schema::getColumnListing('fakturoid_advances'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'order_local_id', 'commerce_source', 'proforma_id', 'payment_id', 'amount_minor',
            'currency', 'received_on', 'due_on', 'capture_ref', 'tax_document_id', 'status', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('fakturoid_reviews'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'code', 'subject_key', 'details', 'count', 'status', 'open_marker',
            'resolved_by', 'reason', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('fakturoid_payment_intents'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'document_id', 'amount_minor', 'currency', 'paid_on', 'fact_ref', 'operation_key',
            'payment_id', 'status', 'created_at', 'updated_at',
        ]);
});

it('creates the named lock table, harmlessly twice and reversibly', function () {
    $locks = fn () => require fakturoidPath('database/migrations/2026_12_08_100006_create_fakturoid_locks.php');

    $locks()->up();
    $locks()->up();
    $columns = Schema::getColumnListing('fakturoid_locks');
    $locks()->down();

    expect($columns)->toEqualCanonicalizing(['name', 'created_at'])
        ->and(Schema::hasTable('fakturoid_locks'))->toBeFalse();
});

it('creates the table of begun cancellations, harmlessly twice and reversibly', function () {
    $waits = fn () => require fakturoidPath('database/migrations/2026_12_19_100001_create_fakturoid_cancellation_waits.php');

    $waits()->up();
    $waits()->up();
    $columns = Schema::getColumnListing('fakturoid_cancellation_waits');
    $waits()->down();

    expect($columns)->toEqualCanonicalizing(['id', 'connection_id', 'order_source', 'order_local_id', 'cancelled_at', 'waiting_since'])
        ->and(Schema::hasTable('fakturoid_cancellation_waits'))->toBeFalse();
});

it('creates the document sync table without buyer data, harmlessly twice and reversibly', function () {
    $documents = fn () => require fakturoidPath('database/migrations/2026_12_08_100007_create_fakturoid_documents.php');

    $documents()->up();
    $documents()->up();
    $columns = Schema::getColumnListing('fakturoid_documents');
    $row = ['connection_id' => 'c1', 'invoice_id' => 7, 'role' => 'invoice', 'order_local_id' => '813'];
    DB::table('fakturoid_documents')->insert($row);
    $duplicate = fn () => DB::table('fakturoid_documents')->insert($row);

    expect($duplicate)->toThrow(QueryException::class);

    $documents()->down();

    expect($columns)->toEqualCanonicalizing([
        'id', 'connection_id', 'environment', 'invoice_id', 'role', 'order_source', 'order_local_id', 'document_id', 'status', 'content_hash',
        'paid_on', 'sent_at', 'cancelled_at', 'payments', 'remote_updated_at', 'synced_at', 'checked_at', 'created_at', 'updated_at',
    ])->and(Schema::hasTable('fakturoid_documents'))->toBeFalse();
});

it('adds the Finance payment to payment intents, harmlessly twice and reversibly', function () {
    $finance = fn () => require fakturoidPath('database/migrations/2026_12_08_100005_add_fakturoid_payment_intents_finance_payment.php');
    ($this->migration)()->up();

    $finance()->up();
    $finance()->up();
    $added = Schema::hasColumn('fakturoid_payment_intents', 'finance_payment_id');
    $finance()->down();

    expect($added)->toBeTrue()
        ->and(Schema::hasColumn('fakturoid_payment_intents', 'finance_payment_id'))->toBeFalse();
});

it('adds the opening event to payment intents, harmlessly twice and reversibly', function () {
    $event = fn () => require fakturoidPath('database/migrations/2026_12_08_100015_add_fakturoid_payment_intents_event_id.php');
    ($this->migration)()->up();

    $event()->up();
    $event()->up();
    $added = Schema::hasColumn('fakturoid_payment_intents', 'event_id');
    $event()->down();
    $event()->down();

    expect($added)->toBeTrue()
        ->and(Schema::hasColumn('fakturoid_payment_intents', 'event_id'))->toBeFalse();
});

it('adds the send times to payment intents, harmlessly twice and reversibly', function () {
    $sent = fn () => require fakturoidPath('database/migrations/2026_12_08_100008_add_fakturoid_payment_intents_sent_at.php');
    ($this->migration)()->up();

    $sent()->up();
    $sent()->up();
    $added = Schema::hasColumn('fakturoid_payment_intents', 'first_sent_at') && Schema::hasColumn('fakturoid_payment_intents', 'sent_at');
    $sent()->down();

    expect($added)->toBeTrue()
        ->and(Schema::hasColumn('fakturoid_payment_intents', 'sent_at'))->toBeFalse()
        ->and(Schema::hasColumn('fakturoid_payment_intents', 'first_sent_at'))->toBeFalse();
});

it('creates the issue intents table once, with one intent per connection and operation key, reversibly', function () {
    $intents = fn () => require fakturoidPath('database/migrations/2026_12_08_100009_create_fakturoid_issue_intents.php');
    $intents()->up();
    $intents()->up();
    $row = ['connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'order_source' => 'shop', 'order_local_id' => '813',
        'document_type' => 'proforma', 'operation_key' => 'afinafakturoid/c/proforma.create/order-shop-813/1', 'custom_id' => 'evo:default:shop:order:813:proforma'];
    DB::table('fakturoid_issue_intents')->insert($row);

    expect(Schema::getColumnListing('fakturoid_issue_intents'))->toEqualCanonicalizing([
        'id', 'connection_id', 'environment', 'order_source', 'order_local_id', 'document_type', 'operation_key', 'custom_id', 'status', 'variable_symbol',
        'total_minor', 'currency', 'terms', 'document_id', 'issued_variable_symbol', 'trigger', 'actor', 'first_sent_at', 'sent_at',
        'changed_fields', 'held_fingerprint', 'hold_review_id', 'accepted_fingerprint', 'created_at', 'updated_at',
    ])
        ->and(fn () => DB::table('fakturoid_issue_intents')->insert($row))->toThrow(QueryException::class)
        ->and(DB::table('fakturoid_issue_intents')->value('status'))->toBe('pending');

    $intents()->down();

    expect(Schema::hasTable('fakturoid_issue_intents'))->toBeFalse();
});

it('adds the warning day and the estimate columns to the quota table, harmlessly twice and reversibly', function () {
    $warned = fn () => require fakturoidPath('database/migrations/2026_12_08_100002_add_fakturoid_quota_warned_on.php');
    $warned()->up();

    expect(fakturoidTablesNow())->toBe([]);

    ($this->migration)()->up();
    $warned()->up();
    $warned()->up();

    expect(Schema::getColumnListing('fakturoid_quota'))->toEqualCanonicalizing(['id', 'connection_id', 'month', 'used', 'limit', 'synced_at', 'warned_on', 'local_used', 'since_sync']);

    $warned()->down();
    $warned()->down();

    expect(Schema::getColumnListing('fakturoid_quota'))->toEqualCanonicalizing(['id', 'connection_id', 'month', 'used', 'limit', 'synced_at']);
});

it('creates the OAuth state table with one row per state hash, harmlessly twice and reversibly', function () {
    $states = fn () => require fakturoidPath('database/migrations/2026_12_08_100003_create_fakturoid_oauth_states.php');
    $states()->up();
    $states()->up();
    $row = ['state_hash' => str_repeat('a', 64), 'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'user_id' => 1,
        'redirect_uri' => 'https://shop.example.test/manager/cb', 'expires_at' => '2026-12-08 10:10:00', 'created_at' => '2026-12-08 10:00:00'];
    DB::table('fakturoid_oauth_states')->insert($row);

    expect(Schema::getColumnListing('fakturoid_oauth_states'))->toEqualCanonicalizing(['id', 'state_hash', 'connection_id', 'user_id', 'redirect_uri', 'expires_at', 'consumed_at', 'created_at'])
        ->and(fn () => DB::table('fakturoid_oauth_states')->insert($row))->toThrow(QueryException::class);

    $states()->down();

    expect(Schema::hasTable('fakturoid_oauth_states'))->toBeFalse();
});

it('drops the OAuth state table for the kernel\'s, harmlessly twice and reversibly', function () {
    $states = fn () => require fakturoidPath('database/migrations/2026_12_08_100003_create_fakturoid_oauth_states.php');
    $drop = fn () => require fakturoidPath('database/migrations/2026_12_08_100004_drop_fakturoid_oauth_states.php');
    $states()->up();
    $drop()->up();
    $drop()->up();

    expect(Schema::hasTable('fakturoid_oauth_states'))->toBeFalse();

    $drop()->down();
    $drop()->down();

    expect(Schema::getColumnListing('fakturoid_oauth_states'))->toEqualCanonicalizing(['id', 'state_hash', 'connection_id', 'user_id', 'redirect_uri', 'expires_at', 'consumed_at', 'created_at']);
});

it('leaves no package OAuth state table after every migration, the kernel\'s holds the states', function () {
    fakturoidBoot();

    expect(Schema::hasTable('fakturoid_oauth_states'))->toBeFalse()
        ->and(Schema::hasTable(\Elcreator\aFina\Connections\OAuth\OAuthStates::TABLE))->toBeTrue();
});

it('holds no column for personal data', function () {
    ($this->migration)()->up();

    foreach (FAKTUROID_TABLES as $table) {
        expect(preg_grep('~name|email|phone|address|street|city|ico|vat|registration~i', Schema::getColumnListing($table)))->toBe([]);
    }
});

it('is harmless to run twice and reversible', function () {
    ($this->migration)()->up();
    DB::table('fakturoid_quota')->insert(['connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'month' => '2026-12', 'used' => 7]);

    ($this->migration)()->up();

    expect(DB::table('fakturoid_quota')->value('used'))->toBe(7);

    ($this->migration)()->down();

    expect(fakturoidTablesNow())->toBe([])
        ->and(Schema::hasTable('afina_connections'))->toBeTrue();

    ($this->migration)()->down();
    ($this->migration)()->up();

    expect(fakturoidTablesNow())->toBe(FAKTUROID_TABLES);
});

it('keeps one quota row per connection and month', function () {
    ($this->migration)()->up();
    $row = ['connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'month' => '2026-12'];
    DB::table('fakturoid_quota')->insert($row);
    DB::table('fakturoid_quota')->insert(['month' => '2027-01'] + $row);

    expect(fn () => DB::table('fakturoid_quota')->insert($row))->toThrow(QueryException::class);
});

it('allows one open review item per connection, code and subject, and any number of closed ones', function () {
    ($this->migration)()->up();
    DB::table('fakturoid_reviews')->insert(fakturoidReview());

    expect(fn () => DB::table('fakturoid_reviews')->insert(fakturoidReview()))->toThrow(QueryException::class);

    DB::table('fakturoid_reviews')->update(['status' => 'resolved', 'open_marker' => null]);
    DB::table('fakturoid_reviews')->insert(fakturoidReview(['status' => 'dismissed', 'open_marker' => null]));
    DB::table('fakturoid_reviews')->insert(fakturoidReview());
    DB::table('fakturoid_reviews')->insert(fakturoidReview(['subject_key' => 'order:814']));

    expect(DB::table('fakturoid_reviews')->count())->toBe(4)
        ->and(DB::table('fakturoid_reviews')->where('status', 'open')->count())->toBe(2)
        ->and(DB::table('fakturoid_reviews')->where('subject_key', 'order:813')->where('status', 'open')->value('count'))->toBe(1);
});

it('keeps one advance per Fakturoid payment and one payment intent per operation key', function () {
    ($this->migration)()->up();
    $advance = [
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'order_local_id' => '813',
        'commerce_source' => 'shop', 'proforma_id' => 101, 'payment_id' => 501, 'amount_minor' => 12100, 'currency' => 'CZK',
        'received_on' => '2026-12-08', 'due_on' => '2026-12-23', 'status' => 'received',
    ];
    $intent = [
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'document_id' => 101, 'amount_minor' => 12100,
        'currency' => 'CZK', 'paid_on' => '2026-12-08', 'fact_ref' => 'fact:1', 'operation_key' => 'afinafakturoid/c/payment.create/101',
    ];
    DB::table('fakturoid_advances')->insert($advance);
    DB::table('fakturoid_payment_intents')->insert($intent);

    expect(fn () => DB::table('fakturoid_advances')->insert($advance))->toThrow(QueryException::class)
        ->and(fn () => DB::table('fakturoid_payment_intents')->insert($intent))->toThrow(QueryException::class)
        ->and(DB::table('fakturoid_payment_intents')->value('status'))->toBe('pending');
});

it('adds the FK08 tracking of advances, a deadline that may be unknown, harmlessly twice and reversibly', function () {
    ($this->migration)()->up();
    $tracking = fn () => require fakturoidPath('database/migrations/2026_12_08_100010_add_fakturoid_advances_tracking.php');

    $tracking()->up();
    $tracking()->up();
    DB::table('fakturoid_advances')->insert([
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'order_local_id' => '813', 'commerce_source' => 'shop',
        'proforma_id' => 101, 'payment_id' => 501, 'amount_minor' => 12100, 'currency' => 'EUR', 'received_on' => '2026-12-08', 'due_on' => null,
        'status' => 'awaiting_document',
    ]);
    $columns = Schema::getColumnListing('fakturoid_advances');
    $row = DB::table('fakturoid_advances')->first();
    $tracking()->down();

    expect($columns)->toContain('origin', 'scenario', 'ledger_kind', 'capture_status', 'hold_reason', 'hold_review_id', 'held_fingerprint', 'accepted_fingerprint', 'business_buyer', 'alerted', 'late_issue_at')
        ->and($row->origin)->toBe('bank')
        ->and($row->business_buyer)->toBeNull()
        ->and($row->late_issue_at)->toBeNull()
        ->and($row->due_on)->toBeNull()
        ->and(Schema::hasColumn('fakturoid_advances', 'origin'))->toBeFalse()
        ->and(Schema::hasColumn('fakturoid_advances', 'business_buyer'))->toBeFalse();
});

it('creates the refunds table with one row per connection and refund fact, without personal data, harmlessly twice and reversibly', function () {
    $refunds = fn () => require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php');
    $refunds()->up();
    $refunds()->up();
    $row = ['connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'order_local_id' => '1001', 'fact_ref' => 'refund-1', 'amount_minor' => 2100, 'currency' => 'CZK',
        'refunded_on' => '2026-12-08'];
    DB::table('fakturoid_refunds')->insert($row);

    expect(Schema::getColumnListing('fakturoid_refunds'))->toEqualCanonicalizing([
        'id', 'connection_id', 'environment', 'order_source', 'order_local_id', 'fact_ref', 'refund_id', 'amount_minor', 'currency', 'refunded_on', 'due_on',
        'business_buyer', 'status', 'invoice_id', 'correction_id', 'review_code', 'alerted', 'manual', 'reason', 'created_at', 'updated_at',
    ])
        ->and(preg_grep('~name|email|phone|address|street|city|ico|vat|registration~i', Schema::getColumnListing('fakturoid_refunds')))->toBe([])
        ->and(fn () => DB::table('fakturoid_refunds')->insert($row))->toThrow(QueryException::class)
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('pending');

    $refunds()->down();

    expect(Schema::hasTable('fakturoid_refunds'))->toBeFalse();
});

it('links a refund to its review item, harmlessly twice and reversibly', function () {
    $refunds = fn () => require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php');
    $link = fn () => require fakturoidPath('database/migrations/2026_12_08_100012_add_fakturoid_refunds_review_id.php');
    $refunds()->up();
    $link()->up();
    $link()->up();
    $added = Schema::hasColumn('fakturoid_refunds', 'review_id');
    $link()->down();
    $link()->down();

    expect($added)->toBeTrue()
        ->and(Schema::hasColumn('fakturoid_refunds', 'review_id'))->toBeFalse()
        ->and(Schema::hasColumn('fakturoid_refunds', 'review_code'))->toBeTrue();
});

it('adds who resolved a refund by hand, when and why, harmlessly twice and reversibly', function () {
    (require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php'))->up();
    $resolution = fn () => require fakturoidPath('database/migrations/2026_12_08_100014_add_fakturoid_refunds_resolution.php');
    $resolution()->up();
    $resolution()->up();
    $columns = Schema::getColumnListing('fakturoid_refunds');
    $resolution()->down();
    $resolution()->down();

    expect($columns)->toContain('resolution_reason', 'resolved_by', 'resolved_at')
        ->and(Schema::hasColumn('fakturoid_refunds', 'resolution_reason'))->toBeFalse()
        ->and(Schema::hasColumn('fakturoid_refunds', 'resolved_at'))->toBeFalse();
});

it('keys refund rows of one order of several apart from single-order ones, harmlessly twice and reversibly', function () {
    (require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php'))->up();
    $split = fn () => require fakturoidPath('database/migrations/2026_12_08_100016_add_fakturoid_refunds_split.php');
    $split()->up();
    $split()->up();
    $row = fn (bool $split) => DB::table('fakturoid_refunds')->insert(['connection_id' => 'c1', 'order_source' => 'shop', 'order_local_id' => '1', 'fact_ref' => 'f/shop/1',
        'split' => $split, 'amount_minor' => 100, 'currency' => 'CZK', 'refunded_on' => '2026-12-08', 'status' => 'pending']);
    $row(false);
    $row(true);
    $twice = fn () => $row(true);

    expect($twice)->toThrow(\Illuminate\Database\QueryException::class)
        ->and(DB::table('fakturoid_refunds')->count())->toBe(2);

    DB::table('fakturoid_refunds')->where('split', true)->delete();
    $split()->down();
    $split()->down();

    expect(Schema::hasColumn('fakturoid_refunds', 'split'))->toBeFalse();
});

it('refuses to roll the split refund key back while a split and a single-order row share a ref, changing nothing', function () {
    (require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php'))->up();
    $split = fn () => require fakturoidPath('database/migrations/2026_12_08_100016_add_fakturoid_refunds_split.php');
    $split()->up();
    $row = fn (bool $split) => DB::table('fakturoid_refunds')->insert(['connection_id' => 'c1', 'order_source' => 'shop', 'order_local_id' => '1', 'fact_ref' => 'f/shop/1',
        'split' => $split, 'amount_minor' => 100, 'currency' => 'CZK', 'refunded_on' => '2026-12-08', 'status' => 'pending']);
    $row(false);
    $row(true);

    expect(fn () => $split()->down())->toThrow(\RuntimeException::class, 'f/shop/1')
        ->and(Schema::hasColumn('fakturoid_refunds', 'split'))->toBeTrue()
        ->and(fn () => $row(true))->toThrow(\Illuminate\Database\QueryException::class);
});

it('links a refund under review from before its link to its item only where that is unambiguous, harmlessly twice', function () {
    ($this->migration)()->up();
    (require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php'))->up();
    (require fakturoidPath('database/migrations/2026_12_08_100012_add_fakturoid_refunds_review_id.php'))->up();
    $conn = '0192a4f0-7c1e-7d3a-9b1e-000000000001';
    $row = fn (string $fact, string $order, string $at, string $code = 'REFUND_ON_ADVANCE') => DB::table('fakturoid_refunds')->insertGetId([
        'connection_id' => $conn, 'order_source' => 'shop', 'order_local_id' => $order, 'fact_ref' => $fact, 'amount_minor' => 100, 'currency' => 'CZK',
        'refunded_on' => '2026-12-08', 'status' => 'review', 'review_code' => $code, 'created_at' => $at, 'updated_at' => $at]);
    $item = fn (string $order, string $at, string $status = 'open', string $code = 'REFUND_ON_ADVANCE') => DB::table('fakturoid_reviews')->insertGetId(fakturoidReview([
        'code' => $code, 'subject_key' => "order:shop:{$order}", 'created_at' => $at, 'updated_at' => $at, 'status' => $status, 'open_marker' => $status === 'open' ? true : null]));
    // One row, one item since it: linked, even closed.
    $single = $row('f1', '1', '2026-12-08 10:00:00');
    $singleItem = $item('1', '2026-12-08 10:00:01', 'resolved');
    $item('1', '2026-12-07 10:00:00', 'resolved');
    // Two rows of one order and code, one item: neither.
    $shared1 = $row('f2', '2', '2026-12-08 10:00:00');
    $shared2 = $row('f3', '2', '2026-12-08 10:00:00');
    $item('2', '2026-12-08 10:00:05');
    // One row, two items since it: none.
    $two = $row('f4', '3', '2026-12-08 10:00:00');
    $item('3', '2026-12-08 10:00:05', 'resolved');
    $item('3', '2026-12-08 10:00:06');
    // An earlier refund's item in the row's own second may not be its own: left to the operator.
    $sameSecond = $row('f5', '4', '2026-12-08 10:00:00');
    $item('4', '2026-12-08 10:00:00', 'resolved');
    // A later row's item in its own second may be its own, so an earlier row of the order may not take it.
    $earlier = $row('f6', '5', '2026-12-08 10:00:00');
    $later = $row('f7', '5', '2026-12-08 10:00:05');
    $item('5', '2026-12-08 10:00:05');
    // One item in the row's second and one after it: not a sole candidate.
    $mixed = $row('f8', '6', '2026-12-08 10:00:00');
    $item('6', '2026-12-08 10:00:00', 'resolved');
    $item('6', '2026-12-08 10:00:07');
    $backfill = fn () => require fakturoidPath('database/migrations/2026_12_08_100013_link_fakturoid_refunds_legacy_reviews.php');
    $backfill()->up();
    $backfill()->up();
    $links = DB::table('fakturoid_refunds')->orderBy('id')->pluck('review_id', 'id')->map(fn ($id) => $id === null ? null : (int) $id)->all();

    expect($links)->toBe([$single => $singleItem, $shared1 => null, $shared2 => null, $two => null, $sameSecond => null, $earlier => null, $later => null, $mixed => null]);
});

it('removes the links the first backfill made where they were not unambiguous, and keeps the rest, harmlessly twice', function () {
    ($this->migration)()->up();
    (require fakturoidPath('database/migrations/2026_12_08_100011_create_fakturoid_refunds.php'))->up();
    (require fakturoidPath('database/migrations/2026_12_08_100012_add_fakturoid_refunds_review_id.php'))->up();
    $conn = '0192a4f0-7c1e-7d3a-9b1e-000000000001';
    $item = fn (string $subject, string $at, string $code = 'REFUND_ON_ADVANCE') => DB::table('fakturoid_reviews')->insertGetId(fakturoidReview([
        'code' => $code, 'subject_key' => $subject, 'created_at' => $at, 'updated_at' => $at, 'status' => 'resolved', 'open_marker' => null]));
    // The state the first backfill (items since the row's second, claimed by unlinked rows only) left behind.
    $row = fn (string $fact, string $order, string $at, ?int $review, string $status = 'review', string $code = 'REFUND_ON_ADVANCE') => DB::table('fakturoid_refunds')->insertGetId([
        'connection_id' => $conn, 'order_source' => 'shop', 'order_local_id' => $order, 'fact_ref' => $fact, 'amount_minor' => 100, 'currency' => 'CZK',
        'refunded_on' => '2026-12-08', 'status' => $status, 'review_code' => $code, 'review_id' => $review, 'created_at' => $at, 'updated_at' => $at]);
    // Sole item after the row's second, no other claimant: kept.
    $good = $row('f1', '1', '2026-12-08 10:00:00', $item('order:shop:1', '2026-12-08 10:00:01'));
    // An item in the row's own second may be an earlier refund's: removed.
    $sameSecond = $row('f2', '2', '2026-12-08 10:00:00', $item('order:shop:2', '2026-12-08 10:00:00'));
    // A later row's item in its own second, taken by the earlier row (the later one linked too): removed.
    $later = $item('order:shop:3', '2026-12-08 10:00:05');
    $earlier = $row('f3', '3', '2026-12-08 10:00:00', $later);
    $laterRow = $row('f4', '3', '2026-12-08 10:00:05', null);
    // Another refund of the order, since resolved by hand, may own the item: removed.
    $contested = $row('f5', '4', '2026-12-08 10:00:00', $item('order:shop:4', '2026-12-08 10:00:09'));
    $row('f6', '4', '2026-12-08 10:00:02', null, 'resolved');
    // A refund's own item, and an order's item linked to a corrected refund: not the backfill's, kept.
    $ownRow = $row('f7', '5', '2026-12-08 10:00:00', null);
    $ownItem = $item("fakturoid_refund:{$ownRow}", '2026-12-08 10:00:00');
    DB::table('fakturoid_refunds')->where('id', $ownRow)->update(['review_id' => $ownItem]);
    $total = $item('order:shop:6', '2026-12-08 10:00:00', 'CORRECTION_TOTAL_MISMATCH');
    $corrected = $row('f8', '6', '2026-12-08 10:00:00', $total, 'corrected', 'CORRECTION_TOTAL_MISMATCH');
    // A refund of the order linked to its own item is no claimant.
    $alone = $row('f9', '7', '2026-12-08 10:00:00', $item('order:shop:7', '2026-12-08 10:00:03'));
    $ownOther = $row('f10', '7', '2026-12-08 10:00:01', null);
    $ownOtherItem = $item("fakturoid_refund:{$ownOther}", '2026-12-08 10:00:01');
    DB::table('fakturoid_refunds')->where('id', $ownOther)->update(['review_id' => $ownOtherItem]);
    $goodItem = (int) DB::table('fakturoid_refunds')->where('id', $good)->value('review_id');
    $aloneItem = (int) DB::table('fakturoid_refunds')->where('id', $alone)->value('review_id');
    $repair = fn () => require fakturoidPath('database/migrations/2026_12_10_200001_unlink_fakturoid_refunds_ambiguous_reviews.php');
    DB::table('fakturoid_refunds')->whereIn('id', [$sameSecond, $good])->update(['alerted' => 'due']);
    $repair()->up();
    $repair()->up();
    // An unlinked row is alerted again (with the manual action); a row that keeps its link keeps its marker.
    expect(DB::table('fakturoid_refunds')->whereIn('id', [$sameSecond, $good])->orderBy('id')->pluck('alerted', 'id')->all())->toBe([$good => 'due', $sameSecond => null]);
    $links = DB::table('fakturoid_refunds')->whereIn('id', [$good, $sameSecond, $earlier, $laterRow, $contested, $ownRow, $corrected, $alone])
        ->orderBy('id')->pluck('review_id', 'id')->map(fn ($id) => $id === null ? null : (int) $id)->all();

    expect($links)->toBe([$good => $goodItem, $sameSecond => null, $earlier => null, $laterRow => null, $contested => null, $ownRow => $ownItem,
        $corrected => $total, $alone => $aloneItem]);
});

it('adds and drops fakturoid_refunds.decision, idempotently', function () {
    $decision = fn () => require fakturoidPath('database/migrations/2026_12_11_100001_add_fakturoid_refunds_decision.php');

    foreach (fakturoidMigrations() as $file) {
        (require $file)->up();
    }

    $decision()->up();
    $has = \Illuminate\Support\Facades\Schema::hasColumn('fakturoid_refunds', 'decision');
    $decision()->down();
    $decision()->down();
    $dropped = !\Illuminate\Support\Facades\Schema::hasColumn('fakturoid_refunds', 'decision');
    $decision()->up();

    expect($has)->toBeTrue()->and($dropped)->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('fakturoid_refunds', 'decision'))->toBeTrue();
});

it('keeps a refund\'s split apart from its decision, and every row its meaning', function () {
    foreach (fakturoidMigrations() as $file) {
        if (!str_contains($file, 'split_fakturoid_refunds_allocation_decision')) {
            (require $file)->up();
        }
    }

    $split = fn () => require fakturoidPath('database/migrations/2026_12_22_100003_split_fakturoid_refunds_allocation_decision.php');
    $row = fn (string $fact, ?string $decision, ?string $allocation) => DB::table('fakturoid_refunds')->insertGetId(['connection_id' => 'c', 'environment' => 'live',
        'order_source' => 'shop', 'order_local_id' => '1001', 'fact_ref' => $fact, 'refund_id' => $fact, 'amount_minor' => 100, 'currency' => 'CZK', 'refunded_on' => '2026-12-08',
        'status' => 'pending', 'decision' => $decision, 'allocation' => $allocation, 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);
    $ids = [$row('allocated', 'allocated', '{"amounts":{"2":100}}'), $row('asked-again', null, '{"amounts":{"2":50}}'), $row('both', 'both_real', null),
        $row('both-stale', 'both_real', '{"amounts":{"2":50}}'), $row('adopted', 'adopted', null)];
    $state = fn () => DB::table('fakturoid_refunds')->whereIn('id', $ids)->orderBy('id')->get(['decision', 'allocation'])
        ->map(fn ($r) => [$r->decision, $r->allocation])->all();

    $split()->up();
    $up = $state();
    $split()->down();

    expect($up)->toBe([[null, '{"amounts":{"2":100}}'], [null, null], ['both_real', null], ['both_real', null], ['adopted', null]])
        ->and($state())->toBe([['allocated', '{"amounts":{"2":100}}'], [null, null], ['both_real', null], ['both_real', null], ['adopted', null]]);
});

it('adds and drops the claim columns of fakturoid_subject_updates, idempotently', function () {
    $claim = fn () => require fakturoidPath('database/migrations/2026_12_14_100001_add_fakturoid_subject_updates_claim.php');

    foreach (fakturoidMigrations() as $file) {
        (require $file)->up();
    }

    $claim()->up();
    $columns = Schema::getColumnListing('fakturoid_subject_updates');
    $claim()->down();
    $claim()->down();
    $dropped = Schema::getColumnListing('fakturoid_subject_updates');
    $claim()->up();

    expect($columns)->toEqualCanonicalizing(['connection_id', 'environment', 'subject_id', 'data_hash', 'sequence', 'updated_at', 'pending_hash', 'claimed_until', 'claim_token'])
        ->and($dropped)->toEqualCanonicalizing(['connection_id', 'environment', 'subject_id', 'data_hash', 'sequence', 'updated_at'])
        ->and(Schema::hasColumn('fakturoid_subject_updates', 'claimed_until'))->toBeTrue();

    // A table that got the columns before the token was added.
    Schema::table('fakturoid_subject_updates', fn ($table) => $table->dropColumn('claim_token'));
    $claim()->up();

    expect(Schema::hasColumn('fakturoid_subject_updates', 'claim_token'))->toBeTrue();
});

it('adds and drops fakturoid_advances.ledger_movement, wide enough for a uuid, idempotently', function () {
    $movement = fn () => require fakturoidPath('database/migrations/2026_12_22_100001_add_fakturoid_advances_ledger_movement.php');

    foreach (fakturoidMigrations() as $file) {
        (require $file)->up();
    }

    $movement()->up();
    $uuid = '0192a4f0-7c1e-7d3a-9b1e-0000000000aa';
    DB::table('fakturoid_advances')->insert([
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'order_local_id' => '813', 'commerce_source' => 'shop',
        'proforma_id' => 101, 'payment_id' => 501, 'amount_minor' => 12100, 'currency' => 'EUR', 'status' => 'awaiting_document', 'ledger_movement' => $uuid,
    ]);
    $stored = DB::table('fakturoid_advances')->value('ledger_movement');
    $movement()->down();
    $movement()->down();
    $dropped = !Schema::hasColumn('fakturoid_advances', 'ledger_movement');
    $movement()->up();

    expect(strlen($uuid))->toBe(36)
        ->and($stored)->toBe($uuid)
        ->and($dropped)->toBeTrue()
        ->and(Schema::hasColumn('fakturoid_advances', 'ledger_movement'))->toBeTrue();
});

it('adds and drops fakturoid_advances.day_changed idempotently, false for the rows there', function () {
    $migration = fn () => require fakturoidPath('database/migrations/2026_12_24_100001_add_fakturoid_advances_day_changed.php');

    foreach (fakturoidMigrations() as $file) {
        (require $file)->up();
    }

    $migration()->down();
    $migration()->down();
    DB::table('fakturoid_advances')->insert([
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'live', 'order_local_id' => '813', 'commerce_source' => 'shop',
        'proforma_id' => 101, 'payment_id' => 501, 'amount_minor' => 12100, 'currency' => 'EUR', 'status' => 'awaiting_document',
    ]);
    $migration()->up();
    $migration()->up();

    expect((bool) DB::table('fakturoid_advances')->value('day_changed'))->toBeFalse();
});

it('adds and drops fakturoid_payment_intents.export_unended_at idempotently', function () {
    $unended = fn () => require fakturoidPath('database/migrations/2026_12_22_100002_add_fakturoid_payment_intents_export_unended.php');

    foreach (fakturoidMigrations() as $file) {
        (require $file)->up();
    }

    $unended()->up();
    $added = Schema::hasColumn('fakturoid_payment_intents', 'export_unended_at');
    $unended()->down();
    $unended()->down();
    $dropped = !Schema::hasColumn('fakturoid_payment_intents', 'export_unended_at');
    $unended()->up();

    expect([$added, $dropped])->toBe([true, true])
        ->and(Schema::hasColumn('fakturoid_payment_intents', 'export_unended_at'))->toBeTrue();
});
