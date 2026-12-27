<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Inbound\InboundQueue;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;

/**
 * The job `fakturoid.final` (`advance.final_trigger = on_full_payment`, spec §11.4): the final invoice of an order
 * whose tax-document proforma is paid in full, dated by its last payment. Queued by CaptureRecorder from a fresh read
 * of the paid proforma, so a wait (a tax document still missing) ends with the next read that records it.
 */
final class FinalInvoiceJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.final';
    public const ATTEMPTS = 8;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly OrderReader $orders,
        private readonly FinalInvoices $finals,
        private readonly OutcomeMapper $mapper,
        private readonly ReviewQueue $reviews,
        private readonly ?EmailPolicy $emails = null,
    ) {
    }

    public static function request(Connection $connection, string $orderSource, string $orderLocalId, string $suppliedOn): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'order_source' => $orderSource, 'order_local_id' => $orderLocalId, 'supplied_on' => $suppliedOn],
            new ExecutionContext(InboundQueue::SOURCE, $connection->id(), $connection->environment()), 'final:' . $connection->id() . ':' . $orderSource . ':' . $orderLocalId, '',
            new RetryPolicy(self::ATTEMPTS, 60, 3600));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $localId = (string) ($request->payload['order_local_id'] ?? '');

        if (!(bool) $this->clients->settings()->get(null, 'enabled', true)) {
            return JobOutcome::succeeded(['order_local_id' => $localId, 'skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the order is gone.');
        }

        if (FinalInvoices::trigger($connection, $this->clients->settings()) !== FinalInvoices::ON_FULL_PAYMENT) {
            return JobOutcome::succeeded(['order_local_id' => $localId, 'skipped' => 'trigger']);
        }

        try {
            $order = $this->orders->read($connection, $localId);

            if ($order->source !== (string) ($request->payload['order_source'] ?? '')) {
                return JobOutcome::succeeded(['order_local_id' => $localId, 'skipped' => 'other_source']);
            }

            $suppliedOn = (string) ($request->payload['supplied_on'] ?? '');
            $settle = fn (): array => $this->finals->settle($connection, $order, $this->clients->forConnection($connection), FinalInvoices::ON_FULL_PAYMENT, $suppliedOn);

            // The job runs outside the event that led to it, so the day of the last payment tells the shop's history.
            return JobOutcome::succeeded($this->emails === null ? $settle() : $this->emails->since($connection, $suppliedOn, $settle));
        } catch (NotOurOrder $e) {
            if (!$e->undecided()) {
                return JobOutcome::succeeded((array) $e->decision->outcome()?->receipt + ['order_local_id' => $localId]);
            }

            // No delivery that aFina could wake: the hourly pass queues it again until the order is decided.
            $this->finals->park($connection, $order, (string) ($request->payload['supplied_on'] ?? ''), []);

            return JobOutcome::succeeded(['order_local_id' => $localId, 'waiting' => $e->errorCode, 'parked' => true]);
        } catch (WaitingFor $e) {
            // Parked on its reviews, however long they stay open: the hourly pass queues it again once all are closed.
            if ($e->errorCode === WaitingFor::AWAITING_REVIEW && isset($order)) {
                $this->finals->park($connection, $order, (string) ($request->payload['supplied_on'] ?? ''), $e->wakeOn);

                return JobOutcome::succeeded(['order_local_id' => $localId, 'waiting' => $e->errorCode, 'parked' => true]);
            }

            // Queued again by the read that records what it waits for.
            return JobOutcome::succeeded(['order_local_id' => $localId, 'waiting' => $e->errorCode]);
        } catch (ReviewRequired $e) {
            $item = $this->reviews->raise($connection->id(), $connection->environment(), $e->errorCode, $e->subjectKey, $e->details);

            return JobOutcome::succeeded(['order_local_id' => $localId, 'review' => $e->errorCode, 'review_id' => $item->id]);
        } catch (OrderRefused $e) {
            return JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        } catch (RateLimited $e) {
            return JobOutcome::retry($e->getMessage(), max(1, $e->retryAfterSeconds));
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }
}
