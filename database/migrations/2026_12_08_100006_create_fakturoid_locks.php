<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named row locks (`Support\Locks`): a row per name, created once and locked for update inside a transaction, so
 * work on one key (such as the captures of one Finance payment) runs one at a time on every supported database.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_locks')) {
            Schema::create('fakturoid_locks', function (Blueprint $table) {
                $table->string('name', 191)->primary();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_locks');
    }
};
