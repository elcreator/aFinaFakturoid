<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;

/**
 * The job `fakturoid.followup` (spec §11.3): records in K44 a document Fakturoid issued after a payment of one of the
 * package's proformas, once the proforma's sync (DocumentSync) names it:
 *
 * - the paid final invoice (`final_invoice_paid`) whose `related_id` is the proforma: an `invoice`, referenced as the
 *   order's invoice, so no second invoice is issued and it is watched like one;
 * - a tax document of a payment (`tax_document`) that the proforma's `payments[].tax_document_id` names: a
 *   `tax_invoice`, referenced per document (`tax_document:<id>`).
 *
 * Both are recorded as Fakturoid issued them (read back here), with the PDF role stored for the buyer the proforma was
 * issued to, and then watched by the poller as the proforma is; a document that is not tied to the proforma, or whose
 * role is not known, is left alone.
 */
final class FollowupJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.followup';

    public const ATTEMPTS = 8;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly InboundTargets $targets,
        private readonly OrderReferences $references,
        private readonly DocumentRecorder $documents,
        /** @var \Closure(Connection, int): void|null Poller::openDocumentCreated(), as for the proforma */
        private readonly ?\Closure $recorded = null,
        private readonly ?EmailPolicy $emails = null,
    ) {
    }

    /** The job for one follow-up document of the proforma `$proforma`, folded per connection and document. */
    public static function request(InboundTarget $proforma, int $documentId): JobRequest
    {
        return new JobRequest(
            self::TYPE,
            1,
            ['connection_id' => $proforma->connectionId, 'proforma_id' => $proforma->invoiceId, 'document_id' => $documentId],
            new ExecutionContext(InboundQueue::SOURCE, $proforma->connectionId, $proforma->environment),
            'followup:' . $documentId,
            '',
            new RetryPolicy(self::ATTEMPTS, 60, 3600),
        );
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $proformaId = (int) ($request->payload['proforma_id'] ?? 0);
        $documentId = (int) ($request->payload['document_id'] ?? 0);

        if (!(bool) $this->clients->settings()->get(null, 'enabled', true)) {
            return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the proforma is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::retry("The Fakturoid connection is {$connection->status()}; the document is recorded once it is usable.", 3600);
        }

        $target = $this->targets->find($connection, $proformaId);

        if ($target === null || $target->role !== OrderReferences::ROLE_PROFORMA || $documentId <= 0 || $documentId === $proformaId) {
            return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'unknown_proforma']);
        }

        $currency = $target->issued?->currency ?: 'CZK';
        // The order as its proforma reference knows it: K44 links and the reference need no more.
        $order = new OrderSnapshot($target->orderSource, $target->orderLocalId, null, 0, $target->environment, null, null, [], [], 0, 0, '', '', $currency,
            new Money(0, $currency), [], false);
        $role = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);
        $role = is_string($role['legal_role'] ?? null) ? $role['legal_role'] : null;

        try {
            $client = $this->clients->forConnection($connection);
            $data = (array) $client->get("invoices/{$documentId}.json")->data;
            $type = (string) ($data['document_type'] ?? '');

            if ($type === 'invoice' && (int) ($data['related_id'] ?? 0) === $proformaId) {
                $existing = $this->references->invoice($connection, $order);

                if ($existing !== null && $existing->id !== $documentId) {
                    return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'invoice_exists']);
                }

                $reference = OrderReferences::ROLE_INVOICE;
            } elseif ($type === 'tax_document' && in_array($documentId, self::taxDocuments((array) $client->get("invoices/{$proformaId}.json")->data), true)) {
                $reference = OrderReferences::ROLE_TAX_DOCUMENT . ':' . $documentId;
            } else {
                return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'unrelated']);
            }

            if ($role === null) {
                return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'role_unknown']);
            }

            // Fakturoid issued it for a payment, as this package asked it to; an old payment is history and e-mails nobody.
            $issued = IssuedInvoice::fromApi($data, $currency);
            $record = fn (): array => $this->documents->record($connection, $order, $issued, $client, $reference, $role);
            $recorded = $this->emails === null ? $record() : $this->emails->since($connection, $issued->taxableOn ?? $issued->issuedOn ?? '9999-12-31', $record);

            // Watched from now on, so the daily reconcile finds it changed or deleted in Fakturoid.
            if ($this->recorded !== null) {
                ($this->recorded)($connection, $documentId);
            }

            return JobOutcome::succeeded(['document_id' => $documentId, 'k44' => $recorded['document_id'], 'reference' => $reference]);
        } catch (NotFound) {
            return JobOutcome::succeeded(['document_id' => $documentId, 'skipped' => 'gone']);
        } catch (RateLimited $e) {
            return JobOutcome::retry($e->getMessage(), max(1, $e->retryAfterSeconds));
        } catch (ConnectionInactive $e) {
            return JobOutcome::retry($e->getMessage(), 3600);
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }

    /**
     * The follow-up documents a proforma names: its final invoice (`related_id`) and the tax documents of its payments.
     *
     * @param array<string, mixed> $proforma
     * @return list<int>
     */
    public static function named(array $proforma): array
    {
        $ids = [(int) ($proforma['related_id'] ?? 0), ...self::taxDocuments($proforma)];

        return array_values(array_unique(array_filter($ids, static fn (int $id) => $id > 0)));
    }

    /**
     * @param array<string, mixed> $proforma
     * @return list<int>
     */
    private static function taxDocuments(array $proforma): array
    {
        return array_values(array_filter(array_map(static fn ($p) => is_array($p) ? (int) ($p['tax_document_id'] ?? 0) : 0, (array) ($proforma['payments'] ?? [])),
            static fn (int $id) => $id > 0));
    }
}
