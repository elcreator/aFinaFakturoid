<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;

/**
 * Queues `fakturoid.poll` for the connections that are usable, polled by this instance and due (or all of them with
 * `$now`). Shared by the scheduler tick `fakturoid:poll` and the MCP tool `fakturoid.poll`, so there is one way to
 * start a poll. The job's own key keeps a repeated request from running twice.
 */
final class PollRequests
{
    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly Poller $poller,
        private readonly TaskQueue $jobs,
    ) {
    }

    /**
     * @param string|null $connection connection id or account slug; every connection when null or empty
     * @return int|string the number of polls queued, or why the named connection is not found
     */
    public function queue(?string $connection, bool $now): int|string
    {
        if (!$this->poller->enabled()) {
            return 0;
        }

        if ($connection !== null && $connection !== '') {
            $one = $this->connections->resolve($connection);

            if (is_string($one)) {
                return $one;
            }

            $all = [$one];
        } else {
            $all = $this->connections->all();
        }

        $queued = 0;

        foreach ($all as $item) {
            if (!in_array($item->status(), ['active', 'degraded'], true) || !$item->pollsLocally()) {
                continue;
            }

            if ($now || $this->poller->due($item)) {
                $this->jobs->enqueue(PollJob::request($item, $now));
                $queued++;
            }
        }

        return $queued;
    }
}
