<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;

/**
 * The job `fakturoid.email_proof`: looks once whether Fakturoid's `sent_at` proves an e-mail whose end aFina does not know, and
 * reports it with its claim. It never sends; without proof the question stays in aFina's Reviews. Asks Fakturoid nothing
 * when the end is known.
 */
final class EmailProofJob implements JobHandlerInterface
{
    public const TYPE = 'fakturoid.email_proof';
    public const ATTEMPTS = 6;

    public function __construct(private readonly ConnectionRepository $connections, private readonly FakturoidClients $clients, private readonly BuyerMailGate $gate)
    {
    }

    /** @param ?string $sentAt the document's `sent_at` before the send: only another one proves it */
    public static function request(Connection $connection, int $documentId, MailClaim $claim, ?string $sentAt, \DateTimeInterface $now, int $delay): JobRequest
    {
        return new JobRequest(self::TYPE, 1,
            ['connection_id' => $connection->id(), 'invoice_id' => $documentId, 'mail_id' => $claim->id, 'claim' => $claim->token, 'sent_before' => $sentAt],
            new ExecutionContext('afinafakturoid', $connection->id(), $connection->environment()), 'email-proof:' . $claim->token,
            \DateTimeImmutable::createFromInterface($now)->modify("+{$delay} seconds")->format(\DATE_ATOM), new RetryPolicy(self::ATTEMPTS, 60, 3600));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $p = $request->payload;
        $mails = $this->gate->mails();
        $mail = $mails?->find((string) ($p['mail_id'] ?? ''));

        if ($mails === null || $mail === null || !in_array($mail->status, [BuyerMail::SENDING, BuyerMail::UNCONFIRMED], true)) {
            return JobOutcome::succeeded(['skipped' => 'settled']);
        }

        try {
            $connection = $this->connections->get((string) ($p['connection_id'] ?? ''));
            $sentAt = $this->clients->forConnection($connection)->get('invoices/' . (int) ($p['invoice_id'] ?? 0) . '.json')->data['sent_at'] ?? null;
        } catch (ConnectionException) {
            return JobOutcome::permanent('The Fakturoid connection of the document is gone.');
        } catch (FakturoidException $e) {
            return $e->retryable() ? JobOutcome::retry("The document could not be read ({$e->errorCode}).") : JobOutcome::permanent("The document could not be read ({$e->errorCode}).");
        }

        if ($sentAt === null || $sentAt === ($p['sent_before'] ?? null)) {
            return JobOutcome::succeeded(['proof' => 'none']);
        }

        // A claim that is not the last one changes nothing.
        $mails->sent($mail->id, (string) ($p['claim'] ?? ''));

        return JobOutcome::succeeded(['proof' => 'sent_at']);
    }
}
