<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who resolved a refund under review by hand, when and why (`fakturoid:advances --resolve-refund`): a refund with no
 * linked item may have no open alert to carry the reason.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_refunds', 'resolution_reason')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->string('resolution_reason', 191)->nullable();
            $table->string('resolved_by', 64)->nullable();
            $table->timestamp('resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'resolution_reason')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn(['resolution_reason', 'resolved_by', 'resolved_at']);
        });
    }
};
