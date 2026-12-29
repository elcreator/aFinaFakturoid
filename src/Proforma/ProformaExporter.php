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
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Inbound\DocumentStates;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Invoice\InvoiceContext;
use Elcreator\aFinaFakturoid\Invoice\InvoiceDraft;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntent;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Payments\PaymentPoster;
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
 * Issues the proforma of an order (spec §11.2, §11.6, §11.7, §12.2), one per order and connection:
 *
 * 1. **a proforma that may exist comes first** (its intent was sent, or issued): nothing that depends on the order as
 *    it is now (routing, the trigger, the payment method, an invoice, a payment, the scenario, the variable symbol,
 *    the build, even a cancelled or deleted order: recoverPending(), or one the shop no longer knows: recoverGone())
 *    stands between it and its lookup by custom_id or document id. Any difference (below) makes the attempt a lookup
 *    only: the proforma is adopted and never sent again. Proven absent after the send window, the intent is
 *    forgotten and the order goes the normal way, every check of a new order included;
 * 2. otherwise: the routed connection only; for the automatic trigger the trigger and the payment method; no
 *    proforma next to an invoice (rule 4: ORDER_INVOICED; skipped for the automatic trigger), no automatic proforma
 *    for a paid order, the order claimed for Fakturoid in aFina (OrderClaims; a proforma that may exist is only looked
 *    up when it is another service's), the advance scenario (AdvanceScenario), no deposit proforma yet, the route
 *    pinned before the create;
 * 3. the create intent (IssueIntents: the custom_id of the first attempt), subject, line links and the payload
 *    (InvoiceBuilder in proforma mode, with the variable symbol and `proforma_followup_document`); the claim stores
 *    the payload's and the buyer's fingerprints, the payment method and the K44 role of the PDF;
 * 4. `proforma.create` through InvoiceIssuer::create() with adoption by the intent's custom_id. Right before the POST:
 *    the variable symbol is looked up in Fakturoid (VariableSymbol::collisions()), then under the order's and the
 *    symbol's locks no invoice may exist and no other intent may hold the symbol; a collision is the review
 *    VS_COLLISION and the symbol is never replaced;
 * 5. settle(), whatever path found the proforma (created, adopted, recovered, issued before its reference, already
 *    referenced): **the hold gate**, then the reference `proforma` (the issued proforma, its variable symbol and
 *    terms), the K44 document as Fakturoid issued it (`advance_invoice`, the PDF with the stored role), then
 *    Poller::openDocumentCreated(), on every pass, so a crash between the steps loses nothing;
 * 6. capture(): a payment of the order goes on its proforma (§12.2) through PaymentPoster, after the same recovery and
 *    gate, never as an invoice. The order needs no claim for it, except where the payment makes Fakturoid issue the
 *    next document (followup()).
 *
 * The hold gate compares the order with what the intent stored: the order rebuilt with the stored date, symbol and
 * scenario (payload fingerprint, total, currency, symbol), the buyer's fingerprint, the payment method, the total
 * Fakturoid answered, a build that fails, and the order's state on the path (cancelled, deleted, unknown, paid
 * elsewhere, a check that fails). A difference no closed review accepted is kept on the intent with the review
 * PROFORMA_ORDER_CHANGED, and no payment is posted while it holds; a review closed on that same difference accepts
 * it, a later other difference raises a new review, and a hold whose review is open stays even when the order goes
 * back to an accepted state.
 */
final class ProformaExporter
{
    public const MANUAL = ProformaTrigger::MANUAL;
    public const ON_ORDER = ProformaTrigger::ON_ORDER;

    /** Payload fields that change between builds without changing the proforma: Fakturoid's contact id, the date of issue. */
    private const VOLATILE = ['subject_id', 'issued_on'];

