<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links a refund under review from before FK09b to its item where that is unambiguous: the only item of the order and
 * code raised since the row's second, raised after that second (one in that same second may be an earlier refund's),
 * and no other unlinked row of the order made by then (in the item's own second too) that could claim it. Any other
 * row stays watched; `fakturoid:advances --unlinked-refunds` lists it and `--resolve-refund` closes it by hand.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_refunds') || !Schema::hasColumn('fakturoid_refunds', 'review_id') || !Schema::hasTable('fakturoid_reviews')) {
            return;
        }

        $rows = DB::table('fakturoid_refunds')->where('status', 'review')->whereNull('review_id')->whereNotNull('review_code')
            ->orderBy('id')->get(['id', 'connection_id', 'order_source', 'order_local_id', 'review_code', 'created_at'])->all();
        $candidates = [];
        $claims = [];

        foreach ($rows as $row) {
            $items = fn (string $op) => DB::table('fakturoid_reviews')->where('connection_id', $row->connection_id)->where('code', $row->review_code)
                ->where('subject_key', substr("order:{$row->order_source}:{$row->order_local_id}", 0, 128))
                ->where('created_at', $op, $row->created_at)->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all();
            // Claims count from the row's own second; a link needs the one claimed item to be strictly later.
            $ids = $items('>=');
            $candidates[$row->id] = $ids === $items('>') ? $ids : [];

            foreach ($ids as $id) {
                $claims[$id] = ($claims[$id] ?? 0) + 1;
            }
        }

        foreach ($candidates as $rowId => $ids) {
            if (count($ids) === 1 && $claims[$ids[0]] === 1) {
                DB::table('fakturoid_refunds')->where('id', $rowId)->whereNull('review_id')->update(['review_id' => $ids[0]]);
            }
        }
    }

    public function down(): void
    {
        // The links are data; the column goes with 100012's down().
    }
};
