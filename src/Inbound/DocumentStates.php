<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the package last saw of each of its Fakturoid documents (table `fakturoid_documents`): status, the hash of the
 * frozen content, Fakturoid's dates and the payments by class. Written only under the document's named lock
 * (DocumentSync), so a read-then-write never races.
 */
final class DocumentStates
{
    public const TABLE = 'fakturoid_documents';

    /** Statuses after which nothing more is awaited from Fakturoid. */
    public const SETTLED = ['paid', 'cancelled', 'uncollectible', 'removed'];

    public function __construct(private readonly ?string $db = null)
    {
    }

    /** @return array<string, mixed>|null the row, `payments` decoded */
    public function find(string $connectionId, int $invoiceId): ?array
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_id', $invoiceId)->first();

        if ($row === null) {
            return null;
        }

        $state = (array) $row;
        $payments = is_string($row->payments) ? json_decode($row->payments, true) : null;
        $state['payments'] = is_array($payments) ? $payments : [];

        return $state;
    }

    /** @param array<string, mixed> $values columns; `payments` as an array. Under the document's lock (DocumentSync). */
    public function save(InboundTarget $target, array $values): void
    {
        $now = Carbon::now();
        $values = ['payments' => json_encode($values['payments'] ?? [], JSON_THROW_ON_ERROR)] + $values + ['synced_at' => $now, 'updated_at' => $now];
        $key = ['connection_id' => $target->connectionId, 'invoice_id' => $target->invoiceId];
        $identity = ['environment' => $target->environment, 'role' => $target->role, 'order_source' => $target->orderSource, 'order_local_id' => $target->orderLocalId];

        // exists() first: MySQL counts changed rows, so an update with the same values reports 0.
        if ($this->db()->table(self::TABLE)->where($key)->exists()) {
            $this->db()->table(self::TABLE)->where($key)->update($values + $identity);
        } else {
            $this->db()->table(self::TABLE)->insert($key + $values + $identity + ['created_at' => $now]);
        }
    }

    /** Starts tracking a document as open, if it has no state yet; DocumentSync fills it in. */
    public function track(InboundTarget $target): void
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $target->connectionId, 'invoice_id' => $target->invoiceId, 'environment' => $target->environment, 'role' => $target->role,
            'order_source' => $target->orderSource, 'order_local_id' => $target->orderLocalId, 'document_id' => $target->documentId,
            'status' => 'open', 'payments' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** Documents of the connection Fakturoid may still change in a way that matters: unpaid, not cancelled. */
    public function openCount(string $connectionId, ?string $role = null): int
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->whereNotIn('status', self::SETTLED)
            ->when($role !== null, static fn ($q) => $q->where('role', $role))->count();
    }

    /** @return list<int> invoice ids of open documents, the longest unsynced first */
    public function open(string $connectionId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->whereNotIn('status', self::SETTLED)
            ->orderBy('synced_at')->orderBy('id')->limit($limit)->pluck('invoice_id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * Settled documents (not `removed`) whose existence was checked longest ago, marked checked now: a deletion in
     * Fakturoid takes them out of the index, so only reading each again finds it.
     *
     * @return list<int> invoice ids
     */
    public function checkSettled(string $connectionId, int $limit): array
    {
        $ids = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->whereIn('status', array_diff(self::SETTLED, ['removed']))
            ->orderByRaw('checked_at is not null')->orderBy('checked_at')->orderBy('id')->limit($limit)->pluck('invoice_id')->map(static fn ($id) => (int) $id)->all();

        if ($ids !== []) {
            $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->whereIn('invoice_id', $ids)->update(['checked_at' => Carbon::now()]);
        }

        return $ids;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
