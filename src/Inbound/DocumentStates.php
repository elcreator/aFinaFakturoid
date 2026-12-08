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

    /** @param array<string, mixed> $values columns; `payments` as an array */
    public function save(InboundTarget $target, array $values): void
    {
        $now = Carbon::now();
        $values = ['payments' => json_encode($values['payments'] ?? [], JSON_THROW_ON_ERROR)] + $values + ['synced_at' => $now, 'updated_at' => $now];
        $key = ['connection_id' => $target->connectionId, 'invoice_id' => $target->invoiceId];
        $identity = ['environment' => $target->environment, 'role' => $target->role, 'order_source' => $target->orderSource, 'order_local_id' => $target->orderLocalId];

        if ($this->db()->table(self::TABLE)->where($key)->update($values + $identity) === 0) {
            $this->db()->table(self::TABLE)->insert($key + $values + $identity + ['created_at' => $now]);
        }
    }

    /** Documents of the connection Fakturoid may still change in a way that matters: unpaid, not cancelled. */
    public function openCount(string $connectionId, ?string $role = null): int
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->whereNotIn('status', self::SETTLED)
            ->when($role !== null, static fn ($q) => $q->where('role', $role))->count();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
