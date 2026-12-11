<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What `subjects.update = on_change` last sent to each linked contact: a hash of the buyer data and a counter of the
 * updates sent. The hash tells whether the data differs from what the contact holds; the counter keeps the operation
 * key of each send unique, so data that returns to an earlier version is sent again. No buyer data is stored.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('fakturoid_subject_updates')) {
            return;
        }

        Schema::create('fakturoid_subject_updates', function (Blueprint $table) {
            $table->string('connection_id', 36);
            $table->string('environment', 32)->default('');
            $table->unsignedBigInteger('subject_id');
            $table->string('data_hash', 32);
            $table->unsignedBigInteger('sequence');
            $table->timestamp('updated_at')->nullable();

            $table->primary(['connection_id', 'environment', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fakturoid_subject_updates');
    }
};
