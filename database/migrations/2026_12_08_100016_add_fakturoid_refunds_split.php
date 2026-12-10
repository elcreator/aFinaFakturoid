<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropUnique(['connection_id', 'fact_ref', 'split']);
        });
        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn('split');
            $table->unique(['connection_id', 'fact_ref']);
        });
    }
};
