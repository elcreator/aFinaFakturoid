<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns of the quota estimate: `warned_on`, the day the "monthly quota used up" warning was last logged (once a
 * day at most); `local_used`, the requests this package sent this month; `since_sync`, those sent since the last
 * correction from Fakturoid's own count.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('fakturoid_quota') && !Schema::hasColumn('fakturoid_quota', 'warned_on')) {
            Schema::table('fakturoid_quota', function (Blueprint $table) {
                $table->date('warned_on')->nullable();
                $table->unsignedInteger('local_used')->default(0);
                $table->unsignedInteger('since_sync')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fakturoid_quota') && Schema::hasColumn('fakturoid_quota', 'warned_on')) {
            Schema::table('fakturoid_quota', function (Blueprint $table) {
                $table->dropColumn(['warned_on', 'local_used', 'since_sync']);
            });
        }
    }
};
