<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A person's decision on a refund's duplicate review: `both_real` corrects it under its own key (null: none). */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_refunds', 'decision')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->string('decision', 16)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_refunds', 'decision')) {
            return;
        }

        Schema::table('fakturoid_refunds', function (Blueprint $table) {
            $table->dropColumn('decision');
        });
    }
};
