<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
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
use Elcreator\aFinaFakturoid\Routing\RouteDecision;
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
 * 1. a proforma already referenced is only finished (step 6);
 * 2. **a proforma that may exist comes first** (its intent was sent, or issued): nothing that depends on the order as
 *    it is now (routing, the trigger, an invoice, a payment, the scenario, the variable symbol, the build, even a
 *    cancelled or deleted order: recoverPending(), or one the shop no longer knows: recoverGone()) stands between it and its lookup by custom_id or document id. The
 *    order is rebuilt with what the intent stored (date, variable symbol, scenario) and its payload fingerprint
 *    compared with the one sent; a check that fails, a build that fails or another fingerprint is a changed order:
 *    the proforma is only looked up, adopted and recorded, with the review PROFORMA_ORDER_CHANGED, and never sent
 *    again. Proven absent after the send window, the intent is forgotten and the order goes the normal way;
 * 3. otherwise: the routed connection only, no proforma next to an invoice (rule 4: ORDER_INVOICED; skipped for the
 *    automatic trigger), no automatic proforma for a paid order, the advance scenario (AdvanceScenario), no deposit
 *    proforma yet, the route pinned before the create;
 * 4. the create intent (IssueIntents: the custom_id of the first attempt), subject, line links and the payload
 *    (InvoiceBuilder in proforma mode, with the variable symbol and `proforma_followup_document`);
 * 5. `proforma.create` through InvoiceIssuer::create() with adoption by the intent's custom_id. Right before the POST:
 *    the variable symbol is looked up in Fakturoid (VariableSymbol::collisions()), then under the order's and the
 *    symbol's locks no invoice may exist and no other intent may hold the symbol; a collision is the review
 *    VS_COLLISION and the symbol is never replaced;
 * 6. the reference `proforma` (the issued proforma, its variable symbol and terms), the K44 document
 *    (`advance_invoice`, the PDF as issued), then Poller::openDocumentCreated(), on every pass that finds the
 *    reference, so a crash between the steps loses nothing.
 *
 * A PROFORMA_ORDER_CHANGED review carries the fingerprint of the order it saw; once a person resolves or dismisses
 * it, that exact state raises nothing again, and a later, different change raises a new review.
 */
final class ProformaExporter
{
    public const MANUAL = ProformaTrigger::MANUAL;
    public const ON_ORDER = ProformaTrigger::ON_ORDER;

