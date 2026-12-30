<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * Bank payments captured and removed in Fakturoid before aFina could import them into its external money ledger: a
 * sync of their proforma has nothing left to report, so the hourly `fakturoid:advances` hands each one to
 * CaptureRecorder::importRemoved(). It works from the rows alone and asks Fakturoid nothing. A row leaves the set once
 * its removal is in the ledger; one the ledger refused is tried again on the next run.
 */
final class RemovedImports
{
    public const BATCH = 200;

    public function __construct(
        private readonly Advances $advances,
        private readonly ConnectionRepository $connections,
        private readonly CaptureRecorder $captures,
    ) {
    }

    /**
     * @param (\Closure(string, int, string): void)|null $refused told each refused payment: connection, Fakturoid payment id, aFina's code
     * @return array{withdrawn: int, refused: int}
     * @throws \Throwable the first unexpected failure, after every other row had its turn
     */
    public function run(int $batch = self::BATCH, ?\Closure $refused = null): array
    {
        $out = [CaptureRecorder::WITHDRAWN => 0, CaptureRecorder::REFUSED => 0];

        if (!$this->captures->importsExisting()) {
            return $out;
        }

        $connections = [];
        $failure = null;

        for ($after = 0; ($rows = $this->advances->removedUnimported($after, $batch)) !== []; $after = (int) end($rows)->id) {
            foreach ($rows as $row) {
                $id = (string) $row->connection_id;
                $connections[$id] ??= $this->connection($id) ?? false;

                if ($connections[$id] === false) {
                    continue;
                }

                try {
                    $result = $this->captures->importRemoved($connections[$id], (int) $row->payment_id, $code);
                } catch (\Throwable $e) {
                    $failure ??= $e;

                    continue;
                }

                if ($result !== null) {
                    $out[$result]++;
                }

                if ($result === CaptureRecorder::REFUSED && $refused !== null) {
                    $refused($id, (int) $row->payment_id, $code ?? '-');
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $out;
    }

    private function connection(string $id): ?Connection
    {
        try {
            $connection = $this->connections->get($id);
        } catch (ConnectionException) {
            return null;
        }

        return in_array($connection->status(), ['active', 'degraded'], true) ? $connection : null;
    }
}
