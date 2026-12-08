<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a payment intent was first and last sent to Fakturoid: the inbound side binds a payment it meets to an intent
 * only when the payment was created within that send window (rule 3), never to an intent that was not sent.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('fakturoid_payment_intents', 'sent_at')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->timestamp('first_sent_at')->nullable();
                $table->timestamp('sent_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fakturoid_payment_intents', 'sent_at')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->dropColumn(['first_sent_at', 'sent_at']);
            });
        }
    }
};