    /** Payload fields that change between builds without changing the proforma: Fakturoid's contact id, the date of issue. */
    private const VOLATILE = ['subject_id', 'issued_on'];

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
     * SHA-256 of the canonical payload without its volatile fields: what identifies the proforma that was sent. In
     * groups of 16 hex digits, which review details keep (they mask longer runs as possible secrets).
     *
     * @param array<string, mixed> $payload
     */
    public static function fingerprint(array $payload): string
    {
        $hash = hash('sha256', (string) json_encode(self::canonical(array_diff_key($payload, array_flip(self::VOLATILE))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 'sha256:' . implode('-', str_split($hash, 16));
    }

    /**
     * @param string $trigger `manual` or `on_order`
     * @return array<string, mixed> the receipt: `skipped`, or the proforma, its variable symbol, scenario and K44 document
     * @throws FakturoidException
     */
    public function issue(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor = null): array
    {
        $issued = $this->references->issuedProforma($connection, $order);

        if ($issued !== null) {
            // Recorded and watched first: a pin that cannot be written does not leave the proforma unrecorded.
            $receipt = $this->finish($connection, $order, $client, $issued);
            $this->router->ensurePinned($connection, $order, $this->router->route($order), 'proforma');

            return $receipt;
        }

        $intent = $this->intents->find($connection->id(), self::operationKey($connection, $order));

        if ($intent?->mayExist()) {
            return $this->resume($connection, $order, $client, $trigger, $actor, $intent);
        }

        return $this->fresh($connection, $order, $client, $trigger, $actor, $intent);
    }

    /** Whether the order has a proforma of the connection that may exist in Fakturoid and is not recorded yet. */
    public function pending(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        foreach ($this->intents->mayExistFor($orderSource, $orderLocalId, InvoiceIssuer::PROFORMA) as $intent) {
            if ($intent->connectionId === $connection->id()) {
                return true;
            }
        }

        return false;
    }

    /**
     * For an order the shop no longer offers (cancelled, deleted, another environment): finishes a proforma that may
     * exist, looked up by what its intent stored, and records the change. Null when there is none, or Fakturoid
     * proved it absent.
     *
     * @param string $reason the code that stops the order (ORDER_CANCELLED, ...)
     * @return array<string, mixed>|null
     */
    public function recoverPending(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $reason): ?array
    {
        $issued = $this->references->issuedProforma($connection, $order);

        if ($issued !== null) {
            return $this->finish($connection, $order, $client, $issued);
        }

        $intent = $this->intents->find($connection->id(), self::operationKey($connection, $order));

        if ($intent === null || !$intent->mayExist()) {
            return null;
        }

        return $this->issuedIntent($connection, $order, $client, $intent) ?? $this->hold($connection, $order, $client, $intent, strtolower($reason), null);
    }

    /**
     * For an order the shop no longer knows (ORDER_NOT_FOUND, no order source): its proforma that may exist is looked
     * up from what the intent stored, adopted, referenced and watched, with the review PROFORMA_ORDER_CHANGED. It is
     * not recorded in K44, whose legal role needs the buyer. Null when no proforma of the connection may exist, or
     * Fakturoid proved it absent.
     *
     * @return array<string, mixed>|null
     */
    public function recoverGone(Connection $connection, string $orderSource, string $orderLocalId, FakturoidClient $client, string $reason): ?array
    {
        foreach ($this->intents->mayExistFor($orderSource, $orderLocalId, InvoiceIssuer::PROFORMA) as $intent) {
            if ($intent->connectionId !== $connection->id()) {
                continue;
            }

            $currency = $intent->currency ?? 'EUR';
            // A stand-in with what the intent knows: references, reviews and the lookup need no more.
            $order = new OrderSnapshot($orderSource, $orderLocalId, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '', $currency,
                new Money($intent->totalMinor ?? 0, $currency), [], true);
            $issued = $this->references->issuedProforma($connection, $order);

            if ($issued !== null) {
                return $this->finish($connection, $order, $client, $issued, [], true);
            }

            return $this->issuedIntent($connection, $order, $client, $intent, true) ?? $this->hold($connection, $order, $client, $intent, strtolower($reason), null, true);
        }

        return null;
    }

    /** No proforma may exist yet: every check of the order applies. */
    private function fresh(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor, ?IssueIntent $intent): array
    {
        $route = $this->router->route($order);

        if (($skip = $this->gate($connection, $order, $trigger, $route)) !== null) {
            return $skip;
        }

        $scenario = AdvanceScenario::resolve($connection, $this->settings);
        $this->refuseDeposit($connection, $order);
        // Pinned before the create: a route that changed meanwhile cannot let two connections issue.
        $this->router->ensurePinned($connection, $order, $route, 'proforma');

        $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::PROFORMA, self::operationKey($connection, $order),
            CustomIds::proforma((string) $this->settings->get(null, 'site', 'default'), $order), $trigger, $actor);
        $mode = VariableSymbol::mode($connection, $this->settings);
        [$draft, $match, $claim] = $this->prepare($connection, $order, $client, $intent, VariableSymbol::decide($mode, $order), $scenario, $mode, $this->clock->now());

        return $this->send($connection, $order, $client, $intent, $draft, $match, $claim);
    }

    /**
     * The proforma may exist: look it up before anything about the order now can stop it. The order is rebuilt as it
     * was sent; a refusal, a skip, a failed build or another fingerprint holds it (hold()), else the same payload goes
     * through the issuer, which adopts it or, proven absent, sends it again unchanged.
     */
    private function resume(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor, IssueIntent $intent): array
    {
        if (($receipt = $this->issuedIntent($connection, $order, $client, $intent)) !== null) {
            return $receipt;
        }

        $blocked = null;
        $prepared = null;

        try {
            $route = $this->router->route($order);
            $skip = $this->gate($connection, $order, $trigger, $route);

            if ($skip !== null) {
                $blocked = (string) $skip['skipped'];
            } else {
                $scenario = AdvanceScenario::fromTerms($intent->terms) ?? AdvanceScenario::resolve($connection, $this->settings);
                $this->refuseDeposit($connection, $order);
                $this->router->ensurePinned($connection, $order, $route, 'proforma');
                $builtAt = is_string($intent->terms['built_at'] ?? null) ? new \DateTimeImmutable($intent->terms['built_at']) : $this->clock->now();
                $mode = (string) ($intent->terms['variable_symbol_mode'] ?? VariableSymbol::mode($connection, $this->settings));
                $prepared = $this->prepare($connection, $order, $client, $intent, $intent->variableSymbol, $scenario, $mode, $builtAt);

                if (self::changes($intent, $prepared[2]) !== []) {
                    $blocked = 'order_changed';
                }
            }
        } catch (FakturoidException $e) {
            // The error code only: a message may carry what the order holds.
            $blocked = 'unbuildable:' . strtolower($e->errorCode);
        }

        if ($blocked !== null) {
            return $this->hold($connection, $order, $client, $intent, $blocked, $prepared[2] ?? null)
                ?? $this->fresh($connection, $order, $client, $trigger, $actor, $this->intents->find($connection->id(), $intent->operationKey));
        }

        [$draft, $match, $claim] = $prepared;

        return $this->send($connection, $order, $client, $intent, $draft, $match, $claim);
    }

    /**
     * Looks the proforma of a held intent up, never sending it: adopted or recovered, it is recorded with the review
     * PROFORMA_ORDER_CHANGED; in doubt, the review is raised and InDoubt thrown; proven absent, the intent is
     * forgotten and null returned, so the order goes the normal way.
     *
     * @param array<string, mixed>|null $claim what would be sent now, null when the order cannot be built
     */
    private function hold(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, string $blocked, ?array $claim, bool $gone = false): ?array
    {
        $held = false;
        $details = ['held' => $blocked] + ($claim === null ? [] : self::changes($intent, $claim));
        $fingerprint = $claim['terms']['payload_fingerprint'] ?? $blocked;

        try {
            $proforma = $this->issuer->create($connection, $order, [], $client, $intent, [], static function () use (&$held): void {
                $held = true;

                throw new Transient(Transient::UNKNOWN, 'The proforma is held: the order changed while it was in doubt.', null, false);
            });
        } catch (InDoubt $e) {
            $this->changed($connection, $order, $details + ['proforma' => 'in_doubt'], $fingerprint);

            throw $e;
        } catch (FakturoidException $e) {
            if (!$held) {
                throw $e;
            }

            $this->intents->forget($intent);

            return null;
        }

        $reviews = array_filter([$this->changed($connection, $order, $details + ['proforma_id' => $proforma->id], $fingerprint)]);

        return $this->record($connection, $order, $client, $proforma, $this->intents->find($connection->id(), $intent->operationKey) ?? $intent, array_values($reviews), $gone);
    }

    /** Issued before the reference was attached (a crash between): read back by its id, never sent again. */
    private function issuedIntent(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, bool $gone = false): ?array
    {
        if ($intent->status !== IssueIntents::ISSUED || $intent->documentId === null) {
            return null;
        }

        $proforma = IssuedInvoice::fromApi($client->get("invoices/{$intent->documentId}.json")->data, $order->currency);

        return $this->record($connection, $order, $client, $proforma, $intent, [], $gone);
    }

    /**
     * @param array<string, mixed> $claim
     * @return array<string, mixed>
     */
    private function send(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, InvoiceDraft $draft, SubjectMatch $match, array $claim): array
    {
        $symbol = $claim['variable_symbol'];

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
        } catch (ValidationFailed $e) {
            if ($e->errorCode === 'VALIDATION_SUBJECT_ID' && $match->via === SubjectMatch::REFERENCE) {
                throw $this->subjects->staleReference($order, $match->subjectId);
            }

            throw $e;
        }

        $sent = $this->intents->find($connection->id(), $intent->operationKey) ?? $intent;
        $reviews = [];

        // Adopted (a proforma this package did not send, or one changed in Fakturoid): another total is looked at.
        if ($this->drifted($connection, $proforma, $draft)) {
            $reviews[] = $this->changed($connection, $order, ['proforma_id' => $proforma->id, 'proforma_total_minor' => $proforma->totalMinor,
                'order_total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency], (string) $claim['terms']['payload_fingerprint']);
        }

        return $this->record($connection, $order, $client, $proforma, $sent, array_values(array_filter($reviews)));
    }

    /**
     * The reference with the variable symbol Fakturoid answered and the terms sent, then K44 and polling.
     *
     * @param list<string> $reviews codes raised on the way
     * @return array<string, mixed>
     */
    private function record(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, IssueIntent $intent, array $reviews, bool $gone = false): array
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

        return $this->finish($connection, $order, $client, $proforma, array_values(array_unique($reviews)), $gone);
    }

    /**
     * @param list<string> $reviews
     * @return array<string, mixed>
     */
    private function finish(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, array $reviews = [], bool $gone = false): array
    {
        $documentId = $this->references->documentId($connection, $order, OrderReferences::ROLE_PROFORMA);

        if ($gone) {
            $pdf = null;
        } elseif ($documentId === null) {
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
            + array_filter(['adopted' => $proforma->adopted ?: null, 'pdf' => $pdf, 'order_gone' => $gone ?: null, 'reviews' => $reviews ?: null]);
    }

    /**
     * The skip or refusal of the order as it is now; null when it may get a proforma.
     *
     * @return array<string, mixed>|null
     * @throws OrderRefused PROFORMA_DISABLED, ORDER_INVOICED
     */
    private function gate(Connection $connection, OrderSnapshot $order, string $trigger, RouteDecision $route): ?array
    {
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

        if ($trigger === self::ON_ORDER && ($skip = $this->paid($order)) !== null) {
            return ['skipped' => $skip];
        }

        return null;
    }

    /**
     * The payload and the claim: what the attempt records before it sends (variable symbol, total, terms with the
     * time of the build and the payload's fingerprint).
     *
     * @return array{InvoiceDraft, SubjectMatch, array<string, mixed>}
     */
    private function prepare(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, ?string $symbol, AdvanceScenario $scenario,
        string $mode, \DateTimeImmutable $now): array
    {
        $match = $this->subjects->resolve($connection, $order, $client);
        $links = [];

        foreach ($order->lines as $line) {
            $link = $this->items->link($connection, $order->source, $line, $client);

            if ($link !== []) {
                $links[$line->lineKey] = $link;
            }
        }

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
        $claim = ['variable_symbol' => $symbol, 'total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency,
            'terms' => $scenario->toArray() + ['variable_symbol_mode' => $mode, 'built_at' => $now->format(DATE_ATOM),
                'payload_fingerprint' => self::fingerprint(['custom_id' => $intent->customId] + $draft->payload)]];

        return [$draft, $match, $claim];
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

    /** Fakturoid's total differs from the order's by more than the rounding tolerance. */
    private function drifted(Connection $connection, IssuedInvoice $proforma, InvoiceDraft $draft): bool
    {
        return $proforma->totalMinor !== null
            && abs($proforma->totalMinor - $draft->total->amount_minor) > max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
    }

    /**
     * @param array<string, mixed> $claim
     * @return array<string, mixed> what differs from the last send (ids, amounts and field names only); empty when nothing does
     */
    private static function changes(IssueIntent $sent, array $claim): array
    {
        if ($sent->sentAt === null) {
            return [];
        }

        $changes = [];
        $pairs = [
            'total_minor' => [$sent->totalMinor, $claim['total_minor'] ?? null],
            'currency' => [$sent->currency, $claim['currency'] ?? null],
            'variable_symbol' => [$sent->variableSymbol, $claim['variable_symbol'] ?? null],
        ];

        foreach ($pairs as $field => [$then, $now]) {
            if ($then !== $now) {
                $changes['changed'][] = $field;
                $changes['sent_' . $field] = $then;
                $changes['now_' . $field] = $now;
            }
        }

        // Any other field of the payload: a line, the buyer, a term. Only that it changed is told.
        if (($sent->terms['payload_fingerprint'] ?? null) !== ($claim['terms']['payload_fingerprint'] ?? null)) {
            $changes['changed'][] = 'payload';
        }

        return $changes;
    }

    /**
     * PROFORMA_ORDER_CHANGED with the fingerprint of the order seen, unless a person already accepted that state.
     *
     * @param array<string, mixed> $details
     */
    private function changed(Connection $connection, OrderSnapshot $order, array $details, string $fingerprint): ?string
    {
        if ($this->reviews->accepted($connection->id(), ReviewRequired::PROFORMA_ORDER_CHANGED, SubjectResolver::orderKey($order), $fingerprint)) {
            return null;
        }

        return $this->raise($connection, $order, ReviewRequired::PROFORMA_ORDER_CHANGED, $details + ['fingerprint' => $fingerprint]);
    }

    /** @param array<string, mixed> $details */
    private function raise(Connection $connection, OrderSnapshot $order, string $code, array $details): string
    {
        $this->reviews->raise($connection->id(), $connection->environment(), $code, SubjectResolver::orderKey($order), ['order_local_id' => $order->localId] + $details);

        return $code;
    }

    /** Keys sorted at every level of an object, lists kept in order. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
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
