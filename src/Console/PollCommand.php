<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Inbound\Poller;
use Elcreator\aFinaFakturoid\Inbound\PollJob;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * The scheduler tick of polling (spec §16.2), every minute: queues `fakturoid.poll` for each usable connection this
 * instance polls whose `next_at` has come. `--now` queues it regardless of `next_at`. It also wakes deliveries parked
 * on review items closed in the last minutes (ReviewQueue::wakeRecentlyClosed()), polling on or off.
 */
class PollCommand extends Command
{
    protected $signature = 'fakturoid:poll {connection? : Connection id or account slug (default: all)} {--now : Poll now, whatever the interval}';

    protected $description = 'Queue Fakturoid polling for the connections that are due.';

    public function handle(FakturoidConnections $connections, Poller $poller, TaskQueue $jobs, ReviewQueue $reviews): int
    {
        $reviews->wakeRecentlyClosed();

        if (!$poller->enabled()) {
            $this->line(Lang::get('console_poll_queued', ['count' => 0]));

            return self::SUCCESS;
        }

        $name = $this->argument('connection');

        if (is_string($name) && $name !== '') {
            $one = $connections->resolve($name);

            if (is_string($one)) {
                $this->error($one);

                return self::FAILURE;
            }

            $all = [$one];
        } else {
            $all = $connections->all();
        }

        $queued = 0;

        foreach ($all as $connection) {
            if (!in_array($connection->status(), ['active', 'degraded'], true) || !$connection->pollsLocally()) {
                continue;
            }

            if ($this->option('now') || $poller->due($connection)) {
                $jobs->enqueue(PollJob::request($connection, (bool) $this->option('now')));
                $queued++;
            }
        }

        $this->line(Lang::get('console_poll_queued', ['count' => $queued]));

        return self::SUCCESS;
    }
}
