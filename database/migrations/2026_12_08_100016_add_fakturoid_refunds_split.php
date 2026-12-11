<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a refund row is one order of a refund of several: such refs are keyed apart from single-order ones, since a
 * fact id may hold any characters and so spell any split ref. Older rows are single-order (or keyed as 0.1.13 did).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_refunds', 'split')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->boolean('split')->default(false);
        });
        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropUnique(['connection_id', 'fact_ref']);
            $table->unique(['connection_id', 'fact_ref', 'split']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'split')) {
            return;
        }

        // A split and a single-order row under one ref cannot share the old key: refuse before any schema change.
        $shared = DB::table('fakturoid_refunds')->select('connection_id', 'fact_ref')->groupBy('connection_id', 'fact_ref')
            ->havingRaw('COUNT(*) > 1')->first();

        if ($shared !== null) {
            throw new \RuntimeException("fakturoid_refunds holds a split and a single-order row under ref {$shared->fact_ref} "
                . "(connection {$shared->connection_id}); resolve them before rolling back.");
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropUnique(['connection_id', 'fact_ref', 'split']);
        });
        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn('split');
            $table->unique(['connection_id', 'fact_ref']);
        });
    }
};
