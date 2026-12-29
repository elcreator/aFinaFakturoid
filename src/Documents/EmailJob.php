<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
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
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The job `fakturoid.email`: asks Fakturoid to email one document to its contact (`POST invoices/{id}/message.json`,
 * the account's own subject and text), queued with the document's record (DocumentRecorder) when EmailPolicy says so.
 *
 * With aFina's ledger of e-mails (BuyerMailGate) it sends nothing: it tells aFina about the document (BuyerMailReports), also
 * when it was queued before the update. Only an e-mail this job began before is still looked up here. The rest is for an
 * older aFina.
 *
 * - One operation per document, and its recovery never answers "absent": an email whose answer was lost is never sent
 *   again. `sent_at` proves it; without that proof it is the review EMAIL_UNCONFIRMED.
 * - Right before the send the document is read: a cancelled one, one sent meanwhile and a paid proforma are skipped.
 * - A refusal is final and named (EMAIL_*); an outage, a limit and Fakturoid's daily email quota wait, all of it at
 *   most MAX_AGE_DAYS after the issue (EMAIL_TOO_LATE, EMAIL_QUOTA_EXHAUSTED).
 * - Invoices and payments never wait for it. No message, result or review holds the buyer's address: a refusal is told
 *   by code and HTTP status, never in Fakturoid's words.
 */
final class EmailJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.email';
    public const SCOPE = 'fakturoid.document.email';
    public const ATTEMPTS = 8;
    public const MAX_AGE_DAYS = 3;

    /** Leaves a payment of the order time to be posted first, so the email shows a paid invoice. */
    public const DELAY_SECONDS = 300;
    /** Under `invoice.trigger=on_payment` an invoice still unpaid is read again this often, then emailed as it is. */
    public const UNPAID_RECHECK_SECONDS = 900;
    public const UNPAID_WAIT_SECONDS = 3600;

    public const OUTAGE_RECHECK_SECONDS = 1800;

    public const PLAN_REQUIRED = 'EMAIL_PLAN_REQUIRED';
    public const DELIVERY_DISABLED = 'EMAIL_DELIVERY_DISABLED';
    public const QUOTA_EXHAUSTED = 'EMAIL_QUOTA_EXHAUSTED';
    public const NO_ADDRESS = 'EMAIL_NO_ADDRESS';
    public const SHARED_CONTACT = 'EMAIL_SHARED_CONTACT';
    public const REFUSED = 'EMAIL_REFUSED';
    public const TOO_LATE = 'EMAIL_TOO_LATE';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly OperationRunner $runner,
        private readonly EmailPolicy $policy,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?BuyerMailReports $reports = null,
    ) {
    }

    /**
     * The same job, queued when a proforma may have been paid: it asks Fakturoid and tells aFina, which closes an e-mail
     * that still waits. `$trigger` keeps apart the causes, so that a part payment does not use up the job of the whole.
     */
    public static function paidRequest(Connection $connection, int $documentId, string $trigger, \DateTimeInterface $now): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'invoice_id' => $documentId, 'paid_check' => true, 'queued_at' => $now->getTimestamp()],
            new ExecutionContext('afinafakturoid', $connection->id(), $connection->environment()), 'email-paid:' . $connection->id() . ':' . $documentId . ':' . $trigger,
            $now->format(\DATE_ATOM), new RetryPolicy(self::ATTEMPTS, 60, 3600));
    }

    /** @param array{backfill?: bool, by_person?: bool} $facts for aFina's ledger: what is known only at the issue */
    public static function request(Connection $connection, int $documentId, string $number, string $type, string $subjectKey, \DateTimeInterface $issuedAt, \DateTimeInterface $now, array $facts = []): JobRequest
    {
        return new JobRequest(self::TYPE, 1,
            ['connection_id' => $connection->id(), 'invoice_id' => $documentId, 'number' => $number, 'document_type' => $type, 'subject_key' => $subjectKey, 'issued_at' => $issuedAt->getTimestamp()] + $facts,
            new ExecutionContext('afinafakturoid', $connection->id(), $connection->environment()), 'email:' . $connection->id() . ':' . $documentId,
            \DateTimeImmutable::createFromInterface($now)->modify('+' . self::DELAY_SECONDS . ' seconds')->format(\DATE_ATOM), new RetryPolicy(self::ATTEMPTS, 60, 3600));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $p = $request->payload;
        $id = (int) ($p['invoice_id'] ?? 0);

        if (!(bool) $this->settings->get(null, 'enabled', true)) {
            // aFina may send meanwhile or later, and nothing asks again whether the proforma is paid.
            if (($p['paid_check'] ?? false) === true && $this->clock->now()->getTimestamp() - (int) ($p['queued_at'] ?? 0) <= self::MAX_AGE_DAYS * 86400) {
                return JobOutcome::deferred('The package is off; whether the proforma is paid is read once it is on.', self::OUTAGE_RECHECK_SECONDS);
            }

            return JobOutcome::succeeded(['skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($p['connection_id'] ?? ''));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the document is gone.');
        }

        if ($id <= 0) {
            return JobOutcome::permanent('The job names no document.');
        }

        if (($p['paid_check'] ?? false) === true) {
            return $this->reports?->active() ? $this->reports->proformaPaid($connection, $id, $p) : JobOutcome::succeeded(['skipped' => 'no_ledger']);
        }

        $key = InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/document.email/' . $id);
        $ledger = $this->reports?->active() ?? false;

        if ($ledger && !$this->reports->handledBefore($key)) {
            return $this->reports->report($connection, $id, $p);
        }

        /** @var JobOutcome|null $stop what this run ended with before anything was sent */
        $stop = null;
        $unproven = false;
        $result = $this->runner->run(
            new OperationRequest(
                idempotencyKey: $key,
                class: OperationClass::NORMAL_WRITE,
                body: ['document_id' => $id],
                scope: self::SCOPE,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'invoice:' . $id,
                recovery: RecoveryStrategy::QUERY,
            ),
            function () use ($connection, $id, $p, $ledger, &$stop): array {
                if ($ledger) {
                    // Not sent before after all: the next run asks aFina.
                    throw self::later($stop, JobOutcome::deferred('aFina decides about the email.', 60));
                }

                return $this->send($connection, $id, (string) ($p['document_type'] ?? ''), (int) ($p['issued_at'] ?? 0), $stop);
            },
            function (OperationContext $context) use ($connection, $id, &$unproven): Recovery {
                try {
                    $document = (array) $this->clients->forConnection($connection)->get("invoices/{$id}.json")->data;
                } catch (FakturoidException $e) {
                    return Recovery::inconclusive($e->errorCode);
                }

                if (self::sent($document)) {
                    return Recovery::found(['emailed' => $id, 'confirmed_by' => 'sent_at']);
                }

                $sentAt = $context->lastDispatchedAt ?? $context->createdAt;
                $unproven = $sentAt === null || $this->clock->now()->getTimestamp() - $sentAt->getTimestamp() > self::window($this->settings, $connection);

                return Recovery::inconclusive('sent_at does not say whether the email was sent');
            },
        );

        if ($result->succeeded()) {
            return JobOutcome::succeeded((array) $result->result);
        }

        if ($result->state === OperationState::UNKNOWN) {
            return $unproven || $runtime->attempt() >= $request->retryPolicy->maxAttempts
                ? $this->unconfirmed($connection, $id, $p)
                : JobOutcome::retry('Whether Fakturoid sent the email is not known; the document is read again, nothing is sent again.', self::window($this->settings, $connection) + 1);
        }

        if ($result->state === OperationState::FAILED) {
            // The runner puts the exception's class before the message.
            $known = preg_match('~\b(EMAIL_[A-Z_]+): .*~s', (string) $result->error, $m) === 1;

            return JobOutcome::permanent($known ? $m[0] : self::REFUSED . ': ' . $result->error, Lang::key('remedy_' . strtolower($known ? $m[1] : self::REFUSED)));
        }

        return $stop ?? JobOutcome::deferred('Another worker is sending this email.', 300);
    }

    /**
     * @return array<string, mixed> the operation's result: `emailed`, or `skipped` for good
     * @throws OperationNotSentException with `$stop` set: the email may still be sent later
     * @throws OperationRejectedException never sent
     */
    private function send(Connection $connection, int $id, string $type, int $issuedAt, ?JobOutcome &$stop): array
    {
        if (!$this->policy->on($connection, $type)) {
            return ['skipped' => 'off'];
        }

        $age = $this->clock->now()->getTimestamp() - $issuedAt;

        if ($age > self::MAX_AGE_DAYS * 86400) {
            throw self::rejected(self::TOO_LATE, 'The document was issued more than ' . self::MAX_AGE_DAYS . ' days ago.');
        }

        if (Plans::features(AccountSnapshots::plan($connection))['messages'] === false) {
            throw self::rejected(self::PLAN_REQUIRED, 'The Fakturoid plan of the account sends no emails.');
        }

        if ($type === InvoiceIssuer::FINAL && self::advancesInReview($this->reviews, $connection->id(), $id)) {
            throw self::later($stop, JobOutcome::deferred('The payments settled by the final invoice are in review; the email waits until the review is closed.', self::OUTAGE_RECHECK_SECONDS));
        }

        $posting = false;

        try {
            $client = $this->clients->forConnection($connection);
            $document = (array) $client->get("invoices/{$id}.json")->data;
            $paid = ($document['status'] ?? null) === 'paid';
            $skip = match (true) {
                ($document['cancelled_at'] ?? null) !== null, ($document['status'] ?? null) === 'cancelled' => 'cancelled',
                self::sent($document) => 'already_sent',
                $type === InvoiceIssuer::PROFORMA && $paid => 'paid',
                default => null,
            };

            if ($skip !== null) {
                return ['skipped' => $skip];
            }

            if ($type === InvoiceIssuer::INVOICE && !$paid && $age < self::UNPAID_WAIT_SECONDS && $this->settings->get($connection, 'invoice.trigger', 'on_payment') === 'on_payment') {
                throw self::later($stop, JobOutcome::deferred('The payment of the invoice is not in Fakturoid yet; the email waits for it for up to an hour.', self::UNPAID_RECHECK_SECONDS));
            }

            $this->requireAddress($connection, $client, (int) ($document['subject_id'] ?? 0));
            $posting = true;
            $client->post("invoices/{$id}/message.json", ['replace_with_defaults' => true]);

            return ['emailed' => $id];
        } catch (FakturoidException $e) {
            // Fakturoid's own text may repeat the buyer's address, and the operation and the job keep the message.
            $code = $e->errorCode . ($e->httpStatus === null ? '' : ", HTTP {$e->httpStatus}");

            if ($posting && ($e instanceof InDoubt || ($e instanceof Transient && $e->sent))) {
                throw new InDoubt("Whether Fakturoid sent the email is not known ({$code}).", $e->httpStatus);
            }

            if ($e instanceof PolicyRefused && $e->policy === 'quota_exhausted') {
                throw $this->nextDay($connection, $age, $stop);
            }

            throw match (true) {
                $e instanceof RateLimited => self::later($stop, JobOutcome::deferred($e->getMessage(), min(86400, max(1, $e->retryAfterSeconds)))),
                $e instanceof AuthFailed, $e instanceof AccountBlocked, $e instanceof ConnectionInactive, $e instanceof NotConnected
                    => self::later($stop, JobOutcome::deferred($e->errorCode . ': the email waits for the connection.', 3600)),
                // An InDoubt here is a read's: nothing was sent.
                $e instanceof Transient, $e instanceof InDoubt => self::later($stop, JobOutcome::deferred("Fakturoid could not be asked ({$code}); the email is tried again.", self::OUTAGE_RECHECK_SECONDS)),
                $e instanceof PolicyRefused && $e->policy === 'upgrade_required' => self::rejected(self::PLAN_REQUIRED, 'The Fakturoid plan of the account sends no emails (HTTP 403).'),
                $e instanceof PolicyRefused && $e->policy === 'email_delivery_disabled' => self::rejected(self::DELIVERY_DISABLED, 'Sending emails is disabled for the Fakturoid account (HTTP 403).'),
                default => self::rejected(self::REFUSED, "Fakturoid refused to email the document ({$code})."),
            };
        }
    }

    /** Whether the review about the payments a final invoice settles is open. */
    public static function advancesInReview(ReviewQueue $reviews, string $connectionId, int $id): bool
    {
        foreach ($reviews->open($connectionId, FinalInvoices::ADVANCES_MISMATCH, 500) as $item) {
            if ((int) ($item->details['final_invoice_id'] ?? 0) === $id) {
                return true;
            }
        }

        return false;
    }

    /** The default recipient is the document's contact: it must have an address, and be the buyer. */
    private function requireAddress(Connection $connection, FakturoidClient $client, int $subjectId): void
    {
        $shared = $this->settings->get($connection, 'subjects.catch_all_subject_id');

        if (is_numeric($shared) && (int) $shared === $subjectId) {
            throw self::rejected(self::SHARED_CONTACT, 'The document is issued to the contact all private buyers share.');
        }

        $email = $client->get("subjects/{$subjectId}.json")->data['email'] ?? null;

        if (!is_string($email) || trim($email) === '') {
            throw self::rejected(self::NO_ADDRESS, "The Fakturoid contact {$subjectId} has no email address.");
        }
    }

    /** Fakturoid's daily email quota: soon after the next midnight in its time zone, while the document is new enough. */
    private function nextDay(Connection $connection, int $age, ?JobOutcome &$stop): \Exception
    {
        $now = $this->clock->now();
        $wait = $now->setTimezone($this->settings->timeZone($connection))->modify('tomorrow 00:10')->getTimestamp() - $now->getTimestamp();

        return $age + $wait > self::MAX_AGE_DAYS * 86400
            ? self::rejected(self::QUOTA_EXHAUSTED, 'The daily email quota of the Fakturoid account was used up on every try.')
            : self::later($stop, JobOutcome::deferred(self::QUOTA_EXHAUSTED . ': the daily email quota of the Fakturoid account is used up; the email is tried again the next day.', max(1, $wait)));
    }

    /** @param array<string, mixed> $p the job's payload */
    private function unconfirmed(Connection $connection, int $id, array $p): JobOutcome
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::EMAIL_UNCONFIRMED, (string) ($p['subject_key'] ?? '') ?: "invoice:{$id}",
            ['invoice_id' => $id, 'number' => (string) ($p['number'] ?? ''), 'document_type' => (string) ($p['document_type'] ?? '')]);

        return JobOutcome::succeeded(['review' => ReviewRequired::EMAIL_UNCONFIRMED, 'review_id' => $item->id]);
    }

    /** Seconds after a send in which its effect may still show (as for a lost create, spec §18.2). */
    public static function window(Settings $settings, Connection $connection): int
    {
        return (int) $settings->get($connection, 'http.timeout', 30) + (int) $settings->get($connection, 'operations.absent_margin_seconds', 120);
    }

    private static function later(?JobOutcome &$stop, JobOutcome $outcome): OperationNotSentException
    {
        $stop = $outcome;

        return new OperationNotSentException($outcome->error);
    }

    private static function rejected(string $code, string $message): OperationRejectedException
    {
        return new OperationRejectedException($code . ': ' . $message);
    }

    /** @param array<string, mixed> $document */
    private static function sent(array $document): bool
    {
        return ($document['sent_at'] ?? null) !== null;
    }
}
