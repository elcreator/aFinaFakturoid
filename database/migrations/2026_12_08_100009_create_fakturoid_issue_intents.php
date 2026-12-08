<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The package's intents to create a Fakturoid document (an invoice or a proforma), recorded before anything is sent:
 * the custom_id of the first attempt, what the last attempt sent (variable symbol, total, advance scenario, payload and
 * buyer fingerprints) and the document once issued, and the hold of a document whose order changed (the fields, the
 * fingerprint of that difference, its review, and the difference a person accepted). Ids, amounts, hashes and
 * settings only: no buyer data.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_issue_intents')) {
            Schema::create('fakturoid_issue_intents', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 32)->default('');
                $table->string('order_source', 64)->default('');
                $table->string('order_local_id', 191);
                $table->string('document_type', 16);
                $table->string('operation_key', 191);
                $table->string('custom_id', 255);
                $table->string('status', 16)->default('pending');
                $table->string('variable_symbol', 10)->nullable();
                $table->bigInteger('total_minor')->nullable();
                $table->string('currency', 3)->nullable();
                $table->text('terms')->nullable();
                $table->unsignedBigInteger('document_id')->nullable();
                $table->string('issued_variable_symbol', 32)->nullable();
                $table->string('trigger', 16)->nullable();
                $table->string('actor', 64)->nullable();
                $table->timestamp('first_sent_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('changed_fields', 191)->nullable();
                $table->string('held_fingerprint', 80)->nullable();
                $table->unsignedBigInteger('hold_review_id')->nullable();
                $table->string('accepted_fingerprint', 80)->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'operation_key']);
                $table->index(['connection_id', 'order_source', 'order_local_id'], 'fakturoid_issue_intents_order');
                $table->index(['connection_id', 'variable_symbol'], 'fakturoid_issue_intents_vs');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_issue_intents');
    }
};
