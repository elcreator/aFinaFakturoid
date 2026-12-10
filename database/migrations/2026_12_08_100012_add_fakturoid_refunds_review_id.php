<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The review item a refund under review raised (FK09b): its deadline is resolved only once that very item is closed,
 * not one closed for an earlier refund of the order.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_refunds', 'review_id')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('review_id')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'review_id')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn('review_id');
        });
    }
};
