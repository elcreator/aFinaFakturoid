<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * `invoice.create` (spec §18): one invoice per order and connection, through the OperationRunner with adoption by
 * `custom_id`. Fakturoid has no idempotency key and issues and numbers an invoice as it is created (A.12), so:
 *
 * - the effect first looks the custom_id up: one invoice adopts it, several are the review IN_DOUBT_AMBIGUOUS and
 *   nothing is created, none creates it;
 * - an answer lost after sending leaves the operation unknown; its recovery decides nothing until the last send is
 *   older than the HTTP timeout plus `operations.absent_margin_seconds` (a send may still land), then is the same
 *   lookup: one invoice adopts it, several are IN_DOUBT_AMBIGUOUS, none is absent;
 * - a definite refusal (422, 403) leaves the operation pending, so the same key creates the invoice once the cause is
 *   fixed, and is thrown as it is.
 *
 * The operation's body is the custom_id only: the payload changes between attempts (the date of issue).
 */
final class InvoiceIssuer
{
    public const SCOPE = 'fakturoid.invoice.write';

    /** The last error of an operation whose lookup found several invoices. */
    private const SEVERAL = 'IN_DOUBT_AMBIGUOUS: several invoices carry the custom_id';

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** @throws FakturoidException ReviewRequired, InDoubt, Transient or Fakturoid's refusal */
    public function issue(Connection $connection, OrderSnapshot $order, InvoiceDraft $draft, FakturoidClient $client): IssuedInvoice
    {
        $customId = (string) $draft->payload['custom_id'];
        $key = self::key('afinafakturoid/' . $connection->id() . '/invoice.create/order-' . $order->source . '-' . $order->localId);
        $request = new OperationRequest(
            idempotencyKey: $key,
            class: OperationClass::NORMAL_WRITE,
            body: ['custom_id' => $customId],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . substr(hash('sha256', $customId), 0, 32),
            recovery: RecoveryStrategy::QUERY,
        );

        $refused = null;
        $result = $this->runner->run(
            $request,
            function () use ($client, $draft, $customId, $order, &$refused): array {
                try {
                    $found = $this->lookup($client, $customId);
                } catch (FakturoidException $e) {
                    $refused = $e; // a failed read wrote nothing

                    throw new OperationNotSentException($e->getMessage());
                }

                if (count($found) > 1) {
                    $refused = $this->ambiguous($order, $found);

                    throw new OperationNotSentException(self::SEVERAL);
                }

                if ($found !== []) {
                    return IssuedInvoice::fromApi($found[0], $order->currency, true)->toArray();
                }

                try {
                    return IssuedInvoice::fromApi($client->post('invoices.json', $draft->payload)->data, $order->currency)->toArray();
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e; // a 5xx or an unreadable answer to the write: it may have been applied
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }
            },
            fn (OperationContext $context): Recovery => $this->recover($connection, $client, $customId, $context),
        );

        if ($result->succeeded() && (int) ($result->result['id'] ?? 0) > 0) {
            return IssuedInvoice::fromArray((array) $result->result);
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $refused;
        }

        if (str_starts_with((string) $result->error, 'IN_DOUBT_AMBIGUOUS')) {
            throw $this->ambiguous($order, $this->lookup($client, $customId));
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is issuing the invoice of this order right now.', null, false);
        }

        throw new InDoubt('Whether Fakturoid issued the invoice is not known yet; it is looked up by custom_id before anything is sent again.');
    }

    /** Lowercase ASCII up to 191 bytes; a longer key keeps its readable start and a hash (spec §18.1). */
    public static function key(string $key): string
    {
        return strlen($key) <= 191 ? $key : substr($key, 0, 191 - 35) . '/h-' . substr(hash('sha256', $key), 0, 32);
    }

    /** @return list<array<string, mixed>> invoices (not proformas or other documents) carrying the custom_id */
    private function lookup(FakturoidClient $client, string $customId): array
    {
        return array_values(array_filter(
            $client->get('invoices.json', ['custom_id' => $customId])->data,
            static fn ($i) => is_array($i) && is_numeric($i['id'] ?? null) && ($i['custom_id'] ?? $customId) === $customId
                && in_array($i['document_type'] ?? 'invoice', ['invoice', null], true),
        ));
    }

    /** @param list<array<string, mixed>> $found */
    private function ambiguous(OrderSnapshot $order, array $found): ReviewRequired
    {
        $ids = array_map(static fn (array $i) => (int) $i['id'], $found);

        return new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, count($ids) . ' Fakturoid invoices carry the custom_id of the order (' . implode(', ', array_slice($ids, 0, 10)) . '); none was adopted and none created.',
            SubjectResolver::orderKey($order), ['invoice_ids' => array_slice($ids, 0, 20)]);
    }

    /** Nothing is decided before the last send is older than the HTTP timeout plus the margin (§18.2). */
    private function recover(Connection $connection, FakturoidClient $client, string $customId, OperationContext $context): Recovery
    {
        try {
            $found = $this->lookup($client, $customId);
        } catch (FakturoidException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        // Another send may still land until the window ends and add a second invoice with the custom_id.
        if ($sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $margin) {
            return Recovery::inconclusive('the create may still be in flight');
        }

        if (count($found) === 1) {
            return Recovery::found(IssuedInvoice::fromApi($found[0], (string) ($found[0]['currency'] ?? ''))->toArray());
        }

        return $found === [] ? Recovery::absent() : Recovery::inconclusive(self::SEVERAL);
    }
}
