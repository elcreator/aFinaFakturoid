<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A cancellation the package began and has not finished, one row per connection and order. Ids and times only. */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_cancellation_waits')) {
            Schema::create('fakturoid_cancellation_waits', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('order_source', 64);
                $table->string('order_local_id', 191);
                $table->dateTime('cancelled_at');
                $table->dateTime('waiting_since')->nullable(); // for an open payment

                $table->unique(['connection_id', 'order_source', 'order_local_id'], 'fakturoid_cancellation_waits_order');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_cancellation_waits');
    }
};
