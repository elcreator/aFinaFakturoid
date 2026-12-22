<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Inbound\PollRequests;
use Elcreator\aFinaFakturoid\Issuers\RoutingChanges;
use Elcreator\aFinaFakturoid\Payments\ExportOrigins;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The scheduler tick of polling (spec §16.2), every minute: queues `fakturoid.poll` for each usable connection this
 * instance polls whose `next_at` has come, and tells aFina about changed routing (RoutingChanges). `--now` queues it regardless of `next_at`.
 */
class PollCommand extends Command
{
    protected $signature = 'fakturoid:poll {connection? : Connection id or account slug (default: all)} {--now : Poll now, whatever the interval}';

    protected $description = 'Queue Fakturoid polling for the connections that are due.';

    public function handle(PollRequests $requests, RoutingChanges $routing, ?ExportOrigins $origins = null, ?FakturoidConnections $connections = null): int
    {
        $queued = $requests->queue((string) ($this->argument('connection') ?? ''), (bool) $this->option('now'));

        if (is_string($queued)) {
            $this->error($queued);

            return self::FAILURE;
        }

        $this->line(Lang::get('console_poll_queued', ['count' => $queued]));

        // Exports aFina could not end as failed when nothing was sent; a failure here waits for the next tick.
        try {
            $connections === null || $origins?->retryUnended($connections);
        } catch (\Throwable) {
        }

        // Last, so that a failure here never holds back the polls.
        $routing->refresh();

        return self::SUCCESS;
    }
}
