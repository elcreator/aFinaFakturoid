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
 * the deduplication key `poll`, so ticks that overlap a run fold into it. A run that fails for a passing reason is
 * retried; its cursor has not moved.
 */
final class PollJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.poll';

    public function __construct(private readonly ConnectionRepository $connections, private readonly Poller $poller)
    {
    }

    public static function request(Connection $connection): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id()],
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

        try {
            return JobOutcome::succeeded($this->poller->run($connection));
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }
}
