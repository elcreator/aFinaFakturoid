<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The package's own tables (spec §22). No personal data: orders, subjects and payments are referred to by id only.
 * Everything else (references, mappings, operations, documents, credentials) lives in the kernel.
 */
return new class () extends Migration {
    public function up(): void
    {
        // Monthly request budget per connection.
        if (!Schema::hasTable('fakturoid_quota')) {
            Schema::create('fakturoid_quota', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->char('month', 7); // YYYY-MM
                $table->unsignedInteger('used')->default(0);
                $table->unsignedInteger('limit')->nullable();
                $table->timestamp('synced_at')->nullable(); // last correction from account.json api_calls_used
                $table->unique(['connection_id', 'month']);
            });
        }

        // Received advances and the deadline for their tax documents.
        if (!Schema::hasTable('fakturoid_advances')) {
            Schema::create('fakturoid_advances', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('order_local_id', 64);
                $table->string('commerce_source', 64);
                $table->unsignedBigInteger('proforma_id');
                $table->unsignedBigInteger('payment_id');
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->date('received_on');
                $table->date('due_on');
                $table->string('capture_ref', 191)->nullable();
                $table->unsignedBigInteger('tax_document_id')->nullable();
                $table->string('status', 32);
                $table->timestamps();
                $table->unique(['connection_id', 'payment_id']);
                $table->index(['status', 'due_on']);
            });
        }

        // Manual review items.
        if (!Schema::hasTable('fakturoid_reviews')) {
            Schema::create('fakturoid_reviews', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('code', 64);
                $table->string('subject_key', 128); // order:<id>, payment:<id>
                $table->json('details')->nullable();
                $table->unsignedInteger('count')->default(1);
                $table->string('status', 16)->default('open'); // open|resolved|dismissed
                // 1 while open, null otherwise: a portable "unique while open" (unique indexes ignore nulls).
                $table->boolean('open_marker')->nullable()->default(true);
                $table->string('resolved_by', 64)->nullable();
                $table->string('reason', 500)->nullable();
                $table->timestamps();
                $table->unique(['connection_id', 'code', 'subject_key', 'open_marker'], 'fakturoid_reviews_open_unique');
                $table->index(['status', 'updated_at']);
            });
        }

        // Own payments posted to Fakturoid, recorded before they are sent.
        if (!Schema::hasTable('fakturoid_payment_intents')) {
            Schema::create('fakturoid_payment_intents', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->unsignedBigInteger('document_id');
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->date('paid_on');
                $table->string('fact_ref', 191);
                $table->string('operation_key', 191);
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->string('status', 16)->default('pending'); // pending|posted|failed
                $table->timestamps();
                $table->unique(['connection_id', 'operation_key']);
                $table->index(['connection_id', 'document_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['fakturoid_payment_intents', 'fakturoid_reviews', 'fakturoid_advances', 'fakturoid_quota'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
