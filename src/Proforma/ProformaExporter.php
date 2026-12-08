<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Inbound\DocumentStates;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Invoice\InvoiceContext;
use Elcreator\aFinaFakturoid\Invoice\InvoiceDraft;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntent;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Subjects\SubjectMatch;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\CustomIds;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;

/**
 * Issues the proforma of an order (spec §11.2, §11.6, §11.7), one per order and connection:
 *
 * 1. the order goes to its routed connection only; a proforma already referenced goes straight to step 6;
 * 2. no proforma next to an invoice (rule 4: ORDER_INVOICED; skipped for the automatic trigger);
 * 3. the advance scenario (AdvanceScenario), no deposit proforma yet, the route pinned before the create;
 * 4. the create intent (IssueIntents: the custom_id of the first attempt), subject, line links and the payload
 *    (InvoiceBuilder in proforma mode, with the variable symbol and `proforma_followup_document`);
 * 5. `proforma.create` through InvoiceIssuer::create() with adoption by the intent's custom_id. Right before the POST:
 *    the variable symbol is looked up in Fakturoid (VariableSymbol::collisions()), then under the order's and the
 *    symbol's locks no invoice may exist and no other intent may hold the symbol; a collision is the review
 *    VS_COLLISION and the symbol is never replaced. An attempt in doubt whose order changed since it was sent is the
 *    review PROFORMA_ORDER_CHANGED and waits; an adopted proforma of another total raises it too;
 * 6. the reference `proforma` (the issued proforma, its variable symbol and terms), the K44 document
 *    (`advance_invoice`, the PDF as issued), then Poller::openDocumentCreated(), on every pass that finds the
 *    reference, so a crash between the steps loses nothing.
 */
final class ProformaExporter
{
    public const MANUAL = ProformaTrigger::MANUAL;
    public const ON_ORDER = ProformaTrigger::ON_ORDER;

    /**
     * @param \Closure(OrderSnapshot): ?list<PaymentRecord> $financePayments the order's Finance payments, none without Finance; null: too many to read
     * @param \Closure(Connection, int): void|null $opened Poller::openDocumentCreated()
     */
    public function __construct(
        private readonly Router $router,
        private readonly SubjectResolver $subjects,
        private readonly LineItems $items,
        private readonly InvoiceBuilder $builder,
        private readonly InvoiceIssuer $issuer,
        private readonly IssueIntents $intents,
        private readonly OrderReferences $references,
        private readonly DocumentRecorder $documents,
        private readonly ReviewQueue $reviews,
        private readonly DocumentStates $states,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly \Closure $financePayments,
        private readonly ?\Closure $opened = null,
    ) {
    }

    /** The operation key of the order's proforma (`n` = 1: one proforma per order and connection). */
    public static function operationKey(Connection $connection, OrderSnapshot $order): string
    {
        return InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/proforma.create/order-' . rawurlencode($order->source) . '-' . rawurlencode($order->localId) . '/1');
    }

    /**
     * @param string $trigger `manual` or `on_order`
     * @return array<string, mixed> the receipt: `skipped`, or the proforma, its variable symbol, scenario and K44 document
     * @throws FakturoidException
     */
    public function issue(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor = null): array
    {
        $route = $this->router->route($order);
        $issued = $this->references->issuedProforma($connection, $order);

        if ($issued !== null) {
            $this->router->ensurePinned($connection, $order, $route, 'proforma');

            return $this->finish($connection, $order, $client, $issued);
        }

        if (!$route->isFor($connection)) {
            return ['skipped' => 'other_connection', 'connection_id' => $route->connectionId];
        }

        if ($this->settings->get($connection, 'proforma.trigger', self::MANUAL) === ProformaTrigger::OFF) {
            throw new OrderRefused(OrderRefused::PROFORMA_DISABLED, 'proforma.trigger is off for this connection; no proforma is issued, not even by hand.');
        }

        if ($this->invoiceMayExist($connection, $order)) {
            if ($trigger === self::ON_ORDER) {
                return ['skipped' => 'invoiced'];
            }

            throw self::invoiced($order);
        }

        $key = self::operationKey($connection, $order);
        $intent = $this->intents->find($connection->id(), $key);

        // Issued before the reference was attached (a crash between): read it back by its id, never send it again.
        if ($intent?->status === IssueIntents::ISSUED && $intent->documentId !== null) {
            $proforma = IssuedInvoice::fromApi($client->get("invoices/{$intent->documentId}.json")->data, $order->currency);

            return $this->record($connection, $order, $client, $proforma, $intent, []);
        }

        if ($trigger === self::ON_ORDER && ($skip = $this->paid($order)) !== null) {
            return ['skipped' => $skip];
        }

        // A proforma already sent keeps the terms it was sent with, whatever the settings say by now.
        $scenario = ($intent?->sentAt !== null ? AdvanceScenario::fromTerms($intent->terms) : null) ?? AdvanceScenario::resolve($connection, $this->settings);
        $this->refuseDeposit($connection, $order);
        // Pinned before the create: a route that changed meanwhile cannot let two connections issue.
        $this->router->ensurePinned($connection, $order, $route, 'proforma');

        $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::PROFORMA, $key,
            CustomIds::proforma((string) $this->settings->get(null, 'site', 'default'), $order), $trigger, $actor);
        $mode = VariableSymbol::mode($connection, $this->settings);
        $symbol = VariableSymbol::decide($mode, $order);
        [$draft, $match] = $this->build($connection, $order, $client, $intent, $symbol, $scenario);
        $claim = ['variable_symbol' => $symbol, 'total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency,
            'terms' => $scenario->toArray() + ['variable_symbol_mode' => $mode]];

