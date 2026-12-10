<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The event that opened a payment intent: an intent under a key another fact can spell (a 0.1.10 ref `<fact>:<order>`)
 * is taken as a capture's own only when its event, or its Finance payment, is the capture's. Null on older rows.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('fakturoid_payment_intents', 'event_id')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->string('event_id', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fakturoid_payment_intents', 'event_id')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->dropColumn('event_id');
            });
        }
    }
};
