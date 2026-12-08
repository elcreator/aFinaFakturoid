<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\Pdf;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Records an issued invoice in aFina's legal documents (K44, spec §15) and stores its PDF there.
 *
 * - The content is built only from what Fakturoid answered when it issued or adopted the invoice (IssuedInvoice),
 *   never from a rebuilt payload: once issued, K44 refuses other content. A document recorded before is only
 *   amended.
 * - Issuer `fakturoid:<account slug>` (the account snapshot keeps no company ids), jurisdiction the account's
 *   country, series the number format, legal dates as Fakturoid wrote them in `fakturoid.timezone`, totals as
 *   Fakturoid computed them; no recipient (the buyer lives in Fakturoid).
 * - K44 has no payment dimension and no due date yet: a payment is a link of the document.
 * - The PDF is fetched once, before any payment is posted, so it is the invoice as issued; its role comes from
 *   LegalOriginal. Fakturoid answers 204 while it renders: after the client's own tries the job `fakturoid.pdf`
 *   takes over with a backoff, and its last attempt raises the review PDF_NOT_READY.
 */
final class DocumentRecorder
{
    public const PROVIDER = 'fakturoid';
    public const JOB = 'fakturoid.pdf';
    public const JOB_ATTEMPTS = 8;
    public const JOB_DELAY_SECONDS = 30;

    public function __construct(
        private readonly DocumentRegistry $registry,
        private readonly DocumentQueries $queries,
        private readonly DocumentFiles $files,
        private readonly TaskQueue $jobs,
        private readonly OrderReferences $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{document_id: string, pdf: string} `pdf`: stored, held (a file was there) or pending (the job)
     * @throws ReviewRequired DOCUMENT_CHANGED_AFTER_ISSUE
     */
    public function record(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, FakturoidClient $client): array
    {
        $document = $this->queries->findByExternal(self::PROVIDER, $connection->id(), $connection->environment(), (string) $invoice->id);
        $created = $document === null;

        if ($document === null) {
            try {
                $document = $this->registry->record($this->change($connection, $order, $invoice))->document;
            } catch (DocumentConflictException $e) {
                throw self::changed($order, $invoice, $e);
            }
        }

        $this->references->attachInvoice($connection, $order, $invoice, $document->id);

        if ($document->files !== []) {
            return ['document_id' => $document->id, 'pdf' => 'held'];
        }

        $role = LegalOriginal::role(self::country($connection), $order);
        $subjectKey = SubjectResolver::orderKey($order);

        // Only right after issue is the PDF fetched inline; a document recorded before (payments may be on it now) waits for the job.
        if (!$created) {
            $this->enqueue($connection, $document->id, $invoice, $role, $subjectKey);

            return ['document_id' => $document->id, 'pdf' => 'pending'];
        }

        return ['document_id' => $document->id, 'pdf' => $this->fetch($connection, $document->id, $invoice, $role, $client, $subjectKey)];
    }

    /** Links a payment (the Finance payment uuid or the provider's reference) to the document. */
    public function linkPayment(string $documentId, string $paymentId): void
    {
        $this->registry->amend($documentId, links: [DocumentLink::payment($paymentId)]);
    }

    /**
     * The PDF: stored now, or left to the job. A conflicting original is a review; nothing is replaced.
     *
     * @return string stored|pending
     */
    public function fetch(Connection $connection, string $documentId, IssuedInvoice $invoice, string $role, FakturoidClient $client, string $subjectKey): string
    {
        $pdf = $client->download("invoices/{$invoice->id}/download.pdf");

        if (!$pdf instanceof Pdf) {
            $this->enqueue($connection, $documentId, $invoice, $role, $subjectKey);

            return 'pending';
        }

        $this->store($documentId, $pdf, $role, $invoice->number, $subjectKey, $invoice->id);

        return 'stored';
    }

    /** Leaves the PDF to the job `fakturoid.pdf`, once per connection and invoice. */
    public function enqueue(Connection $connection, string $documentId, IssuedInvoice $invoice, string $role, string $subjectKey): void
    {
        $this->jobs->enqueue(new JobRequest(
            self::JOB,
            1,
            ['connection_id' => $connection->id(), 'document_id' => $documentId, 'invoice_id' => $invoice->id, 'number' => $invoice->number, 'role' => $role, 'subject_key' => $subjectKey],
            new ExecutionContext('afinafakturoid', $connection->id(), $connection->environment()),
            'pdf:' . $connection->id() . ':' . $invoice->id,
            Carbon::instance($this->clock->now())->addSeconds(self::JOB_DELAY_SECONDS)->toIso8601String(),
            new RetryPolicy(self::JOB_ATTEMPTS, self::JOB_DELAY_SECONDS, 3600),
        ));
    }

    /** Stores the bytes and attaches them; a document that holds another original raises a review instead. */
    public function store(string $documentId, Pdf $pdf, string $role, string $number, string $subjectKey, int $invoiceId): void
    {
        $name = preg_replace('~[^A-Za-z0-9._-]+~', '-', $number !== '' ? $number : (string) $invoiceId) . '.pdf';
        $file = $this->files->put($pdf->bytes, $role, 'application/pdf', $name);

        try {
            $this->registry->attach($documentId, $file);
        } catch (DocumentConflictException) {
            throw new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "The PDF of Fakturoid invoice {$number} differs from the original already kept; nothing was replaced.",
                $subjectKey, ['invoice_id' => $invoiceId, 'document_id' => $documentId, 'sha256' => $pdf->sha256()]);
        }
    }