        try {
            $proforma = $this->issuer->create($connection, $order, $draft->payload, $client, $intent, $claim,
                function (ConnectionInterface $db) use ($connection, $order, $intent, $symbol): void {
                    if ($this->invoiceMayExist($connection, $order, $db)) {
                        throw self::invoiced($order);
                    }

                    // Sent or issued elsewhere and not yet in Fakturoid's search, or not settled there.
                    if ($symbol !== null && ($held = $this->intents->holding($db, $connection->id(), $symbol, $intent->id, $this->states)) !== []) {
                        throw self::collision($order, $symbol, [], count($held));
                    }
                },
                static function () use ($client, $order, $intent, $symbol): void {
                    if ($symbol !== null && ($hits = VariableSymbol::collisions($client, $symbol, $intent->customId)) !== []) {
                        throw self::collision($order, $symbol, $hits, 0);
                    }
                });
        } catch (InDoubt $e) {
            $sent = $this->intents->find($connection->id(), $key) ?? $intent;

            if (self::changedSince($sent, $claim)) {
                $this->raise($connection, $order, ReviewRequired::PROFORMA_ORDER_CHANGED, self::changes($sent, $claim) + ['proforma' => 'in_doubt']);
            }

            throw $e;
        } catch (ValidationFailed $e) {
            if ($e->errorCode === 'VALIDATION_SUBJECT_ID' && $match->via === SubjectMatch::REFERENCE) {
                throw $this->subjects->staleReference($order, $match->subjectId);
            }

            throw $e;
        }

        $sent = $this->intents->find($connection->id(), $key) ?? $intent;
        $reviews = [];

        // Adopted, or recovered after the order changed: the proforma Fakturoid holds is the one recorded.
        if ($sent->totalMinor !== null ? self::changedSince($sent, $claim) : $this->drifted($connection, $proforma, $draft)) {
            $reviews[] = $this->raise($connection, $order, ReviewRequired::PROFORMA_ORDER_CHANGED, ['proforma_id' => $proforma->id, 'proforma_total_minor' => $proforma->totalMinor,
                'order_total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency]);
        }

        return $this->record($connection, $order, $client, $proforma, $sent, $reviews);
    }

    /**
     * The reference with the variable symbol Fakturoid answered and the terms sent, then K44 and polling.
     *
     * @param list<string> $reviews codes raised on the way
     * @return array<string, mixed>
     */
    private function record(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, IssueIntent $intent, array $reviews): array
    {
        $requested = $intent->variableSymbol;
        $issuedSymbol = $proforma->variableSymbol ?? $requested;

        // Fakturoid kept another symbol than the one sent: the proforma stands, and a person looks at it.
        if ($requested !== null && $proforma->variableSymbol !== null && !VariableSymbol::same($requested, $proforma->variableSymbol)) {
            $reviews[] = $this->raise($connection, $order, ReviewRequired::VS_MISMATCH, ['proforma_id' => $proforma->id, 'sent' => $requested, 'issued' => $proforma->variableSymbol]);
        }

        if ($proforma->variableSymbol === null && $issuedSymbol !== null) {
            $proforma = IssuedInvoice::fromArray(['variable_symbol' => $issuedSymbol] + $proforma->toArray());
        }

        $this->references->attachDocument($connection, $order, OrderReferences::ROLE_PROFORMA, $proforma, null, ['proforma' => array_filter(
            ['variable_symbol' => $issuedSymbol, 'requested_variable_symbol' => $requested, 'intent_id' => $intent->id] + $intent->terms,
            static fn ($v) => $v !== null,
        )]);

        return $this->finish($connection, $order, $client, $proforma, array_values(array_unique($reviews)));
    }

    /**
     * @param list<string> $reviews
     * @return array<string, mixed>
     */
    private function finish(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, array $reviews = []): array
    {
        $documentId = $this->references->documentId($connection, $order, OrderReferences::ROLE_PROFORMA);

        if ($documentId === null) {
            ['document_id' => $documentId, 'pdf' => $pdf] = $this->documents->record($connection, $order, $proforma, $client, OrderReferences::ROLE_PROFORMA);
        } else {
            $pdf = $this->documents->ensurePdf($connection, $order, $proforma, $documentId, OrderReferences::ROLE_PROFORMA);
        }

        if ($this->opened !== null) {
            ($this->opened)($connection, $proforma->id);
        }

        $terms = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);

        return ['proforma_id' => $proforma->id, 'number' => $proforma->number, 'variable_symbol' => $terms['variable_symbol'] ?? $proforma->variableSymbol,
            'scenario' => $terms['scenario'] ?? null, 'document_id' => $documentId]
            + array_filter(['adopted' => $proforma->adopted ?: null, 'pdf' => $pdf, 'reviews' => $reviews ?: null]);
    }

