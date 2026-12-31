<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * `payment.create` (spec §12.1, §18.1): one Fakturoid payment per capture and invoice, `paid_on` the capture's local
 * date in `fakturoid.timezone`, the amount the capture's allocation to the order.
 *
 * Before it is sent the payment intent is committed (rule 3), so the inbound side recognises the payment as the
 * package's own even when its answer is lost or the process dies after sending. A lost answer is recovered from the
 * invoice's `payments[]` only when exactly one payment can be told apart as ours: bound to no intent, the same
 * amount and `paid_on`, and a `created_at` between 60 s before the operation was recorded and the end of the send
 * window (last send + `http.timeout` + `operations.absent_margin_seconds`). Nothing is decided before the window
 * has passed, as the write may still land next to an equal payment of someone else's. After it: one such payment is
 * adopted, none is absent, and several, one without `created_at` or one recorded after the window are the review
 * IN_DOUBT_AMBIGUOUS, never a guess.
 *
 * The inbound side (FK06) binds a payment it meets before our answer to the pending intent; the effect and the
 * recovery read the intent first, so such a payment is taken as this one and nothing is sent again.
 *
 * Fakturoid refuses a payment on a paid invoice (403, A.20): nothing was written, so any payment there was made by
 * someone else and its time says nothing; the one unbound payment of the same amount and date is adopted, several
 * are IN_DOUBT_AMBIGUOUS, none is the review ALREADY_PAID; nothing is forced.
 *
 * With aFina's ExternalOrigins (ExportOrigins) a capture with a Finance payment opens its export right before the send,
 * ends it as exported once the payment stands (sent, bound or adopted) and as failed when nothing was sent or the
 * recovery read proved nothing landed; an answer in doubt leaves it open until that read.
 *
 * With aFina's ledger of e-mails `send_thank_you_email` is on only for a write that claimed the thanks (PaymentThanks).
 */
final class PaymentPoster
{
    public const SCOPE = 'fakturoid.payment.write';
    public const ENTITY = 'payment';
    public const LOCAL_TYPE = 'payment_fact';
    /** The refs of a capture of several orders, apart from any fact id (`Capture::$split`). */
    public const LOCAL_TYPE_SPLIT = 'payment_allocation';
    public const ROLE = 'payment';

    /**
     * @param \Closure(string, string): bool|null $mayExport whether a Finance payment may go to the connection
     *        (aFina's ExternalOrigins::mayExport(): false for money aFina adopted from it); null on an aFina without it
     */
    public function __construct(
        private readonly OperationRunner $runner,
        private readonly PaymentIntents $intents,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?\Closure $mayExport = null,
        private readonly ?ExportOrigins $origins = null,
        private readonly ?PaymentThanks $thanks = null,
    ) {
    }

