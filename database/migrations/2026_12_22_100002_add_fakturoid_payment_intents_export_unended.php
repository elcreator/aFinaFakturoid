<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Since when the intent's export origin in aFina still has to end as failed: nothing was sent, but aFina could not
 * record that then. `fakturoid:poll` retries it; a send of the intent clears it first.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('fakturoid_payment_intents', 'export_unended_at')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->timestamp('export_unended_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fakturoid_payment_intents', 'export_unended_at')) {
            Schema::table('fakturoid_payment_intents', function (Blueprint $table) {
                $table->dropIndex(['export_unended_at']);
                $table->dropColumn('export_unended_at');
            });
        }
    }
};
