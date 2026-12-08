<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the package last saw of each Fakturoid document it issued (inbound sync, FK06): its status, the hash of its
 * issued content, the dates Fakturoid reported and its payments by class. Ids, amounts and dates only: no buyer data.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_documents')) {
            Schema::create('fakturoid_documents', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 32)->default('');
                $table->unsignedBigInteger('invoice_id');
                $table->string('role', 16);
                $table->string('order_source', 64)->default('');
                $table->string('order_local_id', 191);
                $table->string('document_id', 36)->nullable();
                $table->string('status', 32)->default('open');
                $table->string('content_hash', 80)->nullable();
                $table->date('paid_on')->nullable();
                $table->string('sent_at', 40)->nullable();
                $table->string('cancelled_at', 40)->nullable();
                $table->text('payments')->nullable();
                $table->string('remote_updated_at', 40)->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'invoice_id']);
                $table->index(['connection_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_documents');
    }
};