    /**
     * @param int|null $remaining the capture's Finance payment, captured less refunded; null without Finance
     * @param bool $repriced internal: the attempt was just lowered to what is left, and is sent once more under its new key
     * @param array<string, string> $extra more fields of the payment (a proforma's `proforma_followup_document`)
     * @return array{payment_id: ?int, adopted: bool, skipped?: string} `skipped: refunded` when nothing is left to post,
     *         `skipped: from_connection` for money aFina adopted from this Fakturoid account
     * @throws FakturoidException
     */
    public function post(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, Capture $capture, FakturoidClient $client, ?int $remaining = null, bool $repriced = false, array $extra = []): array
    {
        $currency = $invoice->currency !== '' ? $invoice->currency : $order->currency;

        if ($capture->money->currency !== $currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The capture is in {$capture->money->currency} and the Fakturoid invoice {$invoice->number} in {$currency}.");
        }

        $stored = $this->references->find($this->query($connection, $capture->factRef, $capture->split));

        // A payment 0.1.10 began under the old ref keeps it. An old ref two orders of the event shared is matched only
        // by its intent, whose key names this invoice; one of a single order also by its reference, as 0.1.10 did.
        // A single-order fact `<fact>:<order>` keys the same ref and intent, so what is found there counts only when
        // it is proven this capture's (ownsLegacy); anything else is a person's decision, never a second payment.
        if ($stored === null && $capture->legacyRef !== null) {
            $old = $this->references->find($this->query($connection, $capture->legacyRef));
            $oldIntent = $this->intents->find($connection->id(), $this->operationKey($connection, $invoice->id, $capture->legacyRef));
            $old = $capture->legacyShared ? null : $old;

            if ($old !== null || $oldIntent !== null) {
                if (!$this->ownsLegacy($capture, $old, $oldIntent)) {
                    throw $this->foreignRef($order, $invoice, $capture, $capture->legacyRef, $old?->externalId ?? $oldIntent?->paymentId);
                }

                $capture = $capture->legacy();
                $stored = $old;
            }
        } elseif ($capture->spellsLegacy()) {
            // The reverse: a single-order fact `<fact>:<order>` meets what 0.1.10 keyed for an order of split `<fact>`.
            $intent = $this->intents->find($connection->id(), $this->operationKey($connection, $invoice->id, $capture->factRef));

            if (($stored !== null || $intent !== null) && !$this->ownsLegacy($capture, $stored, $intent)) {
                throw $this->foreignRef($order, $invoice, $capture, $capture->factRef, $stored?->externalId ?? $intent?->paymentId);
            }
        }

        if ($stored !== null) {
            return ['payment_id' => (int) $stored->externalId, 'adopted' => false];
        }

        // Adopted from this account (ACC-07): it is in Fakturoid already, and posting it would count it twice.
        if ($this->mayExport !== null && $capture->financePaymentId !== null && !($this->mayExport)($connection->id(), $capture->financePaymentId)) {
            return ['payment_id' => null, 'adopted' => false, 'skipped' => 'from_connection'];
        }

        $paidOn = $capture->paidAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
        $amount = $capture->money->amount_minor;
        $key = $this->operationKey($connection, $invoice->id, $capture->factRef, $capture->split);
        $intent = $this->intents->claim($connection, $invoice->id, $amount, $remaining, $capture->financePaymentId, $currency, $paidOn, $capture->factRef, $key, $capture->eventId);

        if ($intent === null || $intent->status === PaymentIntents::VOID) {
            return ['payment_id' => null, 'adopted' => false, 'skipped' => 'refunded'];
        }

        // An attempt that may have landed keeps its amount: recovery looks for what was sent. One about to be sent
        // (never sent, or proven absent) is lowered to what is left first, in the effect below.
        $amount = $intent->amountMinor;
        $lowered = null;

        // The inbound side met the payment first and bound it to this intent.
        if ($intent->paymentId !== null) {
            return $this->finish($connection, $capture, $intent, $intent->paymentId, true);
        }

        $body = ['paid_on' => $paidOn, 'amount' => (new Money($amount, $currency))->toDecimalString(), 'send_thank_you_email' => (bool) $this->settings->get($connection, 'payments.thank_you_email', false)] + $extra;
        $request = new OperationRequest(
            // The amount is in the key: an attempt retried at another amount is another request to the kernel.
            idempotencyKey: self::idempotencyKey($key, $amount),
            class: OperationClass::FINANCIAL_WRITE,
            body: ['document_id' => $invoice->id, 'fact_ref' => $capture->factRef, 'amount_minor' => $amount, 'currency' => $currency, 'paid_on' => $paidOn],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . $invoice->id,
            recovery: RecoveryStrategy::QUERY,
        );

        $refused = null;
        $doubt = null;
        $result = $this->runner->run(
            $request,
            function (OperationContext $context) use ($client, $connection, $invoice, $body, $amount, $paidOn, $order, $intent, $remaining, $capture, &$refused, &$lowered): array {
                // The inbound side may have bound the payment meanwhile (a webhook or poll before our answer).
                $bound = $this->intents->find($intent->connectionId, $intent->operationKey)?->paymentId;

                if ($bound !== null) {
                    return ['id' => $bound, 'adopted' => true];
                }

                if ($remaining !== null && $capture->financePaymentId !== null) {
                    $left = $this->intents->reprice($intent, $remaining, $capture->financePaymentId);

                    if ($left !== $amount) {
                        $lowered = $left;
                        // An attempt opened by an earlier run that proved absent ends: nothing is sent at that amount.
                        $this->exportFailed($connection, $capture, $intent);

                        throw new OperationNotSentException('The capture was refunded in part or in full before its payment was sent.');
                    }
                }

                // Recorded before the send, as the intent: a lost answer leaves the export open for the ledger.
                try {
                    // First, so that a retry of an earlier unended failure never ends the export this send opens.
                    $this->intents->exportReopened($intent);
                    $this->origins?->exporting($connection, $capture, $intent, new Money($amount, $intent->currency));
                } catch (\Throwable) {
                    // Nothing is sent: an attempt an earlier run left open ends, or is marked again for fakturoid:poll.
                    $this->exportFailed($connection, $capture, $intent);
                    // A fixed message: a database error may carry SQL and bindings into receipts.
                    $refused = new Transient(Transient::UNKNOWN, 'aFina could not record the payment as exported, so it was not sent.', null, false);

                    throw new OperationNotSentException($refused->getMessage());
                }

                // Before the send, so the inbound side knows the window in which this payment may appear.
                $previous = $this->intents->markSent($intent, $this->clock->now());
                $thanks = null;

                if ($this->thanks?->active() ?? false) {
                    $thanks = $this->thanks->claim($connection, $order, $capture, fn (): bool => $this->sharedContact($connection, $client, $invoice->id));
                    $body['send_thank_you_email'] = $thanks !== null;
                }

                try {
                    try {
                        $paid = $client->post("invoices/{$invoice->id}/payments.json", $body)->data;
                        $this->thanks?->sent($thanks);

                        return ['id' => (int) ($paid['id'] ?? 0), 'adopted' => false];
                    } catch (PolicyRefused $e) {
                        $this->thanks?->notSent($thanks, false);

                        if ($e->errorCode !== ReviewRequired::ALREADY_PAID) {
                            $refused = $e;

                            throw new OperationNotSentException($e->getMessage());
                        }

                        // Bound by the inbound side meanwhile: candidates() leaves bound payments out.
                        $bound = $this->intents->find($intent->connectionId, $intent->operationKey)?->paymentId;

                        if ($bound !== null) {
                            return ['id' => $bound, 'adopted' => true];
                        }

                        // A payment recorded before this operation counts too (a person or bank pairing paid it).
                        $candidates = $this->candidates($connection, $client, $invoice->id, $amount, $paidOn);

                        if (count($candidates) === 1) {
                            return ['id' => (int) $candidates[0]['id'], 'adopted' => true];
                        }

                        $refused = count($candidates) > 1 ? $this->ambiguous($order, $invoice, $candidates) : new ReviewRequired(ReviewRequired::ALREADY_PAID, "Fakturoid refused the payment: invoice {$invoice->number} is already paid, and no payment of the same amount and date is on it.",
                            SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'amount_minor' => $amount, 'paid_on' => $paidOn], 403);

                        throw new OperationNotSentException($e->getMessage());
                    } catch (InDoubt $e) {
                        $this->thanks?->unknown($thanks);

                        throw $e;
                    } catch (Transient $e) {
                        if ($e->sent) {
                            $this->thanks?->unknown($thanks);

                            throw $e;
                        }

                        $this->thanks?->notSent($thanks, true);

                        $refused = $e;

                        throw new OperationNotSentException($e->getMessage());
                    } catch (FakturoidException $e) {
                        $this->thanks?->notSent($thanks, $e->retryable());
                        $refused = $e;

                        throw new OperationNotSentException($e->getMessage());
                    }
                } catch (OperationNotSentException $e) {
                    // Not sent after all: an intent that never left binds nothing on the inbound side.
                    $this->intents->restoreSent($intent, $previous);
                    $this->exportFailed($connection, $capture, $intent);

                    throw $e;
                }
            },
            function (OperationContext $context) use ($connection, $client, $invoice, $amount, $paidOn, $intent, $capture, &$doubt): Recovery {
                // Bound by the inbound side: that payment is this one, and it is excluded from the candidates below.
                $bound = $this->intents->find($intent->connectionId, $intent->operationKey)?->paymentId;

                if ($bound !== null) {
                    return Recovery::found(['id' => $bound, 'adopted' => true]);
                }

                $recovery = $this->recover($connection, $client, $invoice->id, $amount, $paidOn, $context, $doubt);

                // Proven absent: the export failed; the effect runs again at once and opens it anew if it sends.
                if ($recovery->kind === Recovery::ABSENT) {
                    $this->exportFailed($connection, $capture, $intent);
                }

                return $recovery;
            },
        );

