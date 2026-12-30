<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailException;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The job `fakturoid.email` with aFina's ledger: tells aFina that a document was issued, and for an invoice that is to be
 * e-mailed whether it is paid. It never sends: aFina calls FakturoidMailSender with a claim, or mails itself.
 *
 * An invoice is first told as awaiting its payment, so that nobody sends it before Fakturoid was asked.
 */
final class BuyerMailReports
{
    public function __construct(
        private readonly BuyerMailGate $gate,
        private readonly DocumentQueries $documents,
        private readonly OrderReader $orders,
        private readonly FakturoidClients $clients,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    public function active(): bool
    {
        return $this->gate->active();
    }

    /** Whether the package itself (without aFina's ledger) sent, refused or may have sent the e-mail of this operation. */
    public function handledBefore(string $operationKey): bool
    {
        $state = (new OperationQueries())->states([$operationKey])[$operationKey] ?? OperationState::PENDING;

        return $state !== OperationState::PENDING;
    }

    /** @param array<string, mixed> $p the job's payload; one queued before the ledger has neither `backfill` nor `by_person` */
    public function report(Connection $connection, int $id, array $p): JobOutcome
    {
        $mails = $this->gate->mails() ?? throw new \LogicException('This aFina has no ledger of e-mails.');
        $document = $this->documents->findByExternal(DocumentRecorder::PROVIDER, $connection->id(), $connection->environment(), (string) $id);
        $link = $document?->linksOf(DocumentLink::ORDER)[0] ?? null;

        if ($document === null || $link === null) {
            return JobOutcome::succeeded(['skipped' => 'no_document']);
        }

        $age = $this->clock->now()->getTimestamp() - (new \DateTimeImmutable($document->issuedAt ?? $document->createdAt))->getTimestamp();
        $fresh = $age <= EmailJob::MAX_AGE_DAYS * 86400;

        try {
            $order = $this->orders->snapshot($link->id);
        } catch (OrderRefused $e) {
            // The shop's adapter may be back soon; an order that does not exist will not be.
            if ($fresh && $e->errorCode === OrderRefused::ORDER_SOURCE_MISSING) {
                return JobOutcome::deferred('No order source is bound, so the order cannot be read; the email is decided once it can.', EmailJob::OUTAGE_RECHECK_SECONDS);
            }

            return JobOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
        }

        if ($order->source !== $link->source || $order->environment !== $connection->environment()) {
            return JobOutcome::succeeded(['skipped' => 'other_source']);
        }

        $type = (string) ($p['document_type'] ?? '');

        if ($fresh && $type === InvoiceIssuer::FINAL && EmailJob::advancesInReview($this->reviews, $connection->id(), $id)) {
            return JobOutcome::deferred('The payments settled by the final invoice are in review; the email waits until the review is closed.', EmailJob::OUTAGE_RECHECK_SECONDS);
        }

        $invoice = in_array($type, [InvoiceIssuer::INVOICE, InvoiceIssuer::FINAL], true);
        $tell = static fn (bool $awaits, ?bool $paid = null): BuyerMail => $mails->documentIssued($document->id, $order, backfill: ($p['backfill'] ?? false) === true,
            madeByPerson: ($p['by_person'] ?? false) === true, awaitsPayment: $awaits, paid: $paid);

        try {
            $mail = $tell($invoice);

            if ($mail->reason === BuyerMail::NOT_READY && $fresh) {
                return JobOutcome::deferred('The migrations of aFina have not run; the email is decided once they have.', EmailJob::OUTAGE_RECHECK_SECONDS);
            }

            if (!$invoice || $mail->status !== BuyerMail::WAITING || $mail->paid) {
                return self::told($mail);
            }

            return $this->payment($connection, $id, $type, $age, $tell);
        } catch (ErasurePepperException) {
            return $fresh ? JobOutcome::deferred('aFina cannot tell whether the buyer was erased; the email is decided later.', EmailJob::OUTAGE_RECHECK_SECONDS)
                : JobOutcome::permanent('aFina could not tell for days whether the buyer was erased, so no email was decided.');
        } catch (BuyerMailException $e) {
            return JobOutcome::permanent('aFina did not take the document for an email: ' . $e->getMessage());
        }
    }

    /**
     * Tells aFina that a proforma is paid, when Fakturoid says so now. Safe to repeat: the first decision stays, and a
     * paid proforma only closes an e-mail that still waits.
     *
     * @param array<string, mixed> $p the job's payload
     */
    public function proformaPaid(Connection $connection, int $id, array $p): JobOutcome
    {
        $mails = $this->gate->mails() ?? throw new \LogicException('This aFina has no ledger of e-mails.');
        $document = $this->documents->findByExternal(DocumentRecorder::PROVIDER, $connection->id(), $connection->environment(), (string) $id);
        $link = $document?->linksOf(DocumentLink::ORDER)[0] ?? null;

        $fresh = $this->clock->now()->getTimestamp() - (int) ($p['queued_at'] ?? 0) <= EmailJob::MAX_AGE_DAYS * 86400;

        // The payment may be known before the proforma is recorded, as after a crash in between; its e-mail is decided then.
        if (($document === null || $link === null) && $fresh) {
            return JobOutcome::deferred('The proforma is not recorded in aFina yet.', EmailJob::OUTAGE_RECHECK_SECONDS);
        }

        // Only a proforma: for another kind this call could decide an e-mail that the report of the document is to decide.
        if ($document === null || $link === null || $document->kind !== LegalDocument::ADVANCE_INVOICE) {
            return JobOutcome::succeeded(['skipped' => 'no_proforma']);
        }

        $later = static fn (string $why): JobOutcome => $fresh ? JobOutcome::deferred($why, EmailJob::OUTAGE_RECHECK_SECONDS) : JobOutcome::permanent($why);

        try {
            $status = $this->clients->forConnection($connection)->get("invoices/{$id}.json")->data['status'] ?? null;
        } catch (FakturoidException $e) {
            // As the e-mail itself: a connection that is repaired in time still tells, as nothing asks again after this.
            $waits = $e->retryable() || $e instanceof AuthFailed || $e instanceof AccountBlocked || $e instanceof ConnectionInactive || $e instanceof NotConnected;

            return $waits ? $later("Whether the proforma is paid could not be read ({$e->errorCode}).") : JobOutcome::permanent("Whether the proforma is paid could not be read ({$e->errorCode}).");
        }

        if ($status !== 'paid') {
            return JobOutcome::succeeded(['skipped' => 'not_paid']);
        }

        try {
            $order = $this->orders->snapshot($link->id);
        } catch (OrderRefused $e) {
            return $e->errorCode === OrderRefused::ORDER_SOURCE_MISSING ? $later('No order source is bound, so the order cannot be read.')
                : JobOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
        }

        if ($order->source !== $link->source || $order->environment !== $connection->environment()) {
            return JobOutcome::succeeded(['skipped' => 'other_source']);
        }

        try {
            $mail = $mails->documentIssued($document->id, $order, paid: true);
        } catch (ErasurePepperException) {
            return $later('aFina cannot tell whether the buyer was erased; it is told later.');
        } catch (BuyerMailException $e) {
            return JobOutcome::permanent('aFina did not take the proforma: ' . $e->getMessage());
        }

        return $mail->reason === BuyerMail::NOT_READY ? $later('The migrations of aFina have not run.') : self::told($mail);
    }

    /** @param \Closure(bool, ?bool): BuyerMail $tell */
    private function payment(Connection $connection, int $id, string $type, int $age, \Closure $tell): JobOutcome
    {
        $waits = $age < EmailJob::UNPAID_WAIT_SECONDS;

        try {
            $paid = ($this->clients->forConnection($connection)->get("invoices/{$id}.json")->data['status'] ?? null) === 'paid';
        } catch (FakturoidException $e) {
            // aFina stops waiting by itself an hour after the issue.
            return $waits ? JobOutcome::deferred("Whether the invoice is paid could not be read ({$e->errorCode}).", EmailJob::UNPAID_RECHECK_SECONDS)
                : JobOutcome::succeeded(['told' => BuyerMail::WAITING, 'payment' => 'unknown']);
        }

        if (!$paid && $waits && $type === InvoiceIssuer::INVOICE && $this->settings->get($connection, 'invoice.trigger', 'on_payment') === 'on_payment') {
            return JobOutcome::deferred('The payment of the invoice is not in Fakturoid yet; the email waits for it for up to an hour.', EmailJob::UNPAID_RECHECK_SECONDS);
        }

        return self::told($tell(false, $paid));
    }

    private static function told(BuyerMail $mail): JobOutcome
    {
        return JobOutcome::succeeded(array_filter(['told' => $mail->status, 'reason' => $mail->reason, 'code' => $mail->errorCode], static fn ($v) => $v !== null));
    }
}