    /** @return array{InvoiceDraft, SubjectMatch} */
    private function build(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, ?string $symbol, AdvanceScenario $scenario): array
    {
        $match = $this->subjects->resolve($connection, $order, $client);
        $links = [];

        foreach ($order->lines as $line) {
            $link = $this->items->link($connection, $order->source, $line, $client);

            if ($link !== []) {
                $links[$line->lineKey] = $link;
            }
        }

        $now = $this->clock->now();
        $draft = $this->builder->build($connection, $order, new InvoiceContext(
            subjectId: $match->subjectId,
            now: $now,
            triggerDate: $now,
            trigger: 'manual',
            links: $links,
            sharedSubject: $match->via === SubjectMatch::CATCH_ALL,
            documentType: InvoiceIssuer::PROFORMA,
            customId: $intent->customId,
            variableSymbol: $symbol,
            followupDocument: $scenario->followup(),
        ));

        return [$draft, $match];
    }

    private function invoiceMayExist(Connection $connection, OrderSnapshot $order, ?ConnectionInterface $db = null): bool
    {
        return $this->references->invoice($connection, $order) !== null
            || $this->intents->mayExist($connection->id(), $order->source, $order->localId, InvoiceIssuer::INVOICE, $db);
    }

    /** For the automatic trigger: why a paid (or possibly paid) order gets no proforma, null when it is unpaid. */
    private function paid(OrderSnapshot $order): ?string
    {
        $all = ($this->financePayments)($order);

        if ($all === null) {
            return 'payments_unknown';
        }

        foreach ($all as $p) {
            if ($p->provider !== 'fakturoid' && $p->capturedMinor - $p->refundedMinor > 0) {
                return 'paid';
            }
        }

        return null;
    }

    /** @throws OrderRefused PROFORMA_DEPOSIT_UNSUPPORTED rather than a proforma of the whole amount */
    private function refuseDeposit(Connection $connection, OrderSnapshot $order): void
    {
        if ($this->settings->get($connection, 'proforma.deposit_from_schedule', false) !== true || $order->paymentSchedule === null) {
            return;
        }

        foreach ($order->paymentSchedule as $installment) {
            if (strtolower($installment->kind) === 'deposit') {
                throw new OrderRefused(OrderRefused::PROFORMA_DEPOSIT_UNSUPPORTED, "Order {$order->localId} has a deposit in its payment schedule and proforma.deposit_from_schedule is on, but proformas for a deposit are not issued yet; no proforma for the whole amount is issued instead.");
            }
        }
    }

    /** Fakturoid's total differs from the order's by more than the rounding tolerance (a proforma not sent by this package). */
    private function drifted(Connection $connection, IssuedInvoice $proforma, InvoiceDraft $draft): bool
    {
        return $proforma->totalMinor !== null
            && abs($proforma->totalMinor - $draft->total->amount_minor) > max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
    }

    /** @param array<string, mixed> $claim */
    private static function changedSince(IssueIntent $sent, array $claim): bool
    {
        return self::changes($sent, $claim) !== [];
    }

    /**
     * @param array<string, mixed> $claim
     * @return array<string, mixed> what changed since the last send, with both values (ids and amounts only); empty when nothing did
     */
    private static function changes(IssueIntent $sent, array $claim): array
    {
        if ($sent->sentAt === null) {
            return [];
        }

        $changes = [];

        foreach (['total_minor' => $sent->totalMinor, 'currency' => $sent->currency, 'variable_symbol' => $sent->variableSymbol] as $field => $value) {
            if ($value !== ($claim[$field] ?? null)) {
                $changes['changed'][] = $field;
                $changes['sent_' . $field] = $value;
                $changes['now_' . $field] = $claim[$field] ?? null;
            }
        }

        return $changes;
    }

    /** @param array<string, mixed> $details */
    private function raise(Connection $connection, OrderSnapshot $order, string $code, array $details): string
    {
        $this->reviews->raise($connection->id(), $connection->environment(), $code, SubjectResolver::orderKey($order), ['order_local_id' => $order->localId] + $details);

        return $code;
    }

    private static function invoiced(OrderSnapshot $order): OrderRefused
    {
        return new OrderRefused(OrderRefused::ORDER_INVOICED, "Order {$order->localId} has a Fakturoid invoice, or one is being issued; no proforma is issued next to it.");
    }

    /** @param list<int> $hits */
    private static function collision(OrderSnapshot $order, string $symbol, array $hits, int $held): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::VS_COLLISION, "The variable symbol {$symbol} of order {$order->localId} is already used by "
            . ($hits !== [] ? count($hits) . ' unpaid Fakturoid document(s)' : "{$held} proforma(s) being issued") . '; no proforma was issued and the symbol was not changed.',
            SubjectResolver::orderKey($order), ['order_local_id' => $order->localId, 'variable_symbol' => $symbol, 'document_ids' => array_slice($hits, 0, 20), 'held' => $held]);
    }
}
