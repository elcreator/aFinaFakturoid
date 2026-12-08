<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One-time `state` values of the OAuth connect flow, stored as hashes only and bound to connection and manager. */
return new class () extends Migration {
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_oauth_states');
    }
};
