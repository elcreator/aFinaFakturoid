<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The uuid of aFina's external money movement (ExternalMoneyLedger) a bank payment went through. Null on rows captured
 * before (straight into Finance), which keep their own path and are never reported to the ledger.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_advances', 'ledger_movement')) {
            return;
        }

        Schema::table('fakturoid_advances', function (Blueprint $table) {
            $table->string('ledger_movement', 36)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_advances', 'ledger_movement')) {
            return;
        }

        Schema::table('fakturoid_advances', function (Blueprint $table) {
            $table->dropColumn('ledger_movement');
        });
    }
};
