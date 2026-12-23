<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A person's split of a refund is the `allocation` column alone, so it no longer shares `decision` with `both_real`
 * (ACC-12fk-b). A split counted only while `decision` was `allocated`: a split asked for again kept its old amounts
 * under another decision. Those are cleared first, then `allocated` is. A data migration: it runs once, as the migrator
 * records it.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'allocation') || !Schema::hasColumn('fakturoid_refunds', 'decision')) {
            return;
        }

        DB::table('fakturoid_refunds')->whereNotNull('allocation')
            ->where(static fn ($q) => $q->whereNull('decision')->orWhere('decision', '!=', 'allocated'))->update(['allocation' => null]);
        DB::table('fakturoid_refunds')->where('decision', 'allocated')->update(['decision' => null]);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'allocation') || !Schema::hasColumn('fakturoid_refunds', 'decision')) {
            return;
        }

        // A split next to `both_real` cannot be told in the old shape: `both_real` wins, as the split's review is asked again.
        DB::table('fakturoid_refunds')->whereNotNull('allocation')->whereNull('decision')->update(['decision' => 'allocated']);
        DB::table('fakturoid_refunds')->whereNotNull('allocation')->where('decision', '!=', 'allocated')->update(['allocation' => null]);
    }
};
