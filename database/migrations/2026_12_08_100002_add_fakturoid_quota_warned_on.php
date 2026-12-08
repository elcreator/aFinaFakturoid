<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The day the "monthly quota used up" warning was last logged, so every process logs it once a day at most. */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('fakturoid_quota') && !Schema::hasColumn('fakturoid_quota', 'warned_on')) {
            Schema::table('fakturoid_quota', function (Blueprint $table) {
                $table->date('warned_on')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fakturoid_quota') && Schema::hasColumn('fakturoid_quota', 'warned_on')) {
            Schema::table('fakturoid_quota', function (Blueprint $table) {
                $table->dropColumn('warned_on');
            });
        }
    }
};
