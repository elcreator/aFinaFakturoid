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
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;

/**
 * `invoice.create` and `proforma.create` (spec §18): one document of each type per order and connection, through the
 * OperationRunner with adoption by `custom_id`. Fakturoid has no idempotency key and issues and numbers a document as
 * it is created (A.12), so:
 *
 * - the effect first looks the custom_id up: one invoice adopts it, several are the review IN_DOUBT_AMBIGUOUS and
 *   nothing is created, none creates it;
 * - an answer lost after sending leaves the operation unknown; its recovery decides nothing until the last send is
 *   older than the HTTP timeout plus `operations.absent_margin_seconds` (a send may still land), then is the same
 *   lookup: one invoice adopts it, several are IN_DOUBT_AMBIGUOUS, none is absent;
 * - a definite refusal (422, 403) leaves the operation pending, so the same key creates the invoice once the cause is
 *   fixed, and is thrown as it is;
 * - whether Fakturoid is to email the document (EmailPolicy) is decided right before the create and kept with its
 *   result; an adopted document is never emailed, one found after a lost answer included. With aFina's ledger of e-mails
 *   aFina decides instead, and is told whether the package has a create of its own on record (IssuedInvoice::OWN).
 *
 * The operation's body is the custom_id (and the type of a proforma): the payload changes between attempts (the
 * date of issue). The custom_id is the intent's (IssueIntents), fixed by the first attempt.
 */
final class InvoiceIssuer
{
    public const SCOPE = 'fakturoid.invoice.write';

    public const INVOICE = 'invoice';
    public const PROFORMA = 'proforma';
    public const FINAL = 'final_invoice';
    /** A correction of an invoice (FK09, A.18): one per invoice. */
    public const CORRECTION = 'correction';

    /** The last error of an operation whose lookup found several documents. */
    private const SEVERAL = 'IN_DOUBT_AMBIGUOUS: several documents carry the custom_id';

