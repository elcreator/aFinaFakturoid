<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the cancellation of an order first waited for an open payment, one row per connection and order. Ids only. */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_cancellation_waits')) {
            Schema::create('fakturoid_cancellation_waits', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('order_source', 64);
                $table->string('order_local_id', 191);
                $table->dateTime('waiting_since');

                $table->unique(['connection_id', 'order_source', 'order_local_id'], 'fakturoid_cancellation_waits_order');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_cancellation_waits');
    }
};
