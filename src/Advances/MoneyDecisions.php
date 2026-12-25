<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFinaFakturoid\Inbound\InboundQueue;

/**
 * A person's decision on a Fakturoid payment in aFina's review of external money (aFina 0.1.86+, the event
 * `afina.ExternalMoneyDecided.fakturoid`): the payment's proforma is read again at once, by the job the hourly pass
 * queues for a held payment (AdvanceDeadlines). That job takes the decision over, queues the tax document and wakes the
 * parked deliveries (CaptureRecorder). A read already running may have missed the decision: aFina's queue runs the
 * job once more after it (the pending generation of TaskQueue::enqueue).
 *
 * The event is a hint that only names the payment: what was decided is read from the ledger, and a decision that changes
 * nothing for the row queues nothing. It runs in the manager's request, so it writes no money and asks Fakturoid nothing.
 */
final class MoneyDecisions
{
    /** @param \Closure(): ?object $ledger aFina's ExternalMoneyLedger, null without it */
    public function __construct(
        private readonly Advances $advances,
        private readonly ConnectionRepository $connections,
        private readonly InboundQueue $inbound,
        private readonly \Closure $ledger,
    ) {
    }

    /**
     * @param array<string, mixed> $decided the event's payload
     * @return bool whether the proforma's read is queued
     */
    public function handle(array $decided): bool
    {
        $remoteId = (string) ($decided['remote_id'] ?? '');

        if (($decided['kind'] ?? null) !== ExternalMovement::PAYMENT || !ctype_digit($remoteId)) {
            return false;
        }

        $row = $this->advances->find((string) ($decided['connection_id'] ?? ''), (int) $remoteId);

        if ($row === null || $row->ledger_movement === null) {
            return false;
        }

        $connection = AdvanceDeadlines::usable($this->connections, (string) $row->connection_id);
        $ledger = $connection === null ? null : ($this->ledger)();

        if (!$ledger instanceof ExternalMoneyLedger || !method_exists($ledger, 'find')) {
            return false;
        }

        $state = $ledger->find($connection->environment(), $connection->id(), $connection->accountKey(), ExternalMovement::PAYMENT, (string) $row->payment_id);

        if ($state === null || $state->movementId !== (string) $row->ledger_movement || !self::due($row, $state->state)) {
            return false;
        }

        $this->inbound->enqueue($connection, (int) $row->proforma_id);

        return true;
    }

    /** Whether the row still waits for what the ledger says now. */
    private static function due(object $row, string $state): bool
    {
        return match ($row->capture_status) {
            Advances::HELD => $state !== ExternalMoneyLedger::REVIEW,
            Advances::NOT_CAPTURED => $state === ExternalMoneyLedger::ADOPTED,
            Advances::REMOVED => $row->hold_reason === Advances::WITHDRAW_PENDING,
            // The day may be settled: a final invoice waiting on the order for it is woken by the read.
            Advances::CAPTURED => !empty($row->day_changed),
            default => false,
        };
    }
}
