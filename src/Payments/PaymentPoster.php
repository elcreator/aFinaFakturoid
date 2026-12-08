<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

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
 * invoice's `payments[]`: the same amount and `paid_on`, created after the operation was recorded (less 60 s), and
 * bound to no other intent of the invoice, so two equal captures of one day never adopt the same payment.
 *
 * Fakturoid refuses a payment on a paid invoice (403, A.20): a matching payment there is adopted; none is the
 * review ALREADY_PAID, never forced.
 */
final class PaymentPoster
{
    public const SCOPE = 'fakturoid.payment.write';
    public const ENTITY = 'payment';
    public const LOCAL_TYPE = 'payment_fact';
    public const ROLE = 'payment';

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly PaymentIntents $intents,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{payment_id: int, adopted: bool}
     * @throws FakturoidException
     */
    public function post(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, Capture $capture, FakturoidClient $client): array
    {
        $currency = $invoice->currency !== '' ? $invoice->currency : $order->currency;

        if ($capture->money->currency !== $currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The capture is in {$capture->money->currency} and the Fakturoid invoice {$invoice->number} in {$currency}.");
        }

        $stored = $this->references->find($this->query($connection, $capture->factRef));

        if ($stored !== null) {
            return ['payment_id' => (int) $stored->externalId, 'adopted' => false];
        }

        $paidOn = $capture->paidAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
        $amount = $capture->money->amount_minor;
        $key = InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/payment.create/' . $invoice->id . '/fact-' . $capture->factRef);
        $intent = $this->intents->open($connection, $invoice->id, $amount, $currency, $paidOn, $capture->factRef, $key);

        // The inbound side met the payment first and bound it to this intent.
        if ($intent->paymentId !== null) {
            return $this->finish($connection, $capture, $intent->paymentId, true);
        }

        $body = ['paid_on' => $paidOn, 'amount' => $capture->money->toDecimalString(), 'send_thank_you_email' => (bool) $this->settings->get($connection, 'payments.thank_you_email', false)];
        $request = new OperationRequest(
            idempotencyKey: $key,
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
        $result = $this->runner->run(
            $request,
            function (OperationContext $context) use ($client, $connection, $invoice, $body, $amount, $paidOn, $order, &$refused): array {
                try {
                    return ['id' => (int) ($client->post("invoices/{$invoice->id}/payments.json", $body)->data['id'] ?? 0), 'adopted' => false];
                } catch (PolicyRefused $e) {
                    if ($e->errorCode !== ReviewRequired::ALREADY_PAID) {
                        $refused = $e;

                        throw new OperationNotSentException($e->getMessage());
                    }

                    // Any matching payment, also one recorded before this operation (a person or bank pairing paid it).
                    $match = $this->match($connection, $client, $invoice->id, $amount, $paidOn, null);

                    if ($match !== null) {
                        return ['id' => $match, 'adopted' => true];
                    }

                    $refused = new ReviewRequired(ReviewRequired::ALREADY_PAID, "Fakturoid refused the payment: invoice {$invoice->number} is already paid, and no payment of the same amount and date is on it.",
                        SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'amount_minor' => $amount, 'paid_on' => $paidOn], 403);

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
            },
            fn (OperationContext $context): Recovery => $this->recover($connection, $client, $invoice->id, $amount, $paidOn, $context),
        );

        if ($result->succeeded() && (int) ($result->result['id'] ?? 0) > 0) {
            $id = (int) $result->result['id'];

            if (!$this->intents->bind($intent, $id)) {
                throw new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, "Fakturoid payment {$id} on invoice {$invoice->number} is bound to another capture already; this capture's payment is not known.",
                    SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'payment_id' => $id]);
            }

            return $this->finish($connection, $capture, $id, (bool) ($result->result['adopted'] ?? false));
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            if (!$refused->retryable()) {
                $this->intents->fail($intent);
            }

            throw $refused;
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is posting this payment right now.', null, false);
        }

        throw new InDoubt('Whether Fakturoid recorded the payment is not known yet; it is looked up on the invoice before anything is sent again.');
    }

    /** The reference of a capture's Fakturoid payment (`fakturoid/payment/payment_fact/<fact ref>`). */
    public function query(Connection $connection, string $factRef): ReferenceQuery
    {
        return new ReferenceQuery('fakturoid', self::ENTITY, self::LOCAL_TYPE, substr($factRef, 0, 191), $connection->id(), $connection->environment(), '', self::ROLE);
    }

    /** @return array{payment_id: int, adopted: bool} */
    private function finish(Connection $connection, Capture $capture, int $paymentId, bool $adopted): array
    {
        $this->references->attach(new ReferenceBinding($this->query($connection, $capture->factRef), (string) $paymentId, ['event_id' => $capture->eventId]));

        return ['payment_id' => $paymentId, 'adopted' => $adopted];
    }

    private function recover(Connection $connection, FakturoidClient $client, int $invoiceId, int $amount, string $paidOn, OperationContext $context): Recovery
    {
        try {
            $match = $this->match($connection, $client, $invoiceId, $amount, $paidOn, $context->createdAt);
        } catch (FakturoidException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        if ($match !== null) {
            return Recovery::found(['id' => $match, 'adopted' => true]);
        }

        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        return $sent === null || $this->clock->now()->getTimestamp() - $sent->getTimestamp() > $margin
            ? Recovery::absent()
            : Recovery::inconclusive('the payment may still be in flight');
    }

    /** The first payment on the invoice with the amount and date that no other intent holds, created after `$since` less 60 s. */
    private function match(Connection $connection, FakturoidClient $client, int $invoiceId, int $amount, string $paidOn, ?\DateTimeImmutable $sinceAt): ?int
    {
        $invoice = $client->get("invoices/{$invoiceId}.json")->data;
        $currency = is_string($invoice['currency'] ?? null) ? strtoupper($invoice['currency']) : '';
        $bound = $this->intents->boundPayments($connection->id(), $invoiceId);
        $since = $sinceAt?->getTimestamp();
        $payments = array_values(array_filter((array) ($invoice['payments'] ?? []), 'is_array'));
        usort($payments, static fn (array $a, array $b) => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));

        foreach ($payments as $payment) {
            $id = (int) ($payment['id'] ?? 0);
            $created = is_string($payment['created_at'] ?? null) ? strtotime($payment['created_at']) : false;

            if ($id > 0 && !in_array($id, $bound, true) && ($payment['paid_on'] ?? null) === $paidOn
                && Decimal::minor($payment['amount'] ?? null, $currency) === $amount
                && ($since === null || $created === false || $created >= $since - 60)) {
                return $id;
            }
        }

        return null;
    }
}
