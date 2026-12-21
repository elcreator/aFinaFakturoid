<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A person's split of a refund over the invoice's lines (decision `allocated`): amounts per line, code, who and when. */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_refunds', 'allocation')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->text('allocation')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'allocation')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn('allocation');
        });
    }
};
