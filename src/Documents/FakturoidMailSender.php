<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\SendsBuyerMail;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Account\Plans;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Makes Fakturoid e-mail a document that aFina handed over (`POST invoices/{id}/message.json`), to the address of the order.
 * aFina claimed the e-mail before and records the end. Only loaded on an aFina with the ledger of e-mails.
 *
 * EmailProofJob is queued with the claim before the request, so that `sent_at` can still prove an e-mail whose answer was
 * lost or whose process ended. The address goes into the request only.
 */
final class FakturoidMailSender implements SendsBuyerMail
{
    public const NO_CONNECTION = 'EMAIL_NO_CONNECTION';
    public const DISABLED = 'EMAIL_PACKAGE_DISABLED';
    public const NO_ANSWER = 'EMAIL_NO_ANSWER';
    public const NOT_SENT = 'EMAIL_NOT_SENT';
    public const CANCELLED = 'EMAIL_DOCUMENT_CANCELLED';
    public const PROFORMA_PAID = 'EMAIL_PROFORMA_PAID';
    public const ADVANCES_IN_REVIEW = 'EMAIL_ADVANCES_IN_REVIEW';
    /** The contact all private buyers share has an address for copies, which would get every buyer's document. */
    public const SHARED_COPY = 'EMAIL_SHARED_CONTACT_COPY';
    /** Fakturoid thanks only by a flag on a payment that is being written. */
    public const THANKS_WITH_PAYMENT = 'EMAIL_THANKS_WITH_PAYMENT_ONLY';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly DocumentQueries $documents,
        private readonly TaskQueue $jobs,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    public function provider(): string
    {
        return DocumentRecorder::PROVIDER;
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        try {
            $connection = $this->connections->get($connectionId);
        } catch (ConnectionException) {
            return self::NO_CONNECTION;
        }

        return $purpose !== BuyerMail::PAYMENT_THANKS && Plans::features(AccountSnapshots::plan($connection))['messages'] === false ? EmailJob::PLAN_REQUIRED : null;
    }

    public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
    {
        $mail = $claim->mail;

        if ($mail->purpose === BuyerMail::PAYMENT_THANKS) {
            // The payment may still be written and claim it then (PaymentThanks); one sent again by a person has no payment to come.
            return MailOutcome::refused(self::THANKS_WITH_PAYMENT, retry: $mail->resendOf === null);
        }

        $posting = false;

        try {
            if (!(bool) $this->settings->get(null, 'enabled', true)) {
                return MailOutcome::refused(self::DISABLED, retry: true);
            }

            if (($problem = $this->problem($mail->order->environment, $mail->connectionId, $mail->purpose)) !== null) {
                return MailOutcome::refused($problem);
            }

            $id = (int) $this->documents->find($mail->occasion)?->externalId;

            if (EmailJob::advancesInReview($this->reviews, $mail->connectionId, $id)) {
                return MailOutcome::refused(self::ADVANCES_IN_REVIEW, retry: true);
            }

            $connection = $this->connections->get($mail->connectionId);
            $client = $this->clients->forConnection($connection);
            $document = (array) $client->get("invoices/{$id}.json")->data;
            $sentAt = is_string($document['sent_at'] ?? null) ? $document['sent_at'] : null;

            if (($document['cancelled_at'] ?? null) !== null || ($document['status'] ?? null) === 'cancelled') {
                return self::notWanted(self::CANCELLED, self::CANCELLED);
            }

            if ($mail->purpose === BuyerMail::PROFORMA && ($document['status'] ?? null) === 'paid') {
                // The constant is read only where aFina has it.
                return self::notWanted(defined(BuyerMail::class . '::PAID_ALREADY') ? BuyerMail::PAID_ALREADY : self::PROFORMA_PAID, self::PROFORMA_PAID);
            }

            // Somebody e-mailed it from Fakturoid. A person who has it sent again knows that.
            if ($sentAt !== null && $mail->resendOf === null) {
                return MailOutcome::sent();
            }

            $contact = (int) ($document['subject_id'] ?? 0);

            // Fakturoid adds the contact's copy address by itself, and no documented field prevents it.
            if ($contact > 0 && $contact === (int) $this->settings->get($connection, 'subjects.catch_all_subject_id')
                && trim((string) (((array) $client->get("subjects/{$contact}.json")->data)['email_copy'] ?? '')) !== '') {
                return MailOutcome::refused(self::SHARED_COPY);
            }

            $this->jobs->enqueue(EmailProofJob::request($connection, $id, $claim, $sentAt, $this->clock->now(), EmailJob::window($this->settings, $connection) + 1));
            $posting = true;
            $client->post("invoices/{$id}/message.json", ['email' => $claim->recipient, 'replace_with_defaults' => true]);

            return MailOutcome::sent();
        } catch (FakturoidException $e) {
            return self::outcome($e, $posting);
        } catch (\Throwable) {
            return $posting ? MailOutcome::unknown(self::NO_ANSWER) : MailOutcome::refused(self::NOT_SENT, retry: true);
        }
    }

    /** Not sent for good: shown as skipped where aFina knows that outcome (0.1.94+), else as failed with `$code`. */
    private static function notWanted(string $reason, string $code): MailOutcome
    {
        return method_exists(MailOutcome::class, 'notWanted') ? MailOutcome::notWanted($reason) : MailOutcome::refused($code);
    }

    private static function outcome(FakturoidException $e, bool $posting): MailOutcome
    {
        if ($posting && ($e instanceof InDoubt || ($e instanceof Transient && $e->sent))) {
            return MailOutcome::unknown(self::NO_ANSWER);
        }

        return match (true) {
            $e instanceof PolicyRefused && $e->policy === 'quota_exhausted' => MailOutcome::refused(EmailJob::QUOTA_EXHAUSTED, retry: true),
            $e instanceof PolicyRefused && $e->policy === 'upgrade_required' => MailOutcome::refused(EmailJob::PLAN_REQUIRED),
            $e instanceof PolicyRefused && $e->policy === 'email_delivery_disabled' => MailOutcome::refused(EmailJob::DELIVERY_DISABLED),
            // An InDoubt here is a read's: nothing was sent.
            $e instanceof RateLimited, $e instanceof AuthFailed, $e instanceof AccountBlocked, $e instanceof ConnectionInactive, $e instanceof NotConnected,
            $e instanceof Transient, $e instanceof InDoubt => MailOutcome::refused($e->errorCode, retry: true),
            default => MailOutcome::refused(EmailJob::REFUSED),
        };
    }
}