        if ($result->succeeded() && (int) ($result->result['id'] ?? 0) > 0) {
            $id = (int) $result->result['id'];

            if (!$this->intents->bind($intent, $id)) {
                throw new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, "Fakturoid payment {$id} on invoice {$invoice->number} is bound to another capture already; this capture's payment is not known.",
                    SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'payment_id' => $id]);
            }

            return $this->finish($connection, $capture, $intent, $id, (bool) ($result->result['adopted'] ?? false));
        }

        if ($lowered === 0) {
            return ['payment_id' => null, 'adopted' => false, 'skipped' => 'refunded'];
        }

        // Lowered: another amount is another request, under its own key; the old one keeps its history.
        if ($lowered !== null && !$repriced) {
            return $this->post($connection, $order, $invoice, $capture, $client, $remaining, true, $extra);
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            if (!$refused->retryable()) {
                $this->intents->fail($intent);
                // Once more: another capture may have read the intent as in doubt before it was marked failed.
                $this->exportFailed($connection, $capture, $intent);
            }

            throw $refused;
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is posting this payment right now.', null, false);
        }

        // The window has passed and the payment still cannot be told apart from another: a person decides.
        if ($doubt !== null) {
            throw $this->ambiguous($order, $invoice, $doubt);
        }

        throw new InDoubt('Whether Fakturoid recorded the payment is not known yet; it is looked up on the invoice before anything is sent again.');
    }

    /**
     * The capture's Finance payment, captured less refunded (what all its captures may post together); null when
     * Finance has no record of it.
     *
     * @param list<\Elcreator\aFina\Finance\Payments\PaymentRecord> $all the order's Finance payments
     */
    public static function remainingOf(array $all, Capture $capture): ?int
    {
        foreach ($all as $p) {
            if ($p->id === $capture->financePaymentId && $p->currency === $capture->money->currency) {
                return max(0, $p->capturedMinor - $p->refundedMinor);
            }
        }

        return null;
    }

    /** The reference of a capture's Fakturoid payment (`fakturoid/payment/payment_fact/<fact ref>`; `payment_allocation` when split). */
    public function query(Connection $connection, string $factRef, bool $split = false): ReferenceQuery
    {
        return new ReferenceQuery('fakturoid', self::ENTITY, $split ? self::LOCAL_TYPE_SPLIT : self::LOCAL_TYPE, Capture::ref($factRef), $connection->id(), $connection->environment(), '', self::ROLE);
    }

    private function sharedContact(Connection $connection, FakturoidClient $client, int $invoiceId): bool
    {
        $shared = $this->settings->get($connection, 'subjects.catch_all_subject_id');

        return is_numeric($shared) && (int) $shared === (int) ($client->get("invoices/{$invoiceId}.json")->data['subject_id'] ?? 0);
    }

    /** The kernel operation of an intent at an amount. */
    public static function idempotencyKey(string $operationKey, int $amountMinor): string
    {
        return InvoiceIssuer::key($operationKey . '/amount-' . $amountMinor);
    }

    private function operationKey(Connection $connection, int $invoiceId, string $factRef, bool $split = false): string
    {
        return InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/payment.create/' . $invoiceId . ($split ? '/split-' : '/fact-') . $factRef);
    }

    /**
     * Whether what is stored under a key another fact can spell (a 0.1.10 ref `<fact>:<order>` and its intent on
     * this invoice) is this capture's. Proof is the event that wrote it, or the capture's Finance payment on the
     * intent: Finance mints fact ids as uuids, so a fact `<uuid>:<order>` of that payment is never another capture.
     * The reference and the intent, when both are there, must agree on the payment.
     */
    private function ownsLegacy(Capture $capture, ?ExternalReference $ref, ?PaymentIntent $intent): bool
    {
        $byEvent = $ref !== null && ($ref->metadata['event_id'] ?? null) === $capture->eventId;
        $finance = $intent !== null && $intent->financePaymentId !== null && $intent->financePaymentId === $capture->financePaymentId;
        $agree = $ref === null || $intent?->paymentId === null || $intent->paymentId === (int) $ref->externalId;
        $refOwn = $ref === null || $byEvent || ($finance && $intent->paymentId === (int) $ref->externalId);
        $intentOwn = $intent === null || $intent->eventId === $capture->eventId || $finance || ($byEvent && $intent->paymentId !== null);

        return $refOwn && $intentOwn && $agree;
    }

    private function foreignRef(OrderSnapshot $order, IssuedInvoice $invoice, Capture $capture, string $ref, string|int|null $paymentId): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT, "A payment of another event may hold ref {$ref}, which 0.1.10 also gave an order of a payment of several orders; nothing is posted to invoice {$invoice->number} until a person decides.",
            SubjectResolver::orderKey($order), array_filter(['invoice_id' => $invoice->id, 'fact_ref' => $capture->factRef, 'legacy_ref' => $ref, 'payment_id' => $paymentId, 'event_id' => $capture->eventId], static fn ($v) => $v !== null));
    }

    /**
     * In the effect or its recovery a throw would leave the operation unknown (or inconclusive) although
     * nothing was sent. An attempt aFina could not end would hold an equal bank payment of the order for a person, so
     * it is marked on the intent and ended by fakturoid:poll.
     */
    private function exportFailed(Connection $connection, Capture $capture, PaymentIntent $intent): void
    {
        try {
            $this->origins?->failed($connection, $capture, $intent);
        } catch (\Throwable) {
            // Known unsent, so the end is retried apart from this payment's outcome (fakturoid:poll).
            try {
                $this->intents->exportUnended($intent);
            } catch (\Throwable) {
            }
        }
    }

    /** @return array{payment_id: int, adopted: bool} */
    private function finish(Connection $connection, Capture $capture, PaymentIntent $intent, int $paymentId, bool $adopted): array
    {
        // Before the reference: a repeat after a crash in between comes back here through the bound intent, never past it.
        $this->origins?->exported($connection, $capture, $intent, $paymentId);
        $this->references->attach(new ReferenceBinding($this->query($connection, $capture->factRef, $capture->split), (string) $paymentId, ['event_id' => $capture->eventId]));

        return ['payment_id' => $paymentId, 'adopted' => $adopted];
    }

    /**
     * @param list<array<string, mixed>>|null $doubt set to the candidates when they cannot be told apart after the window
     */
    private function recover(Connection $connection, FakturoidClient $client, int $invoiceId, int $amount, string $paidOn, OperationContext $context, ?array &$doubt): Recovery
    {
        try {
            $candidates = $this->candidates($connection, $client, $invoiceId, $amount, $paidOn);
        } catch (FakturoidException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        $since = $context->createdAt === null ? null : $context->createdAt->getTimestamp() - 60;
        $created = static fn (array $p): ?int => is_string($p['created_at'] ?? null) && strtotime($p['created_at']) !== false ? strtotime($p['created_at']) : null;
        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);
        $passed = $sent === null || $this->clock->now()->getTimestamp() - $sent->getTimestamp() > $margin;
        $until = $sent === null ? null : $sent->getTimestamp() + $margin;
        $inWindow = array_values(array_filter($candidates, static fn (array $p) => $created($p) !== null
            && ($since === null || $created($p) >= $since) && ($until === null || $created($p) <= $until)));
        // Without created_at, or recorded after our write could have landed: not ours for sure, so never absent either.
        $unknown = array_values(array_filter($candidates, static fn (array $p) => $created($p) === null || ($until !== null && $created($p) > $until)));

        // Our write may still land until the window ends: a lone equal payment before then may be someone else's.
        if (!$passed) {
            return Recovery::inconclusive('the payment may still be in flight');
        }

        if (count($inWindow) === 1 && $unknown === []) {
            return Recovery::found(['id' => (int) $inWindow[0]['id'], 'adopted' => true]);
        }

        if ($inWindow === [] && $unknown === []) {
            return Recovery::absent();
        }

        $doubt = [...$inWindow, ...$unknown];

        return Recovery::inconclusive('IN_DOUBT_AMBIGUOUS: the payment cannot be told apart from another of the same amount and date');
    }

    /**
     * Payments on the invoice of the amount and date that no intent holds, by id.
     *
     * @return list<array<string, mixed>>
     */
    private function candidates(Connection $connection, FakturoidClient $client, int $invoiceId, int $amount, string $paidOn): array
    {
        $invoice = $client->get("invoices/{$invoiceId}.json")->data;
        $currency = is_string($invoice['currency'] ?? null) ? strtoupper($invoice['currency']) : '';
        $bound = $this->intents->boundPayments($connection->id(), $invoiceId);
        $payments = array_values(array_filter((array) ($invoice['payments'] ?? []), static fn ($p) => is_array($p)
            && (int) ($p['id'] ?? 0) > 0 && !in_array((int) $p['id'], $bound, true) && ($p['paid_on'] ?? null) === $paidOn
            && Decimal::minor($p['amount'] ?? null, $currency) === $amount));
        usort($payments, static fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

        return $payments;
    }

    /** @param list<array<string, mixed>> $candidates */
    private function ambiguous(OrderSnapshot $order, IssuedInvoice $invoice, array $candidates): ReviewRequired
    {
        $ids = array_map(static fn (array $p) => (int) $p['id'], array_slice($candidates, 0, 20));

        return new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, count($candidates) . " payments of the same amount and date on Fakturoid invoice {$invoice->number} cannot be told apart from this capture's; none was adopted.",
            SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'payment_ids' => $ids]);
    }
}