    private function change(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice): DocumentChange
    {
        $zone = $this->settings->timeZone($connection)->getName();
        $country = self::country($connection);
        $accountCurrency = strtoupper((string) (AccountSnapshots::stored($connection)['currency'] ?? ''));
        $slug = (string) ($connection->config()['account_slug'] ?? $connection->accountKey());
        $issuer = 'fakturoid:' . $slug;
        $issuedAt = $invoice->createdAt !== null && strtotime($invoice->createdAt) !== false
            ? Timestamp::format(new \DateTimeImmutable($invoice->createdAt)) : Timestamp::format($this->clock->now());

        return new DocumentChange(
            provider: self::PROVIDER,
            environment: $connection->environment(),
            kind: LegalDocument::INVOICE,
            externalId: (string) $invoice->id,
            connectionId: $connection->id(),
            issuerId: strlen($issuer) <= 64 ? $issuer : 'fakturoid:h-' . substr(hash('sha256', $slug), 0, 32),
            jurisdiction: $country,
            series: $invoice->numberFormatId ?? '',
            number: $invoice->number !== '' ? $invoice->number : null,
            format: LegalDocument::PDF,
            dates: new DocumentDates($zone, $invoice->issuedOn, $invoice->taxableOn),
            totals: $this->totals($connection, $invoice, $accountCurrency),
            links: [DocumentLink::order($order->source, $order->localId)],
            lifecycle: DocumentStatus::ISSUED,
            issuedAt: $issuedAt,
        );
    }

    private function totals(Connection $connection, IssuedInvoice $invoice, string $accountCurrency): ?DocumentTotals
    {
        if ($invoice->totalMinor === null || $invoice->totalMinor < 0) {
            return null;
        }

        $vatPayer = AccountSnapshots::vatPayer($connection) === true;
        $base = $vatPayer && $invoice->subtotalMinor !== null && $invoice->subtotalMinor >= 0 && $invoice->subtotalMinor <= $invoice->totalMinor ? $invoice->subtotalMinor : null;
        $rate = null;

        // The rate printed on the invoice, dated by its taxable supply (else its issue): a fixed rate has no date of its own.
        if ($accountCurrency !== '' && $invoice->currency !== $accountCurrency && $invoice->exchangeRate !== null && ($invoice->taxableOn ?? $invoice->issuedOn) !== null) {
            $rate = ['rate' => $invoice->exchangeRate, 'source' => 'fakturoid_invoice', 'date' => (string) ($invoice->taxableOn ?? $invoice->issuedOn)];
        }

        return new DocumentTotals(
            new Money($invoice->totalMinor, $invoice->currency),
            $base === null ? null : new Money($base, $invoice->currency),
            $base === null ? null : new Money($invoice->totalMinor - $base, $invoice->currency),
            exchangeRate: $rate,
        );
    }

    private static function country(Connection $connection): ?string
    {
        $country = strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''));

        return preg_match('~^[A-Z]{2}$~', $country) === 1 ? $country : null;
    }

    private static function changed(OrderSnapshot $order, IssuedInvoice $invoice, DocumentConflictException $e): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "K44 already holds Fakturoid invoice {$invoice->number} with other content; nothing was changed.",
            SubjectResolver::orderKey($order), ['invoice_id' => $invoice->id, 'fields' => array_values(array_map('strval', $e->fields ?? []))]);
    }
}