    /** Subject fields that are settings, not the buyer. */
    private const NOT_BUYER = ['custom_id', 'setting_update_from_ares'];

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
        private readonly ?PaymentPoster $payments = null,
        private readonly OrderClaims $claims = new OrderClaims(),
    ) {
    }

    /** Why a proforma is held when the shop names its order under another source than the one it was issued for. */
    public const SOURCE_CHANGED = 'ORDER_SOURCE_CHANGED';

    /** The operation key of the order's proforma (`n` = 1: one proforma per order and connection). */
    public static function operationKey(Connection $connection, OrderSnapshot $order): string
    {
        return self::operationKeyOf($connection->id(), $order->source, $order->localId);
    }

    public static function operationKeyOf(string $connectionId, string $orderSource, string $orderLocalId): string
    {
        return InvoiceIssuer::key('afinafakturoid/' . $connectionId . '/proforma.create/order-' . rawurlencode($orderSource) . '-' . rawurlencode($orderLocalId) . '/1');
    }

    /**
     * SHA-256 of the canonical payload without its volatile fields: what identifies the proforma that was sent. In
     * groups of 16 hex digits, which review details keep (they mask longer runs as possible secrets).
     *
     * @param array<string, mixed> $payload
     */
    public static function fingerprint(array $payload): string
    {
        return self::digest((string) json_encode(self::canonical(array_diff_key($payload, array_flip(self::VOLATILE))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param string $trigger `manual` or `on_order`
     * @return array<string, mixed> the receipt: `skipped`, or the proforma, its variable symbol, scenario and K44 document
     * @throws FakturoidException
     */
    public function issue(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor = null): array
    {
        $intent = $this->intents->find($connection->id(), self::operationKey($connection, $order));
        $issued = $this->references->issuedProforma($connection, $order);

        // The shop moved the order to another source: its proforma is looked up and held, never issued again.
        if ($issued === null && !$intent?->mayExist() && ($moved = $this->findRecoverable($order->localId, $order->source, $connection->id())) !== null
            && $moved->orderSource !== $order->source) {
            if ($moved->connectionId !== $connection->id()) {
                return ['skipped' => 'other_connection', 'connection_id' => $moved->connectionId];
            }

            if (($receipt = $this->recoverGone($connection, $moved->orderSource, $order->localId, $client, self::SOURCE_CHANGED)) !== null) {
                return $receipt;
            }
        }

        if ($issued !== null) {
            // Recorded and watched first: a pin that cannot be written does not leave the proforma unrecorded.
            $receipt = $this->settle($connection, $order, $client, $issued, $intent, $this->differences($connection, $order, $client, $intent, []));
            $this->router->pinDocument($connection, $order, 'proforma');

            return $receipt;
        }

        if ($intent?->mayExist()) {
            return $this->resume($connection, $order, $client, $trigger, $actor, $intent);
        }

        return $this->fresh($connection, $order, $client, $trigger, $actor, $intent);
    }

    /**
     * Whether the order has a proforma of the connection that may exist in Fakturoid (sent, issued or referenced),
     * under its source or the one it moved from; an ambiguous one counts, so its refusal is raised where it is issued.
     */
    public function pending(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        try {
            return $this->intentOf($connection, $orderSource, $orderLocalId) !== null;
        } catch (ReviewRequired $e) {
            return $e->errorCode === ReviewRequired::PROFORMA_AMBIGUOUS;
        }
    }

    /**
     * The one rule every entry point finds a proforma that may exist by (sent or issued, so a reference too), across
     * connections: the intent of `$source` (on `$connectionId` when given; null when it is on another), else the only
     * intent under another source or of no known source (the shop moved the order, or no longer knows it). Null when
     * there is none.
     *
     * @throws ReviewRequired PROFORMA_AMBIGUOUS: intents under several other sources or connections
     */
    public function findRecoverable(string $orderLocalId, ?string $source = null, ?string $connectionId = null): ?IssueIntent
    {
        // The order's own source first, all of its intents.
        $own = $source === null ? [] : $this->intents->mayExistFor($source, $orderLocalId, InvoiceIssuer::PROFORMA);

        if ($own !== []) {
            foreach ($own as $intent) {
                if ($connectionId === null || $intent->connectionId === $connectionId) {
                    return $intent;
                }
            }

            return null;
        }

        // Then the other owners: two are enough to know it is not one.
        $owners = $this->intents->mayExistOwners($orderLocalId, InvoiceIssuer::PROFORMA, $source, 2);

        if (count($owners) > 1) {
            throw new ReviewRequired(ReviewRequired::PROFORMA_AMBIGUOUS, "Proformas of order {$orderLocalId} may exist under several other shops or connections; "
                . 'nothing is issued or posted until a person settles it.', 'order:' . ($source ?? '') . ':' . $orderLocalId, ['order_local_id' => $orderLocalId]);
        }

        if ($owners === []) {
            return null;
        }

        [$owner, $ownerConnection] = $owners[0];

        foreach ($this->intents->mayExistFor($owner, $orderLocalId, InvoiceIssuer::PROFORMA) as $intent) {
            if ($intent->connectionId === $ownerConnection) {
                return $intent;
            }
        }

        return null;
    }

    /**
     * For an order the shop refuses now (cancelled, deleted, another environment): its proforma that may exist or is
     * referenced goes through the gate with that state, so it is held. Null when there is none, or Fakturoid proved it
     * absent.
     *
     * @param string $reason the code that stops the order (ORDER_CANCELLED, ...)
     * @param bool $hold false: a referenced proforma has its record and PDF finished, without the gate
     * @return array<string, mixed>|null
     */
    public function recoverPending(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $reason, bool $hold = true): ?array
    {
        $intent = $this->intents->find($connection->id(), self::operationKey($connection, $order));
        $state = [strtolower($reason)];
        $issued = $this->references->issuedProforma($connection, $order);

        if ($issued === null && !$intent?->mayExist() && ($moved = $this->intentOf($connection, $order->source, $order->localId)) !== null
            && $moved->orderSource !== $order->source) {
            return $this->recoverGone($connection, $moved->orderSource, $order->localId, $client, $reason);
        }

        if ($issued !== null && !$hold) {
            return $this->finish($connection, $order, $client, $issued, $intent, [], false);
        }

        if ($issued !== null) {
            return $this->settle($connection, $order, $client, $issued, $intent, $this->differences($connection, $order, $client, $intent, $state));
        }

        return $intent?->mayExist() ? $this->recover($connection, $order, $client, $intent, $state) : null;
    }

    /**
     * For an order the shop no longer knows (ORDER_NOT_FOUND, no order source): its proforma that may exist is looked
     * up from what the intent stored and held. K44 gets it with the PDF role stored before the send; without one, the
     * legal role is not known and it is referenced and watched only. Null when no proforma of the connection may
     * exist, or Fakturoid proved it absent.
     *
     * @return array<string, mixed>|null
     */
    public function recoverGone(Connection $connection, string $orderSource, string $orderLocalId, FakturoidClient $client, string $reason): ?array
    {
        $intent = $this->intentOf($connection, $orderSource, $orderLocalId);

        if ($intent === null) {
            return null;
        }

        $order = self::standIn($connection, $intent);
        $state = [strtolower($reason)];
        $issued = $this->references->issuedProforma($connection, $order);

        if ($issued !== null) {
            return $this->settle($connection, $order, $client, $issued, $intent, $this->differences($connection, $order, $client, $intent, $state, false), true);
        }

        return $this->recover($connection, $order, $client, $intent, $state, build: false, gone: true);
    }

    /**
     * A capture of an order with a proforma (spec §12.2): posted as a payment on the proforma with the scenario's
     * follow-up document, never as an invoice. A proforma that may exist is recovered first, only ever looked up;
     * proven absent, null is answered and the capture is the invoice's. Then the hold gate (an open hold parks the
     * payment on its review), the K44 document (gone: LEGAL_DOCUMENT_MISSING, the payment parks) and its PDF.
     *
     * @return array<string, mixed>|null null when the order has no proforma of the connection
     * @throws FakturoidException
     */
    public function capture(Connection $connection, Capture $capture, FakturoidClient $client, OrderReader $orders): ?array
    {
        $intent = $this->intentOf($connection, $capture->commerceSource, $capture->orderLocalId);
        $gone = null;

        try {
            if ($intent !== null && $intent->orderSource !== $capture->commerceSource) {
                throw new OrderRefused(self::SOURCE_CHANGED, "Order {$capture->orderLocalId} moved from {$intent->orderSource} to {$capture->commerceSource}.");
            }

            $order = $orders->snapshot($capture->orderLocalId);

            if ($order->source !== $capture->commerceSource) {
                throw new OrderRefused(OrderRefused::ORDER_NOT_FOUND, "The order source does not know order {$capture->orderLocalId} of {$capture->commerceSource}.");
            }
        } catch (OrderRefused $e) {
            if ($intent === null) {
                return null;
            }

            $gone = $e->errorCode;
            $order = self::standIn($connection, $intent);
        }

        $issued = $this->references->issuedProforma($connection, $order);

        // Settled by its final invoice (FK08) or Fakturoid's paid one: a later capture is the invoice's.
        if (($issued === null && $intent === null) || $this->references->invoice($connection, $order) !== null) {
            return null;
        }

        $state = $gone === null ? $this->refusal($connection, $orders, $order) : [strtolower($gone)];

        if ($issued === null) {
            if ($this->recover($connection, $order, $client, $intent, $state, $gone === null, $gone !== null, lookupOnly: true) === null) {
                return null;
            }

            $issued = $this->references->issuedProforma($connection, $order) ?? throw new \LogicException('The recovered proforma has no reference.');
            $intent = $this->intents->reload($intent);
            $diff = $this->differences($connection, $order, $client, $intent, $state, $gone === null);
        } else {
            // Recorded first (a crash between the reference and K44 left it out), through the same gate.
            if ($this->references->documentId($connection, $order, OrderReferences::ROLE_PROFORMA) === null) {
                try {
                    $client->get("invoices/{$issued->id}.json");
                } catch (NotFound) {
                    throw $this->missing($connection, $order, $issued, null);
                }
            }

            $diff = $this->differences($connection, $order, $client, $intent, $state, $gone === null);
            $this->settle($connection, $order, $client, $issued, $intent, $diff, $gone !== null);
            $intent = $intent === null ? null : $this->intents->reload($intent);
        }

        $hold = $this->gate($connection, $order, $issued, $intent, $diff);

        if ($hold !== null) {
            throw self::awaitingReview($order, $hold['review_id'], "The proforma of order {$order->localId} is held (" . implode(', ', $hold['fields'])
                . '); the payment is posted once the review item is closed.');
        }

        $documentId = $this->references->documentId($connection, $order, OrderReferences::ROLE_PROFORMA);

        // Fail closed: a payment is never posted on a proforma whose legal document is not there.
        if ($documentId === null || !$this->documents->exists($documentId)) {
            throw $this->missing($connection, $order, $issued, $documentId);
        }

        if ($this->documents->pdfPending($connection, $order, $documentId, OrderReferences::ROLE_PROFORMA)) {
            throw new WaitingFor(WaitingFor::AWAITING_PDF, "The PDF of Fakturoid proforma {$issued->number} is not kept yet; the payment of order {$order->localId} is posted once it is.",
                [DocumentRecorder::pdfSubject($connection->id(), $issued->id)]);
        }

        $terms = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);
        $followup = $this->followup($connection, $order, AdvanceScenario::fromTerms($terms));
        $posted = $this->poster()->post($connection, $order, $issued, $capture, $client, $this->remaining($order, $capture), false,
            $followup === null ? [] : ['proforma_followup_document' => $followup]);
        $receipt = ['proforma_id' => $issued->id, 'number' => $issued->number, 'document_id' => $documentId];

        if (isset($posted['skipped'])) {
            return $receipt + ['payment_skipped' => $posted['skipped']];
        }

        $this->documents->linkPayment($documentId, $capture->paymentId);
        // The payment may be a part one: the job asks Fakturoid whether the proforma is paid.
        $this->documents->proformaPaid($connection, $issued->id, 'payment-' . $posted['payment_id']);

        return $receipt + ['payment_id' => $posted['payment_id']] + array_filter(['payment_adopted' => $posted['adopted'] ?: null]);
    }

    /**
     * The document Fakturoid issues for a payment on the proforma. That is a new document, so the order is claimed for
     * it. When it is not Fakturoid's, the payment is posted without one; only a payment that would issue the final
     * invoice of an undecided order waits, as nothing would issue that invoice later (a tax document has its job).
     *
     * @throws NotOurOrder
     */
    private function followup(Connection $connection, OrderSnapshot $order, ?AdvanceScenario $scenario): ?string
    {
        if ($scenario === null || $scenario->scenario === AdvanceScenario::MANUAL || ($refusal = $this->claims->refusal($order, $connection)) === null) {
            return $scenario?->followup();
        }

        if ($refusal->undecided() && $scenario->scenario === AdvanceScenario::FINAL_ON_PAYMENT) {
            throw $refusal;
        }

        return AdvanceScenario::FOLLOWUP[AdvanceScenario::MANUAL];
    }

    /**
     * The hold gate for a payment met on the proforma in Fakturoid (FK08, CaptureRecorder): the gate a gateway capture
     * passes, with the order's refusal as a difference. It may call Fakturoid (the comparison rebuilds the payload), so
     * it runs before any lock. Null when nothing holds.
     *
     * @return array{fields: list<string>, review_id: int}|null
     * @throws FakturoidException a passing error of the comparison (rate limit, outage)
     */
    public function holdFor(Connection $connection, OrderSnapshot $order, FakturoidClient $client, OrderReader $orders): ?array
    {
        $intent = $this->intentOf($connection, $order->source, $order->localId);
        $diff = $this->differences($connection, $order, $client, $intent, $this->refusal($connection, $orders, $order));

        return $this->gate($connection, $order, $this->references->issuedProforma($connection, $order), $intent, $diff);
    }

    /** No proforma may exist yet: every check of the order applies. */
    private function fresh(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor, ?IssueIntent $intent): array
    {
        try {
            $route = $this->router->route($order);
        } catch (WaitingFor|OrderRefused $e) {
            // Fakturoid's order waits for its connection; another service's is not eligible, or ends with the claim.
            $skip = $this->claims->expected($order) === null ? null : $this->eligible($connection, $order, $trigger, null);

            if ($skip !== null) {
                return $skip;
            }

            throw $this->claims->refusal($order, null, $actor) ?? $e;
        }

        if (($skip = $this->eligible($connection, $order, $trigger, $route)) !== null) {
            return $skip;
        }

        $this->claims->claim($order, $connection, $actor);
        $scenario = AdvanceScenario::resolve($connection, $this->settings);
        $this->refuseDeposit($connection, $order);
        // Pinned before the create: a route that changed meanwhile cannot let two connections issue.
        $this->router->ensurePinned($connection, $order, $route, 'proforma');

        $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::PROFORMA, self::operationKey($connection, $order),
            CustomIds::proforma((string) $this->settings->get(null, 'site', 'default'), $order), $trigger, $actor);
        $mode = VariableSymbol::mode($connection, $this->settings);
        [$draft, $match, $claim] = $this->prepare($connection, $order, $client, $intent, VariableSymbol::decide($mode, $order), $scenario, $mode, $this->clock->now());
        $proforma = $this->send($connection, $order, $client, $intent, $draft, $match, $claim);

        return $this->settle($connection, $order, $client, $proforma, $this->intents->reload($intent), ['fields' => [], 'code' => null, 'claim' => $claim]);
    }

    /**
     * The proforma may exist: the checks of the order as it is now (under the trigger it was sent with) only tell
     * how it differs; recover() looks it up before anything else.
     */
    private function resume(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $actor, IssueIntent $intent): array
    {
        $state = [];

        try {
            $route = $this->router->route($order);
            $skip = $this->eligible($connection, $order, $intent->trigger ?? $trigger, $route);

            if ($skip !== null) {
                $state[] = (string) $skip['skipped'];
            } else {
                AdvanceScenario::fromTerms($intent->terms) ?? AdvanceScenario::resolve($connection, $this->settings);
                $this->refuseDeposit($connection, $order);
                $this->router->ensurePinned($connection, $order, $route, 'proforma');
            }
        } catch (FakturoidException $e) {
            $state[] = strtolower($e->errorCode);
        }

        // A retry may send again, so it claims again; an order that is not Fakturoid's (any more) is only looked up.
        $refusal = $this->claims->refusal($order, $connection, $actor);
        $receipt = $this->recover($connection, $order, $client, $intent, $state, lookupOnly: $refusal !== null);

        if ($receipt === null && $refusal !== null) {
            throw $refusal;
        }

        return $receipt ?? $this->fresh($connection, $order, $client, $trigger, $actor, $this->intents->reload($intent));
    }

    /**
     * Finds the proforma of an intent that may exist. Issued before its reference: read back by its id. Otherwise
     * the order rebuilt as it was sent: no difference sends the same payload again through the issuer (which adopts
     * it or, proven absent, sends it unchanged); a difference, or `$lookupOnly`, only looks it up: in doubt, the gate
     * holds and InDoubt is thrown; proven absent, the intent is forgotten and null answered.
     *
     * @param list<string> $state how the order now stops a proforma
     * @return array<string, mixed>|null
     */
    private function recover(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, array $state, bool $build = true,
        bool $gone = false, bool $lookupOnly = false): ?array
    {
        $diff = $this->differences($connection, $order, $client, $intent, $state, $build);

        if ($intent->status === IssueIntents::ISSUED && $intent->documentId !== null) {
            // An order that changed, stopped or is not Fakturoid's any more is not asked to pay by email.
            $kept = $diff['fields'] === [] && !$gone && !$lookupOnly ? $this->issuer->kept($connection, $client, $intent) : null;
            $proforma = IssuedInvoice::fromApi($client->get("invoices/{$intent->documentId}.json")->data, $order->currency, false, $kept !== null && $kept->emailDue && !$kept->adopted)
                ->withMail($kept?->mailOrigin() ?? IssuedInvoice::UNMAILED);

            return $this->settle($connection, $order, $client, $proforma, $intent, $diff, $gone);
        }

        if ($diff['fields'] === [] && !$lookupOnly && $diff['claim'] !== null) {
            // The same payload with the buyer's real contact (the comparison built it without one).
            [$draft, $match, $claim] = $this->rebuild($connection, $order, $client, $intent, false);
            $proforma = $this->send($connection, $order, $client, $intent, $draft, $match, $claim);

            return $this->settle($connection, $order, $client, $proforma, $this->intents->reload($intent), $diff);
        }

        try {
            $proforma = $this->issuer->find($connection, $order, $client, $intent);
        } catch (InDoubt $e) {
            $this->gate($connection, $order, null, $intent, $diff);

            throw $e;
        }

        return $proforma === null ? null : $this->settle($connection, $order, $client, $proforma, $this->intents->reload($intent), $diff, $gone);
    }

    /**
     * The one way to a recorded proforma: the hold gate, then the reference, K44 and the watch.
     *
     * @param array{fields: list<string>, code: ?string, claim: ?array<string, mixed>} $diff
     * @return array<string, mixed>
     */
    private function settle(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, ?IssueIntent $intent, array $diff, bool $gone = false): array
    {
        $hold = $this->gate($connection, $order, $proforma, $intent, $diff);
        $reviews = $hold === null ? [] : [ReviewRequired::PROFORMA_ORDER_CHANGED];
        $receipt = $intent !== null && $this->references->proforma($connection, $order) === null
            ? $this->record($connection, $order, $client, $proforma, $intent, $reviews, $gone)
            : $this->finish($connection, $order, $client, $proforma, $intent, $reviews, $gone);

        return $receipt + array_filter(['held' => $hold['fields'] ?? null]);
    }

    /**
     * The hold gate: the difference (plus the total Fakturoid answered) held unless a closed review accepted it, and
     * an open hold kept. Null when nothing holds.
     *
     * @param array{fields: list<string>, code: ?string, claim: ?array<string, mixed>} $diff
     * @return array{fields: list<string>, review_id: int}|null
     */
    private function gate(Connection $connection, OrderSnapshot $order, ?IssuedInvoice $proforma, ?IssueIntent $intent, array $diff): ?array
    {
        $fields = $diff['fields'];
        $claim = $diff['claim'];

        // Adopted (a proforma this package did not send, or one changed in Fakturoid): another total is looked at.
        if ($proforma !== null && $claim !== null && $this->drifted($connection, $proforma, (int) $claim['total_minor'])) {
            $fields[] = 'proforma_total';
        }

        $fields = array_values(array_unique($fields));
        $details = array_filter(['order_local_id' => $order->localId, 'proforma_id' => $proforma?->id, 'fields' => $fields, 'code' => $diff['code']], static fn ($v) => $v !== null);

        if ($intent === null) {
            // Nothing stored to keep a hold on (a reference without an intent): the review only.
            return $fields === [] ? null : ['fields' => $fields, 'review_id' => $this->raise($connection, $order, $details)->id];
        }

        $intent = $this->intents->reload($intent);
        $review = $intent->holdReviewId === null ? null : $this->reviews->find($intent->holdReviewId);
        $open = $review !== null && $review->status === \Elcreator\aFinaFakturoid\Review\ReviewItem::OPEN;
        $fingerprint = $fields === [] ? null : self::digest((string) json_encode([$fields, $diff['code'], $claim['terms']['payload_fingerprint'] ?? null,
            $claim['terms']['buyer'] ?? null, $claim['terms']['payment_method'] ?? null, $claim['variable_symbol'] ?? null, $claim['total_minor'] ?? null,
            in_array('proforma_total', $fields, true) ? $proforma?->totalMinor : null]));

        // No difference, or one accepted earlier: an open review of a later difference still holds.
        if ($fingerprint === null || $fingerprint === $intent->acceptedFingerprint) {
            return $open && $intent->held() ? ['fields' => $intent->changedFields, 'review_id' => $review->id] : null;
        }

        if ($review !== null && $fingerprint === $intent->heldFingerprint) {
            if ($open) {
                return ['fields' => $intent->changedFields, 'review_id' => $review->id];
            }

            $this->intents->accept($intent, $fingerprint);

            return null;
        }

        $item = $this->raise($connection, $order, $details + ['fingerprint' => $fingerprint]);
        $this->intents->hold($intent, $fields, $fingerprint, $item->id);

        return ['fields' => $fields, 'review_id' => $item->id];
    }

    /**
     * How the order now differs from what the intent stored: `$state` (how the order stops a proforma now), then,
     * rebuilt with the stored date, symbol and scenario, the fields of the payload, the buyer and the payment
     * method; a build that fails is `unbuildable` with its code only. Side-effect free: no contact is looked up or
     * created. An error that may pass (rate limit, outage) is thrown, never taken for a difference.
     *
     * @param list<string> $state
     * @return array{fields: list<string>, code: ?string, claim: ?array<string, mixed>}
     */
    private function differences(Connection $connection, OrderSnapshot $order, FakturoidClient $client, ?IssueIntent $intent, array $state, bool $build = true): array
    {
        $diff = ['fields' => $state, 'code' => null, 'claim' => null];

        if ($intent === null || !isset($intent->terms['payload_fingerprint']) || !$build) {
            return $diff;
        }

        try {
            $claim = $this->rebuild($connection, $order, $client, $intent, true)[2];
        } catch (FakturoidException $e) {
            if ($e->retryable() || $e instanceof InDoubt) {
                throw $e;
            }

            // The error code only: a message may carry what the order holds.
            return ['fields' => [...$state, 'unbuildable'], 'code' => $e->errorCode, 'claim' => null];
        }

        return ['fields' => [...$state, ...self::changes($intent, $claim)], 'code' => null, 'claim' => $claim];
    }

    /**
     * The order built as the intent's last attempt was: its date, variable symbol and mode, and scenario.
     *
     * @param bool $offline without the buyer's contact (SubjectResolver::offline()), for a comparison only
     * @return array{InvoiceDraft, SubjectMatch, array<string, mixed>}
     */
    private function rebuild(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, bool $offline): array
    {
        $scenario = AdvanceScenario::fromTerms($intent->terms) ?? AdvanceScenario::resolve($connection, $this->settings);
        $builtAt = is_string($intent->terms['built_at'] ?? null) ? new \DateTimeImmutable($intent->terms['built_at']) : $this->clock->now();
        $mode = (string) ($intent->terms['variable_symbol_mode'] ?? VariableSymbol::mode($connection, $this->settings));

        return $this->prepare($connection, $order, $client, $intent, $intent->variableSymbol, $scenario, $mode, $builtAt, $offline ? $this->subjects->offline($connection, $order) : null);
    }

    /**
     * @param array<string, mixed> $claim
     */
    private function send(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, InvoiceDraft $draft, SubjectMatch $match, array $claim): IssuedInvoice
    {
        $symbol = $claim['variable_symbol'];

        // Fail closed: a collision check that may not see the symbol is no check (a first send only).
        if ($symbol !== null && $intent->sentAt === null && !VariableSymbol::searchVerified($connection, $this->settings)) {
            throw new ReviewRequired(ReviewRequired::VS_CHECK_UNAVAILABLE, "Order {$order->localId} would get the variable symbol {$symbol}, but Fakturoid's search is not verified "
                . 'to find a symbol (proforma.vs_search_verified); no proforma was issued.', SubjectResolver::orderKey($order),
                ['order_local_id' => $order->localId, 'variable_symbol' => $symbol]);
        }

        try {
            return $this->issuer->create($connection, $order, $draft->payload, $client, $intent, $claim,
                function (ConnectionInterface $db) use ($connection, $order, $intent, $symbol): void {
                    if ($this->invoiceMayExist($connection, $order, $db)) {
                        throw self::invoiced($order);
                    }

                    // Sent or issued elsewhere and not yet in Fakturoid's search, or not settled there.
                    if ($symbol !== null && ($held = $this->intents->holding($db, $connection->id(), $symbol, $intent->id, $this->states)) !== []) {
                        throw self::collision($order, $symbol, [], count($held));
                    }
                },
                function () use ($connection, $client, $order, $intent, $symbol): void {
                    // An invoice create from before the intents (FK05) left no row to check: the invoice is looked for
                    // in Fakturoid by its custom_id (KR-44: the kernel's operations cannot be read by key).
                    if ($this->intents->find($connection->id(), InvoiceIssuer::invoiceKey($connection, $order)) === null
                        && $this->issuer->documents($client, CustomIds::order((string) $this->settings->get(null, 'site', 'default'), $order), InvoiceIssuer::INVOICE) !== []) {
                        throw self::invoiced($order);
                    }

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
    }

    /**
     * The reference with the variable symbol Fakturoid answered and the terms sent, then K44 and polling.
     *
     * @param list<string> $reviews codes raised on the way
     * @return array<string, mixed>
     */
    private function record(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, IssueIntent $intent, array $reviews, bool $gone): array
    {
        $requested = $intent->variableSymbol;
        $issuedSymbol = $proforma->variableSymbol ?? $requested;

        // Fakturoid kept another symbol than the one sent: the proforma stands, and a person looks at it.
        if ($requested !== null && $proforma->variableSymbol !== null && !VariableSymbol::same($requested, $proforma->variableSymbol)) {
            $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::VS_MISMATCH, SubjectResolver::orderKey($order),
                ['order_local_id' => $order->localId, 'proforma_id' => $proforma->id, 'sent' => $requested, 'issued' => $proforma->variableSymbol]);
            $reviews[] = ReviewRequired::VS_MISMATCH;
        }

        if ($proforma->variableSymbol === null && $issuedSymbol !== null) {
            $proforma = $proforma->with(['variable_symbol' => $issuedSymbol]);
        }

        $this->references->attachDocument($connection, $order, OrderReferences::ROLE_PROFORMA, $proforma, null, ['proforma' => array_filter(
            ['variable_symbol' => $issuedSymbol, 'requested_variable_symbol' => $requested, 'intent_id' => $intent->id]
                + array_diff_key($intent->terms, array_flip(['buyer', 'payload_fingerprint'])),
            static fn ($v) => $v !== null,
        )]);

        return $this->finish($connection, $order, $client, $proforma, $intent, array_values(array_unique($reviews)), $gone);
    }

    /**
     * K44 as Fakturoid issued the proforma, its PDF with the role stored for the buyer it was issued to, then the watch.
     *
     * @param list<string> $reviews
     * @return array<string, mixed>
     */
    private function finish(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma, ?IssueIntent $intent, array $reviews, bool $gone): array
    {
        $documentId = $this->references->documentId($connection, $order, OrderReferences::ROLE_PROFORMA);
        $role = is_string($intent?->terms['legal_role'] ?? null) ? $intent->terms['legal_role'] : null;
        $pdf = null;

        // An order the shop no longer knows tells no buyer: without a stored role there is nothing to record by.
        if (!$gone || $role !== null) {
            if ($documentId === null) {
                ['document_id' => $documentId, 'pdf' => $pdf] = $this->documents->record($connection, $order, $proforma, $client, OrderReferences::ROLE_PROFORMA, $role);
            } else {
                $pdf = $this->documents->ensurePdf($connection, $order, $proforma, $documentId, OrderReferences::ROLE_PROFORMA, $role);
            }
        }

        if ($this->opened !== null) {
            ($this->opened)($connection, $proforma->id);
        }

        $terms = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);

        return ['proforma_id' => $proforma->id, 'number' => $proforma->number, 'variable_symbol' => $terms['variable_symbol'] ?? $proforma->variableSymbol,
            'scenario' => $terms['scenario'] ?? null, 'document_id' => $documentId]
            + array_filter(['adopted' => $proforma->adopted ?: null, 'pdf' => $pdf, 'order_gone' => $gone ?: null, 'reviews' => $reviews ?: null]);
    }

    /** The review LEGAL_DOCUMENT_MISSING raised, and the capture parked on it. */
    private function missing(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, ?string $documentId): WaitingFor
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::LEGAL_DOCUMENT_MISSING, SubjectResolver::orderKey($order),
            ['order_local_id' => $order->localId, 'proforma_id' => $issued->id, 'document_id' => $documentId]);

        return self::awaitingReview($order, $item->id, "The K44 document of proforma {$issued->number} is missing; the payment of order {$order->localId} is not posted.");
    }

    /**
     * The skip or refusal of the order as it is now; null when it may get a proforma. A null route: none was found.
     *
     * @return array<string, mixed>|null
     * @throws OrderRefused PROFORMA_DISABLED, ORDER_INVOICED
     */
    private function eligible(Connection $connection, OrderSnapshot $order, string $trigger, ?RouteDecision $route): ?array
    {
        if ($route !== null && !$route->isFor($connection)) {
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

        if ($trigger === self::ON_ORDER) {
            if (!ProformaTrigger::automatic($connection, $this->settings)) {
                return ['skipped' => 'trigger'];
            }

            if (!ProformaTrigger::qualifies($connection, $this->settings, $order)) {
                return ['skipped' => 'payment_method'];
            }
        }

        if ($trigger === self::ON_ORDER && ($skip = $this->paid($order)) !== null) {
            return ['skipped' => $skip];
        }

        return null;
    }

    /**
     * The payload and the claim: what the attempt records before it sends (variable symbol, total, terms with the
     * time of the build, the payload's and the buyer's fingerprints, the payment method and the PDF's K44 role).
     *
     * @return array{InvoiceDraft, SubjectMatch, array<string, mixed>}
     */
    private function prepare(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent, ?string $symbol, AdvanceScenario $scenario,
        string $mode, \DateTimeImmutable $now, ?SubjectMatch $match = null): array
    {
        $match ??= $this->subjects->resolve($connection, $order, $client);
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
        $method = property_exists($order, 'paymentMethod') ? $order->paymentMethod?->code : null;
        $claim = ['variable_symbol' => $symbol, 'total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency,
            'terms' => $scenario->toArray() + ['variable_symbol_mode' => $mode, 'built_at' => $now->format(DATE_ATOM),
                'payload_fingerprint' => self::fingerprint(['custom_id' => $intent->customId] + $draft->payload),
                'buyer' => self::fingerprint(array_diff_key($this->subjects->payload($connection, $order, ''), array_flip(self::NOT_BUYER))),
                'payment_method' => $method,
                'legal_role' => DocumentRecorder::roleFor($connection, $order)]];

        return [$draft, $match, $claim];
    }

    private function invoiceMayExist(Connection $connection, OrderSnapshot $order, ?ConnectionInterface $db = null): bool
    {
        return $this->references->invoice($connection, $order) !== null
            || $this->intents->mayExist($connection->id(), $order->source, $order->localId, InvoiceIssuer::INVOICE, $db)
            || $this->intents->mayExist($connection->id(), $order->source, $order->localId, InvoiceIssuer::FINAL, $db);
    }

    /**
     * The order built as its final invoice (FK08, §11.4): the lines as an invoice, document type `final_invoice`, the
     * custom_id given, every date of taxable supply the setting may name set to `$supplied` (LB-CZ-VAT-21). FinalInvoices
     * adds the tax documents, the proforma and the date itself.
     */
    public function finalDraft(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $customId, \DateTimeImmutable $supplied): InvoiceDraft
    {
        $match = $this->subjects->resolve($connection, $order, $client);
        $links = [];

        foreach ($order->lines as $line) {
            $link = $this->items->link($connection, $order->source, $line, $client);

            if ($link !== []) {
                $links[$line->lineKey] = $link;
            }
        }

        return $this->builder->build($connection, $order, new InvoiceContext(
            subjectId: $match->subjectId,
            now: $this->clock->now(),
            paymentDate: $supplied,
            triggerDate: $supplied,
            trigger: 'manual',
            links: $links,
            sharedSubject: $match->via === SubjectMatch::CATCH_ALL,
            documentType: InvoiceIssuer::FINAL,
            customId: $customId,
        ));
    }

    /** findRecoverable() for the connection: null when the intent found is another connection's. */
    private function intentOf(Connection $connection, string $orderSource, string $orderLocalId): ?IssueIntent
    {
        $intent = $this->findRecoverable($orderLocalId, $orderSource, $connection->id());

        return $intent?->connectionId === $connection->id() ? $intent : null;
    }

    /** @return list<string> why the order reader refuses the order now, if it does */
    private function refusal(Connection $connection, OrderReader $orders, OrderSnapshot $order): array
    {
        try {
            $orders->read($connection, $order->localId);

            return [];
        } catch (OrderRefused $e) {
            return [strtolower($e->errorCode)];
        }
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

    /** The capture's Finance payment less refunds (PaymentPoster lowers the payment to it); null without Finance. */
    private function remaining(OrderSnapshot $order, Capture $capture): ?int
    {
        if ($capture->financePaymentId === null) {
            return null;
        }

        $all = ($this->financePayments)($order)
            ?? throw new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "Order {$order->localId} has more payment records in aFina Finance than are read; what is left of the payment is not known, so nothing is posted automatically.",
                [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);

        return PaymentPoster::remainingOf($all, $capture);
    }

    private function poster(): PaymentPoster
    {
        return $this->payments ?? throw new \LogicException('ProformaExporter needs the PaymentPoster to post a payment on a proforma.');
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
    private function drifted(Connection $connection, IssuedInvoice $proforma, int $totalMinor): bool
    {
        return $proforma->totalMinor !== null
            && abs($proforma->totalMinor - $totalMinor) > max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
    }

    /**
     * @param array<string, mixed> $claim
     * @return list<string> what differs from the last send (field names only); empty when nothing does
     */
    private static function changes(IssueIntent $sent, array $claim): array
    {
        $changes = [];
        $pairs = [
            'total_minor' => [$sent->totalMinor, $claim['total_minor'] ?? null],
            'currency' => [$sent->currency, $claim['currency'] ?? null],
            'variable_symbol' => [$sent->variableSymbol, $claim['variable_symbol'] ?? null],
            // Any other field of the payload: a line, a term.
            'payload' => [$sent->terms['payload_fingerprint'] ?? null, $claim['terms']['payload_fingerprint'] ?? null],
        ];

        // The buyer lives in the subject, outside the payload.
        foreach (['buyer', 'payment_method'] as $term) {
            if (array_key_exists($term, $sent->terms)) {
                $pairs[$term] = [$sent->terms[$term], $claim['terms'][$term] ?? null];
            }
        }

        foreach ($pairs as $field => [$then, $now]) {
            if ($then !== $now) {
                $changes[] = $field;
            }
        }

        return $changes;
    }

    /**
     * An order the shop no longer knows, as its intent knows it: references, reviews and the lookup need no more.
     */
    private static function standIn(Connection $connection, IssueIntent $intent): OrderSnapshot
    {
        $currency = $intent->currency ?? 'EUR';

        return new OrderSnapshot($intent->orderSource, $intent->orderLocalId, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '', $currency,
            new Money($intent->totalMinor ?? 0, $currency), [], true);
    }

    /** @param array<string, mixed> $details */
    private function raise(Connection $connection, OrderSnapshot $order, array $details): \Elcreator\aFinaFakturoid\Review\ReviewItem
    {
        return $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::PROFORMA_ORDER_CHANGED, SubjectResolver::orderKey($order), $details);
    }

    private static function awaitingReview(OrderSnapshot $order, int $reviewId, string $message): WaitingFor
    {
        return new WaitingFor(WaitingFor::AWAITING_REVIEW, $message, [ReviewQueue::subject($reviewId), ['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);
    }

    private static function digest(string $value): string
    {
        return 'sha256:' . implode('-', str_split(hash('sha256', $value), 16));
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
