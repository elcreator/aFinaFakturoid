<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Finance payment a payment intent belongs to: the captures of one payment share what is left of it after
 * refunds, so each takes only what the others have not claimed.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('fakturoid_payment_intents', 'finance_payment_id')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->char('finance_payment_id', 36)->nullable();
                $table->index(['connection_id', 'finance_payment_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fakturoid_payment_intents', 'finance_payment_id')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->dropIndex(['connection_id', 'finance_payment_id']);
                $table->dropColumn('finance_payment_id');
            });
        }
    }
};
