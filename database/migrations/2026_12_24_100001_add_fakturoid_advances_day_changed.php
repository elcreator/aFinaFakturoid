<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether Fakturoid's day of a bank payment ever differed from the recorded one, so it is told to aFina's ledger from then on. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_advances', 'day_changed')) {
            return;
        }

        Schema::table('fakturoid_advances', static function (Blueprint $table) {
            $table->boolean('day_changed')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_advances', 'day_changed')) {
            return;
        }

        Schema::table('fakturoid_advances', static function (Blueprint $table) {
            $table->dropColumn('day_changed');
        });
    }
};
