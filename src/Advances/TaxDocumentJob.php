<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Inbound\DocumentSync;
use Elcreator\aFinaFakturoid\Inbound\InboundQueue;
use Elcreator\aFinaFakturoid\Inbound\InboundTarget;
use Elcreator\aFinaFakturoid\Inbound\InboundTargets;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The job `fakturoid.taxdoc` (spec §11.5, A.20): the tax document of one payment of a proforma issued under the
 * scenario `tax_document`, one per payment, a partial one too (LB-CZ-VAT-20A-2), through
 * `POST invoices/{proforma}/payments/{payment}/create_tax_document.json`.
 *
 * Only for a row awaiting its document whose money is in the shop (the package's own payment, or a captured bank
 * payment), never while the proforma's hold is open, and only for an order aFina gives to Fakturoid (OrderClaims): an
 * undecided one is tried again by the hourly pass. The operation `taxdoc.create` reads the proforma right before
 * the POST: a payment that has its tax document already (Fakturoid may issue it itself) is taken as it is, a payment
 * gone is nothing. Fakturoid has no custom_id for it, so recovery reads `payments[].tax_document_id` again (absent only
 * after the send window). 422 is read back too; still without a document it is the review ADVANCE_DOCUMENT_REFUSED.
 * The document is then recorded by the proforma's next sync (queued here): the row, the wake of deliveries waiting
 * for it and K44 (FollowupJob). Nothing is ever back-dated.
 *
 * Never after the deadline (Advances::late(), LB-CZ-VAT-28-8, LB-SK-VAT-73-1B): checked when the job starts and again
 * under the proforma's lock right before the POST, so a job queued in time that runs late sends nothing. The row is
 * then overdue with ADVANCE_DOCUMENT_OVERDUE, and only `fakturoid:advances --issue-late` lets the tax document out, once.
 */
