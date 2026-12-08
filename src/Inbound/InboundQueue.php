<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Jobs\TaskQueue;

/**
 * Queues `fakturoid.inbound` for one document. Webhooks and the poller go through here, with the same context and
 * deduplication key (`doc:<invoice id>` per connection), so the kernel folds an overlap into one job. The payload
 * holds ids only: what the job decides comes from reading the document again.
 */
final class InboundQueue
{
    public const SOURCE = 'afinafakturoid';

    public function __construct(private readonly TaskQueue $jobs)
    {
    }

    /** @return JobId the queued job, or the active one it was folded into */
    public function enqueue(Connection $connection, int $invoiceId): JobId
    {
        return $this->jobs->enqueue(new JobRequest(
            InboundJob::TYPE,
            1,
            ['connection_id' => $connection->id(), 'invoice_id' => $invoiceId],
            new ExecutionContext(self::SOURCE, $connection->id(), $connection->environment()),
            'doc:' . $invoiceId,
            '',
            new RetryPolicy(InboundJob::ATTEMPTS, 60, 3600),
        ));
    }
}
