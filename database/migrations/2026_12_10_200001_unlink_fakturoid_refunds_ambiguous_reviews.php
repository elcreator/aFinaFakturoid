<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Undoes a link the first version of migration 100013 made where it was not unambiguous (an item raised in a refund's
 * own second may be another refund's). A refund under review linked to an order's item (a refund's own item is keyed
 * `fakturoid_refund:<id>`) keeps it only if it is the only item of the order and code raised since the row's second,
 * raised after that second, and no other refund of the order and code made by then, other than one linked to its own
 * item, could claim it. Any other link is removed: the row is watched again and resolved by hand
 * (`fakturoid:advances --unlinked-refunds`, `--resolve-refund`). The deadline alert marker is cleared too, so the next
 * hourly pass raises the alert again with the `--resolve-refund` action. A row that a wrong link already resolved stays so.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('fakturoid_refunds') || !Schema::hasColumn('fakturoid_refunds', 'review_id') || !Schema::hasTable('fakturoid_reviews')) {
            return;
        }

        $linked = DB::table('fakturoid_refunds as f')->join('fakturoid_reviews as r', 'r.id', '=', 'f.review_id')
            ->where('f.status', 'review')->where('r.subject_key', 'like', 'order:%')->orderBy('f.id')
            ->get(['f.id', 'f.connection_id', 'f.order_source', 'f.order_local_id', 'f.review_code', 'f.created_at', 'f.review_id',
                'r.connection_id as item_connection', 'r.code as item_code', 'r.subject_key as item_subject', 'r.created_at as item_created'])->all();

        foreach ($linked as $row) {
            if (!$this->unambiguous($row)) {
                DB::table('fakturoid_refunds')->where('id', $row->id)->where('review_id', $row->review_id)->update(['review_id' => null, 'alerted' => null]);
            }
        }
    }

    public function down(): void
    {
        // The links removed were unsafe; they are not put back.
    }

    private function unambiguous(object $row): bool
    {
        $subject = substr("order:{$row->order_source}:{$row->order_local_id}", 0, 128);

        if ($row->item_connection !== $row->connection_id || $row->item_code !== $row->review_code || $row->item_subject !== $subject) {
            return false;
        }

        $items = fn (string $op) => DB::table('fakturoid_reviews')->where('connection_id', $row->connection_id)->where('code', $row->review_code)
            ->where('subject_key', $subject)->where('created_at', $op, $row->created_at)->pluck('id')->map(static fn ($id) => (int) $id)->all();

        if ($items('>=') !== [(int) $row->review_id] || $items('>') !== [(int) $row->review_id]) {
            return false;
        }

        // Any other refund of the order and code made by the item's second, whatever its status now, may be its owner.
        $others = DB::table('fakturoid_refunds as f')->leftJoin('fakturoid_reviews as r', 'r.id', '=', 'f.review_id')
            ->where('f.connection_id', $row->connection_id)->where('f.order_source', $row->order_source)->where('f.order_local_id', $row->order_local_id)
            ->where('f.review_code', $row->review_code)->where('f.id', '!=', $row->id)->where('f.created_at', '<=', $row->item_created)
            ->where(static fn ($q) => $q->whereNull('r.id')->orWhere('r.subject_key', 'like', 'order:%'))->exists();

        return !$others;
    }
};
