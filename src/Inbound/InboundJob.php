<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFinaFakturoid\Advances\CaptureRecorder;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;

/**
 * The job `fakturoid.inbound`: reads one of the package's documents from Fakturoid again and brings it up to date
 * (DocumentSync). Queued by webhooks and the poller with ids only, so what it does depends on Fakturoid now, not on
 * the event that woke it. A document Fakturoid no longer has (404) is a review, not a failure.
 */
final class InboundJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.inbound';

    public const ATTEMPTS = 8;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly InboundTargets $targets,
        private readonly DocumentSync $sync,
        private readonly ?CaptureRecorder $captures = null,
        private readonly ?InvoiceLocker $locker = null,
    ) {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $invoiceId = (int) ($request->payload['invoice_id'] ?? 0);

        if (!(bool) $this->clients->settings()->get(null, 'enabled', true)) {
            return JobOutcome::succeeded(['invoice_id' => $invoiceId, 'skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the document is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::retry("The Fakturoid connection is {$connection->status()}; the document is read once it is usable.", 3600);
        }

        $target = $this->targets->find($connection, $invoiceId);

        if ($target === null) {
            return JobOutcome::succeeded(['invoice_id' => $invoiceId, 'skipped' => 'unknown_document']);
        }

        try {
            $client = $this->clients->forConnection($connection);
            $invoice = $client->get("invoices/{$invoiceId}.json")->data;
            $invoice = is_array($invoice) ? $invoice : [];
            // A detail read just made: one job per document runs at a time, so the same version is applied again.
            $receipt = $this->sync->apply($connection, $target, $invoice, fresh: true);

            // Payments of a proforma: advances and captures of bank payments (FK08), from this fresh read only.
            if ($this->captures !== null && !isset($receipt['skipped']) && $target->role === OrderReferences::ROLE_PROFORMA) {
                $receipt['advances'] = $this->captures->record($connection, $target, $invoice, $client);
            }

            if ($this->locker !== null && !isset($receipt['skipped']) && ($lock = $this->locker->lock($connection, $target, $invoice, $client)) !== null) {
                $receipt['lock'] = $lock;
            }

            return JobOutcome::succeeded($receipt);
        } catch (NotFound) {
            return JobOutcome::succeeded($this->sync->removed($target));
        } catch (RateLimited $e) {
            return JobOutcome::retry($e->getMessage(), max(1, $e->retryAfterSeconds));
        } catch (ConnectionInactive $e) {
            return JobOutcome::retry($e->getMessage(), 3600);
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }
}
