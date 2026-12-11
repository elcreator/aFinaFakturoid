<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * `invoice.lock_after_paid` (spec §10, A.22): once the package's invoice is paid in full, `fire.json?event=lock` locks
 * it in Fakturoid. Runs from the inbound job after the document was read and applied, never inside its transaction.
 * A refusal (a locked or changed document) is not retried: the invoice stays as it is.
 */
final class InvoiceLocker
{
    public const SCOPE = 'fakturoid.document.lock';

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly Settings $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $invoice the document just read
     * @return string|null `locked`, `existing`, `refused`; null when nothing applies
     * @throws FakturoidException a retryable failure or an answer that may have been applied
     */
    public function lock(Connection $connection, InboundTarget $target, array $invoice, FakturoidClient $client): ?string
    {
        if ($target->role !== OrderReferences::ROLE_INVOICE
            || !(bool) $this->settings->get($connection, 'invoice.lock_after_paid', false)
            || ($invoice['status'] ?? null) !== 'paid' || ($invoice['cancelled_at'] ?? null) !== null) {
            return null;
        }

        if (($invoice['locked_at'] ?? null) !== null) {
            return 'existing';
        }

        $id = $target->invoiceId;
        $refused = null;
        $stale = false;
        $result = $this->runner->run(
            new OperationRequest(
                idempotencyKey: InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/document.lock/' . $id),
                class: OperationClass::NORMAL_WRITE,
                body: ['document_id' => $id, 'event' => 'lock'],
                scope: self::SCOPE,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'invoice:' . $id,
                recovery: RecoveryStrategy::QUERY,
            ),
            function (OperationContext $context) use ($client, $id, &$refused, &$stale): array {
                try {
                    $fresh = (array) $client->get("invoices/{$id}.json")->data;

                    if (self::locked($fresh)) {
                        return ['locked' => $id, 'existing' => true];
                    }

                    // The document read by the caller may be older than this read: lock only what is still paid.
                    if (($fresh['status'] ?? null) !== 'paid' || ($fresh['cancelled_at'] ?? null) !== null) {
                        $stale = true;

                        throw new OperationNotSentException("Document {$id} is no longer paid in full.");
                    }

                    $client->post("invoices/{$id}/fire.json", null, ['event' => 'lock']);
                } catch (ValidationFailed|PolicyRefused $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                return ['locked' => $id];
            },
            static function (OperationContext $context) use ($client, $id): Recovery {
                try {
                    return self::locked((array) $client->get("invoices/{$id}.json")->data)
                        ? Recovery::found(['locked' => $id, 'existing' => true]) : Recovery::absent();
                } catch (FakturoidException $e) {
                    return Recovery::inconclusive($e->errorCode);
                }
            },
        );

        if ($result->succeeded()) {
            return ($result->result['existing'] ?? false) ? 'existing' : 'locked';
        }

        if ($stale) {
            return null;
        }

        if ($refused instanceof ValidationFailed || $refused instanceof PolicyRefused) {
            return 'refused';
        }

        // Retryable: the operation stays open and the next attempt recovers it by reading the document, never by sending again.
        throw $refused ?? new Transient(Transient::UNKNOWN, "Whether Fakturoid locked document {$id} is not known yet; it is read again before anything is sent.");
    }

    /** @param array<string, mixed> $invoice */
    private static function locked(array $invoice): bool
    {
        return ($invoice['locked_at'] ?? null) !== null;
    }
}
