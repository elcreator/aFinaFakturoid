<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What FK08 tracks per payment of a proforma (spec §11.5, §12.3): where the payment came from (the package's own, or a
 * bank payment captured into Finance), the advance scenario of its proforma, the ledger kind fixed at its capture, a
 * capture held for a person (reason, review, fingerprints), whether the buyer is a business (deadline alerts, null
 * while unknown), the deadline alerts raised and when a person allowed a tax document after its deadline. `due_on` is unknown where no deadline rule covers the account's
 * country (Advances::DEADLINES, `advance.document_deadlines`), `received_on` where Fakturoid's `paid_on` is not a
 * date (the payment is held, never dated by the package).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('fakturoid_advances', 'origin')) {
            return;
        }

        Schema::table('fakturoid_advances', function (Blueprint $table) {
            $table->string('origin', 16)->default('bank');
            $table->string('scenario', 32)->nullable();
            $table->string('ledger_kind', 16)->nullable();
            $table->string('capture_status', 16)->nullable();
            $table->string('hold_reason', 64)->nullable();
            $table->unsignedBigInteger('hold_review_id')->nullable();
            $table->string('held_fingerprint', 191)->nullable();
            $table->string('accepted_fingerprint', 191)->nullable();
            $table->boolean('business_buyer')->nullable();
            $table->string('alerted', 16)->nullable();
            $table->timestamp('late_issue_at')->nullable();
            $table->date('due_on')->nullable()->change();
            $table->date('received_on')->nullable()->change();
            $table->index(['connection_id', 'proforma_id']);
            $table->index(['connection_id', 'capture_ref']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('fakturoid_advances', 'origin')) {
            return;
        }

        Schema::table('fakturoid_advances', function (Blueprint $table) {
            $table->dropIndex(['connection_id', 'proforma_id']);
            $table->dropIndex(['connection_id', 'capture_ref']);
            $table->dropColumn(['origin', 'scenario', 'ledger_kind', 'capture_status', 'hold_reason', 'hold_review_id', 'held_fingerprint', 'accepted_fingerprint', 'business_buyer', 'alerted', 'late_issue_at']);
        });
    }
};
