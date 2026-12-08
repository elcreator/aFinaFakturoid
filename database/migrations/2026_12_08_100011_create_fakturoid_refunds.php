<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The refunds the package corrects (FK09, spec §13.1): one row per refunded order and refund fact, with the day of the
 * refund, the deadline of its correction (null where none applies: a non-VAT payer, a country without a rule), whether
 * the buyer is a business (null while unknown), where it stands (pending, corrected, cancelled, review, resolved,
 * skipped), the documents and review it led to, the deadline alert raised, and the operator's reason for a refund
 * recorded by hand. Ids, amounts and dates only: no buyer data.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('fakturoid_refunds')) {
            return;
        }

        Schema::create('fakturoid_refunds', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('connection_id', 36);
            $table->string('environment', 32)->default('');
            $table->string('order_source', 64)->default('');
            $table->string('order_local_id', 191);
            $table->string('fact_ref', 191);
            $table->string('refund_id', 64)->nullable();
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            $table->date('refunded_on');
            $table->date('due_on')->nullable();
            $table->boolean('business_buyer')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('correction_id')->nullable();
            $table->string('review_code', 64)->nullable();
            $table->string('alerted', 16)->nullable();
            $table->boolean('manual')->default(false);
            $table->string('reason', 191)->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'fact_ref']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_refunds');
    }
};