    private readonly IssueIntents $intents;

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly Settings $settings,
        private readonly Clock $clock,
        ?IssueIntents $intents = null,
        private readonly ?EmailPolicy $emails = null,
    ) {
        $this->intents = $intents ?? new IssueIntents();
    }

    /**
     * The invoice of the order. `$guard` runs right before the POST under the order's lock and throws to stop it
     * (rule 4: no invoice next to a proforma that may exist). `$actor` (`mcp:<id>`, `console`) is kept on the intent.
     *
     * @param \Closure(ConnectionInterface): void|null $guard
     * @throws FakturoidException ReviewRequired, InDoubt, Transient or Fakturoid's refusal
     */
    public function issue(Connection $connection, OrderSnapshot $order, InvoiceDraft $draft, FakturoidClient $client, ?\Closure $guard = null, ?string $actor = null): IssuedInvoice
    {
        $key = self::invoiceKey($connection, $order);
        $intent = $this->intents->open($connection, $order, self::INVOICE, $key, (string) $draft->payload['custom_id'], null, $actor);

        return $this->create($connection, $order, $draft->payload, $client, $intent, ['total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency], $guard);
    }

    /**
     * Creates the document of the intent through the OperationRunner, with adoption by the intent's custom_id (the one
     * its first attempt sent). In the effect, when the lookup finds nothing: `$beforeSend` (requests allowed, no lock;
     * a FakturoidException it throws stops the send), then IssueIntents::claim() records `$claim` under the order's
     * lock after `$guard`, then the POST. An attempt that does not leave gives its claim back.
     *
     * @param array<string, mixed> $payload the body; its custom_id is replaced by the intent's
     * @param array{variable_symbol?: ?string, total_minor?: ?int, currency?: ?string, terms?: array<string, mixed>} $claim
     * @param \Closure(ConnectionInterface): void|null $guard
     * @param \Closure(): void|null $beforeSend
     * @param OperationClass $class a correction is a financial write (spec §18.1)
     * @throws FakturoidException ReviewRequired, InDoubt, Transient or Fakturoid's refusal
     */
    public function create(Connection $connection, OrderSnapshot $order, array $payload, FakturoidClient $client, IssueIntent $intent, array $claim = [],
        ?\Closure $guard = null, ?\Closure $beforeSend = null, OperationClass $class = OperationClass::NORMAL_WRITE): IssuedInvoice
    {
        $type = $intent->documentType;
        $customId = $intent->customId;
        $payload['custom_id'] = $customId;
        $origin = $intent->mayExist() ? IssuedInvoice::OWN : IssuedInvoice::FOUND;
        $request = self::request($connection, $intent, $class);

        $refused = null;
        $publicUrl = null; // kept out of the operation's stored result
        $result = $this->runner->run(
            $request,
            function () use ($connection, $client, $payload, $customId, $type, $order, $intent, $claim, $guard, $beforeSend, $origin, &$refused, &$publicUrl): array {
                try {
                    $found = $this->lookup($client, $customId, $type);
                } catch (FakturoidException $e) {
                    $refused = $e; // a failed read wrote nothing

                    throw new OperationNotSentException($e->getMessage());
                }

                if (count($found) > 1) {
                    $refused = $this->ambiguous($order, $found, $type);

                    throw new OperationNotSentException(self::SEVERAL);
                }

                if ($found !== []) {
                    $adopted = IssuedInvoice::fromApi($found[0], $order->currency, true)->withMail($origin);
                    $publicUrl = $adopted->publicUrl;

                    return $adopted->toArray();
                }

                try {
                    if ($beforeSend !== null) {
                        $beforeSend();
                    }

                    $previous = $this->intents->claim($intent, $claim, $guard ?? static function (): void {
                    }, $this->clock->now());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                $emailDue = $this->emails?->due($connection, $type) ?? false;

                try {
                    $created = IssuedInvoice::fromApi($client->post('invoices.json', $payload)->data, $order->currency, false, $emailDue);
                    $publicUrl = $created->publicUrl;

                    return $created->toArray();
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e; // a 5xx or an unreadable answer to the write: it may have been applied
                    }

                    $refused = $e;
                    $this->intents->restore($intent, $previous);

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;
                    $this->intents->restore($intent, $previous);

                    throw new OperationNotSentException($e->getMessage());
                }
            },
            function (OperationContext $context) use ($connection, $client, $customId, $type, $origin, &$publicUrl): Recovery {
                return $this->recover($connection, $client, $customId, $type, $context, $origin, $publicUrl);
            },
        );

        if ($result->succeeded() && (int) ($result->result['id'] ?? 0) > 0) {
            $issued = IssuedInvoice::fromArray((array) $result->result)->withPublicUrl($publicUrl);
            $this->intents->issued($intent, $issued->id, $issued->variableSymbol);

            return $issued;
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $refused;
        }

        if (str_starts_with((string) $result->error, 'IN_DOUBT_AMBIGUOUS')) {
            throw $this->ambiguous($order, $this->lookup($client, $customId, $type), $type);
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, "Another worker is issuing the {$type} of this order right now.", null, false);
        }

        throw new InDoubt("Whether Fakturoid issued the {$type} is not known yet; it is looked up by custom_id before anything is sent again.");
    }

    /**
     * Only looks up the document of an intent that may exist, as a create would recover it; never sends. Null when
     * Fakturoid has none after the send window: the intent is then forgotten.
     *
     * @throws FakturoidException ReviewRequired, or InDoubt while a lost create may still land
     */
    public function find(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent): ?IssuedInvoice
    {
        $absent = false;

        try {
            $found = $this->create($connection, $order, [], $client, $intent, [], static function () use (&$absent): void {
                $absent = true;

                throw new Transient(Transient::UNKNOWN, 'The document is only looked up, not created.', null, false);
            });

            // Looked up for an order that is cancelled, gone or another service's: never emailed.
            return $found->with(['email_due' => false, 'mail' => IssuedInvoice::UNMAILED]);
        } catch (FakturoidException $e) {
            if (!$absent) {
                throw $e;
            }

            $this->intents->forget($intent);

            return null;
        }
    }

    /**
     * The answer kept with the create of the intent's document, for one read back from Fakturoid after a crash before it was
     * recorded: whether its email is due and whose document it is, never decided anew. Null when nothing was kept.
     */
    public function kept(Connection $connection, FakturoidClient $client, IssueIntent $intent): ?IssuedInvoice
    {
        $result = $this->runner->run(
            self::request($connection, $intent, OperationClass::NORMAL_WRITE),
            static fn (): array => throw new OperationNotSentException('Only the kept answer is read.'),
            fn (OperationContext $context): Recovery => $this->recover($connection, $client, $intent->customId, $intent->documentType, $context, $intent->mayExist() ? IssuedInvoice::OWN : IssuedInvoice::FOUND),
        );

        return $result->succeeded() ? IssuedInvoice::fromArray((array) $result->result) : null;
    }

    private static function request(Connection $connection, IssueIntent $intent, OperationClass $class): OperationRequest
    {
        $type = $intent->documentType;

        return new OperationRequest(
            idempotencyKey: $intent->operationKey,
            class: $class,
            // An invoice's body stays the custom_id alone: operations recorded before the proforma keep their hash.
            body: ['custom_id' => $intent->customId] + ($type === self::INVOICE ? [] : ['document_type' => $type]),
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: $type . ':' . substr(hash('sha256', $intent->customId), 0, 32),
            recovery: RecoveryStrategy::QUERY,
        );
    }

    /** The operation key of the order's invoice (the same since FK05, so creates recorded before the intents match). */
    public static function invoiceKey(Connection $connection, OrderSnapshot $order): string
    {
        return self::invoiceKeyOf($connection->id(), $order->source, $order->localId);
    }

    public static function invoiceKeyOf(string $connectionId, string $orderSource, string $orderLocalId): string
    {
        return self::key('afinafakturoid/' . $connectionId . '/invoice.create/order-' . $orderSource . '-' . $orderLocalId);
    }

    /** Lowercase ASCII up to 191 bytes; a longer key keeps its readable start and a hash (spec §18.1). */
    public static function key(string $key): string
    {
        return strlen($key) <= 191 ? $key : substr($key, 0, 191 - 35) . '/h-' . substr(hash('sha256', $key), 0, 32);
    }

    /** @return list<array<string, mixed>> documents of the type in Fakturoid carrying the custom_id */
    public function documents(FakturoidClient $client, string $customId, string $type): array
    {
        return $this->lookup($client, $customId, $type);
    }

    /** @return list<array<string, mixed>> documents of the type carrying the custom_id (an invoice: also one without a type) */
    private function lookup(FakturoidClient $client, string $customId, string $type): array
    {
        $query = ['custom_id' => $customId] + ($type === self::INVOICE ? [] : ['document_type' => $type]);

        return array_values(array_filter(
            $client->get('invoices.json', $query)->data,
            static fn ($i) => is_array($i) && is_numeric($i['id'] ?? null) && ($i['custom_id'] ?? $customId) === $customId
                && ($i['document_type'] ?? self::INVOICE) === $type,
        ));
    }

    /** @param list<array<string, mixed>> $found */
    private function ambiguous(OrderSnapshot $order, array $found, string $type): ReviewRequired
    {
        $ids = array_map(static fn (array $i) => (int) $i['id'], $found);

        return new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, count($ids) . " Fakturoid {$type}s carry the custom_id of the order (" . implode(', ', array_slice($ids, 0, 10)) . '); none was adopted and none created.',
            SubjectResolver::orderKey($order), ['invoice_ids' => array_slice($ids, 0, 20)]);
    }

    /** Nothing is decided before the last send is older than the HTTP timeout plus the margin (§18.2). */
    private function recover(Connection $connection, FakturoidClient $client, string $customId, string $type, OperationContext $context, string $origin, ?string &$publicUrl = null): Recovery
    {
        try {
            $found = $this->lookup($client, $customId, $type);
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
            $recovered = IssuedInvoice::fromApi($found[0], (string) ($found[0]['currency'] ?? ''))->withMail($origin);
            $publicUrl = $recovered->publicUrl;

            return Recovery::found($recovered->toArray());
        }

        return $found === [] ? Recovery::absent() : Recovery::inconclusive(self::SEVERAL);
    }
}
