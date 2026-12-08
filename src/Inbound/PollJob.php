<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;

/**
 * The job `fakturoid.poll`: one Poller run for a connection. Queued by the scheduler tick (`fakturoid:poll`) with
 * the deduplication key `poll`, so ticks that overlap a run fold into it. A run that fails leaves its cursor and puts
 * `next_at` off by Poller::FAILURE_MINUTES.
 */
final class PollJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.poll';

    public function __construct(private readonly ConnectionRepository $connections, private readonly Poller $poller)
    {
    }

    /** @param bool $force poll even when `next_at` has not come (`fakturoid:poll --now`) */
    public static function request(Connection $connection, bool $force = false): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'force' => $force],
            new ExecutionContext(InboundQueue::SOURCE, $connection->id(), $connection->environment()), 'poll', '', new RetryPolicy(3, 60, 900));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection to poll is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::succeeded(['skipped' => 'connection_' . $connection->status()]);
        }

        // A tick folded into a running poll comes back at once (KR-38): it waits for next_at like any other.
        if (($request->payload['force'] ?? false) !== true && !$this->poller->due($connection)) {
            return JobOutcome::succeeded(['skipped' => 'not_due']);
        }

        try {
            return JobOutcome::succeeded($this->poller->run($connection));
        } catch (FakturoidException $e) {
            // The poller has put next_at off; the tick queues the next try, so a passing failure is not retried here.
            return $e->retryable() ? JobOutcome::succeeded(['deferred' => $e->errorCode, 'minutes' => Poller::FAILURE_MINUTES])
                : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }
}