final class TaxDocumentJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.taxdoc';
    public const SCOPE = 'fakturoid.taxdoc.write';
    public const ATTEMPTS = 8;
    public const REFUSED = 'ADVANCE_DOCUMENT_REFUSED';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly InboundTargets $targets,
        private readonly Advances $advances,
        private readonly OperationRunner $runner,
        private readonly ProformaExporter $proformas,
        private readonly ReviewQueue $reviews,
        private readonly InboundQueue $inbound,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly OrderClaims $claims = new OrderClaims(),
        private readonly ?OrderReader $orders = null,
    ) {
    }

    /** The job for one payment, folded per connection and payment. */
    public static function request(Connection $connection, int $proformaId, int $paymentId): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'proforma_id' => $proformaId, 'payment_id' => $paymentId],
            new ExecutionContext(InboundQueue::SOURCE, $connection->id(), $connection->environment()), 'taxdoc:' . $connection->id() . ':' . $paymentId, '',
            new RetryPolicy(self::ATTEMPTS, 60, 3600));
    }

    public static function operationKey(Connection $connection, int $proformaId, int $paymentId): string
    {
        return self::operationKeyOf($connection->id(), $proformaId, $paymentId);
    }

    public static function operationKeyOf(string $connectionId, int $proformaId, int $paymentId): string
    {
        return InvoiceIssuer::key("afinafakturoid/{$connectionId}/taxdoc.create/{$proformaId}/{$paymentId}");
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $proformaId = (int) ($request->payload['proforma_id'] ?? 0);
        $paymentId = (int) ($request->payload['payment_id'] ?? 0);
        $skip = static fn (string $why): JobOutcome => JobOutcome::succeeded(['payment_id' => $paymentId, 'skipped' => $why]);

        if (!(bool) $this->clients->settings()->get(null, 'enabled', true)) {
            return $skip('disabled');
        }

        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the proforma is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::retry("The Fakturoid connection is {$connection->status()}; the tax document is issued once it is usable.", 3600);
        }

        $target = $this->targets->find($connection, $proformaId);
        $row = $this->advances->find($connection->id(), $paymentId);

        if ($target === null || $target->role !== OrderReferences::ROLE_PROFORMA || $row === null || (int) $row->proforma_id !== $proformaId) {
            return $skip('unknown_payment');
        }

        if ($row->scenario !== AdvanceScenario::TAX_DOCUMENT || $row->tax_document_id !== null || !in_array($row->status, [Advances::AWAITING, Advances::OVERDUE], true)) {
            return $skip('not_awaiting');
        }

        if ($row->capture_status !== Advances::CAPTURED) {
            return $skip('money_not_in_shop');
        }

        if ($this->late($connection, $proformaId, $paymentId)) {
            return $skip('deadline_passed');
        }

        $intent = $this->proformas->findRecoverable($target->orderLocalId, $target->orderSource, $connection->id());

        if ($intent !== null && $intent->held() && $this->reviews->find((int) $intent->holdReviewId)?->isOpen()) {
            return $skip('proforma_held');
        }

        try {
            $this->claims->claim($this->order($connection, $target, (string) $row->currency), $connection);
            $client = $this->clients->forConnection($connection);
            $documentId = $this->create($connection, $client, $proformaId, $paymentId);

            if ($documentId === 'late') {
                // Raised again outside the operation, whose own writes may not outlive the refusal.
                $this->late($connection, $proformaId, $paymentId);

                return $skip('deadline_passed');
            }
        } catch (NotOurOrder $e) {
            return $e->undecided() ? JobOutcome::succeeded(['payment_id' => $paymentId, 'waiting' => $e->errorCode])
                : JobOutcome::succeeded((array) $e->decision->outcome()?->receipt + ['payment_id' => $paymentId]);
        } catch (NotFound) {
            return $skip('gone');
        } catch (RateLimited $e) {
            return JobOutcome::retry($e->getMessage(), max(1, $e->retryAfterSeconds));
        } catch (ConnectionInactive $e) {
            return JobOutcome::retry($e->getMessage(), 3600);
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }

        if ($documentId === 'pending') {
            return JobOutcome::retry('Whether Fakturoid issued the tax document is not known yet; the proforma is read again before anything is sent.', 120);
        }

        if ($documentId === null) {
            $item = $this->reviews->raise($connection->id(), $connection->environment(), self::REFUSED, 'fakturoid_payment:' . $paymentId,
                ['order_local_id' => $target->orderLocalId, 'proforma_id' => $proformaId, 'payment_id' => $paymentId]);

            return JobOutcome::succeeded(['payment_id' => $paymentId, 'review' => self::REFUSED, 'review_id' => $item->id]);
        }

        if ($documentId === 'gone') {
            return $skip('payment_gone');
        }

        $this->inbound->enqueue($connection, $proformaId);

        return JobOutcome::succeeded(['payment_id' => $paymentId, 'tax_document_id' => $documentId]);
    }

    /** The order as the shop has it, or only its identity when the shop no longer gives it. */
    private function order(Connection $connection, InboundTarget $target, string $currency): OrderSnapshot
    {
        try {
            $order = $this->orders?->snapshot($target->orderLocalId);
        } catch (OrderRefused) {
            $order = null;
        }

        return $order !== null && $order->source === $target->orderSource && $order->environment === $connection->environment() ? $order
            : OrderClaims::standIn($connection, $target->orderSource, $target->orderLocalId, $currency);
    }

    /**
     * @return int|string|null the tax document's id; `gone` (no such payment); `pending` (in doubt); `late` (the deadline
     *     passed meanwhile: nothing sent); null when Fakturoid refused it
     * @throws FakturoidException
     */
    private function create(Connection $connection, FakturoidClient $client, int $proformaId, int $paymentId): int|string|null
    {
        $refused = false;
        $late = false;
        $result = $this->runner->run(
            new OperationRequest(
                idempotencyKey: self::operationKey($connection, $proformaId, $paymentId),
                class: OperationClass::FINANCIAL_WRITE,
                body: ['proforma_id' => $proformaId, 'payment_id' => $paymentId],
                scope: self::SCOPE,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'invoice:' . $proformaId,
                recovery: RecoveryStrategy::QUERY,
            ),
            function (OperationContext $context) use ($connection, $client, $proformaId, $paymentId, &$refused, &$late): array {
                try {
                    $found = self::documentOf($client, $proformaId, $paymentId);
                } catch (FakturoidException $e) {
                    throw new OperationNotSentException($e->getMessage());
                }

                if ($found !== null) {
                    return ['tax_document_id' => $found, 'existing' => true];
                }

                if ($this->late($connection, $proformaId, $paymentId)) {
                    $late = true;

                    throw new OperationNotSentException('The deadline of the tax document has passed; a person decides.');
                }

                try {
                    $payment = (array) $client->post("invoices/{$proformaId}/payments/{$paymentId}/create_tax_document.json")->data;
                } catch (ValidationFailed) {
                    // Refused (perhaps it exists already): what Fakturoid holds now decides.
                    $after = self::documentOf($client, $proformaId, $paymentId);

                    if ($after === null) {
                        // Not stored under the key: the next attempt (the hourly pass) asks Fakturoid again.
                        $refused = true;

                        throw new OperationNotSentException('Fakturoid refused the tax document.');
                    }

                    return ['tax_document_id' => $after, 'existing' => true];
                }

                return ['tax_document_id' => (int) ($payment['tax_document_id'] ?? 0) > 0 ? (int) $payment['tax_document_id'] : self::documentOf($client, $proformaId, $paymentId)];
            },
            function (OperationContext $context) use ($connection, $client, $proformaId, $paymentId): Recovery {
                try {
                    $found = self::documentOf($client, $proformaId, $paymentId);
                } catch (FakturoidException $e) {
                    return Recovery::inconclusive($e->errorCode);
                }

                if ($found !== null) {
                    return Recovery::found(['tax_document_id' => $found, 'existing' => true]);
                }

                $sent = $context->lastDispatchedAt ?? $context->createdAt;
                $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

                return $sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $margin
                    ? Recovery::inconclusive('the tax document may still be in flight') : Recovery::absent();
            },
        );

        if ($refused) {
            return null;
        }

        if ($late) {
            return 'late';
        }

        if (!$result->succeeded()) {
            return 'pending';
        }

        $id = $result->result['tax_document_id'] ?? null;

        return is_int($id) && $id > 0 ? $id : ($id === -1 ? 'gone' : null);
    }

    /**
     * Whether the row's deadline has passed without a person's leave, read under the proforma's lock; the row is then
     * overdue with ADVANCE_DOCUMENT_OVERDUE (raised once).
     */
    private function late(Connection $connection, int $proformaId, int $paymentId): bool
    {
        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $proformaId, $paymentId): bool {
            Locks::hold($db, DocumentSync::LOCK . $connection->id() . ':' . $proformaId);
            $row = $this->advances->find($connection->id(), $paymentId, $db);

            if ($row === null || !Advances::late($connection, $this->settings, $this->clock->now(), $row)) {
                return false;
            }

            if ($row->alerted !== 'overdue') {
                AdvanceDeadlines::alert($db, $this->advances, $this->reviews, $connection, $row, 'overdue');
            }

            return true;
        });
    }

    /**
     * The tax document the proforma's payment names now; -1 when the payment is not on the proforma any more.
     *
     * @throws FakturoidException
     */
    private static function documentOf(FakturoidClient $client, int $proformaId, int $paymentId): ?int
    {
        $proforma = (array) $client->get("invoices/{$proformaId}.json")->data;

        foreach (is_array($proforma['payments'] ?? null) ? $proforma['payments'] : [] as $payment) {
            if (is_array($payment) && (int) ($payment['id'] ?? 0) === $paymentId) {
                return (int) ($payment['tax_document_id'] ?? 0) > 0 ? (int) $payment['tax_document_id'] : null;
            }
        }

        return -1;
    }
}
