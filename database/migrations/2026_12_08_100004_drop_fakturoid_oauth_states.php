<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The OAuth connect is the aFina kernel's, with its own state table: the package's `fakturoid_oauth_states` goes. */
return new class () extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('fakturoid_oauth_states');
    }

    /** Back to the table of 2026_12_08_100003, empty: an unfinished connect is started again. */
    public function down(): void
    {
        if (Schema::hasTable('fakturoid_oauth_states')) {
            return;
        }

        Schema::create('fakturoid_oauth_states', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('state_hash', 64)->unique();
            $table->string('connection_id', 36);
            $table->unsignedInteger('user_id');
            $table->string('redirect_uri', 512);
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('created_at');
            $table->index('expires_at');
        });
    }
};
