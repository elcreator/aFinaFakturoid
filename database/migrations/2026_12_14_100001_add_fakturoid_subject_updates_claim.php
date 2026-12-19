<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The send of `subjects.update = on_change` that is in flight or not known applied: its data hash (its sequence is the
 * row's), until when it holds the contact, so only one order patches a contact at a time, and the token of the claim, as
 * a retry reuses the sequence and the hash. An empty `data_hash` means the contact's data is not known.
 */
return new class () extends Migration {
    private const COLUMNS = ['pending_hash', 'claimed_until', 'claim_token'];

    public function up(): void
    {
        $missing = array_diff(self::COLUMNS, Schema::getColumnListing('fakturoid_subject_updates'));

        if ($missing === []) {
            return;
        }

        Schema::table('fakturoid_subject_updates', function (Blueprint $table) use ($missing) {
            foreach ($missing as $column) {
                ($column === 'claimed_until' ? $table->timestamp($column) : $table->string($column, 32))->nullable();
            }
        });
    }

    public function down(): void
    {
        $present = array_values(array_intersect(self::COLUMNS, Schema::getColumnListing('fakturoid_subject_updates')));

        if ($present === []) {
            return;
        }

        Schema::table('fakturoid_subject_updates', function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }
};
