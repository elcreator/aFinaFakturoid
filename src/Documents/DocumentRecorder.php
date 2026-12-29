<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\BuyerMail\BuyerMail;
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
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Http\Pdf;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Records an issued invoice or proforma in aFina's legal documents (K44, spec §15) and stores its PDF there. A proforma
 * (reference role `proforma`) is an `advance_invoice` in its own series `proforma:<number format>`, without a date of
 * supply, with its variable symbol as the identifier `payment_reference`.
 *
 * - The content is built only from what Fakturoid answered when it issued or adopted the invoice (IssuedInvoice),
 *   never from a rebuilt payload: once issued, K44 refuses other content. A document recorded before is only
 *   amended.
 * - Issuer `fakturoid:<account slug>` (the account snapshot keeps no company ids), jurisdiction the account's
 *   country, series the number format, legal dates as Fakturoid wrote them in `fakturoid.timezone`, totals as
 *   Fakturoid computed them; no recipient (the buyer lives in Fakturoid).
 * - A correction (reference role `correction`, FK09) is a `credit_note` in the series `correction:<number format>`, with
 *   its amounts unsigned (K44 tells a credit note by its kind) and a `corrects` link to the invoice's document.
 * - K44 has no payment dimension and no due date yet: a payment is a link of the document.
 * - The PDF is read once before the document is recorded (recording wakes the order's parked payments), then the
 *   document, the PDF or else the job `fakturoid.pdf`, and the order's reference are committed in one transaction:
 *   a document without its PDF always has a job that fetches it or raises the review PDF_NOT_READY on its last
 *   attempt, and a woken payment finds the invoice as issued. Its role comes from LegalOriginal. A redelivery that
 *   finds no file queues the job again.
 * - A document issued with its email setting on (IssuedInvoice::$emailDue) queues the job `fakturoid.email` in the same
 *   transaction, only when it is recorded for the first time. With aFina's ledger of e-mails the job is queued for every
 *   kind that can be e-mailed, whatever the settings, as aFina keeps the decision not to send too.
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
        private readonly ?ReviewQueue $reviews = null,
        private readonly ?BuyerMailGate $mails = null,
        private readonly ?EmailPolicy $emails = null,
    ) {
    }

    /** The subject a payment waiting for the invoice's PDF parks on; the job wakes it when it ends. */
    public static function pdfSubject(string $connectionId, int $invoiceId): array
    {
        return ['source' => 'afinafakturoid', 'entity_type' => 'fakturoid_pdf', 'entity_id' => $connectionId . '.' . $invoiceId];
    }

    public static function wakePdf(string $connectionId, int $invoiceId): void
    {
        Parking::wakeKey(DB::connection(), Subject::of(self::pdfSubject($connectionId, $invoiceId))->key(), Carbon::now());
    }

    /**
     * Whether the invoice's original PDF is still to come: no file, and the job has not given up (the review
     * PDF_NOT_READY was never raised for the order). Payments wait meanwhile, so the PDF kept is the invoice as issued.
     */
    public function pdfPending(Connection $connection, OrderSnapshot $order, string $documentId, string $reference = OrderReferences::ROLE_INVOICE): bool
    {
        $document = $this->queries->find($documentId);

        return $document !== null && $document->files === [] && !$this->gaveUp($connection, $order, $reference);
    }

    /** Whether K44 still holds the document. */
    public function exists(string $documentId): bool
    {
        return $this->queries->find($documentId) !== null;
    }

    /** The role of the document's PDF in K44 for the buyer of the order (LegalOriginal), to be stored before the send. */
    public static function roleFor(Connection $connection, OrderSnapshot $order): string
    {
        return LegalOriginal::role(self::country($connection), $order);
    }

    private function gaveUp(Connection $connection, OrderSnapshot $order, string $role): bool
    {
        return $this->reviews?->exists($connection->id(), ReviewRequired::PDF_NOT_READY, self::subjectKey($order, $role)) ?? false;
    }

    /**
     * The review subject of a document's PDF: the order's for its invoice, its own for the proforma, so a proforma PDF
     * that never came does not end the invoice's wait for its own.
     */
    public static function subjectKey(OrderSnapshot $order, string $role): string
    {
        if ($role === OrderReferences::ROLE_INVOICE) {
            return SubjectResolver::orderKey($order);
        }

        $key = "order:{$order->source}:{$order->localId}:{$role}";

        return strlen($key) <= 128 ? $key : substr($key, 0, 128 - 35) . '/h-' . substr(hash('sha256', $key), 0, 32);
    }

    /**
     * @param string|null $role the PDF's role stored for the buyer the document was issued to; null: the order's now
     * @param list<DocumentLink> $links more links of a new document (a correction's `corrects`)
     * @return array{document_id: string, pdf: string} `pdf`: stored, held (a file was there) or pending (the job)
     * @throws ReviewRequired DOCUMENT_CHANGED_AFTER_ISSUE
     */
    public function record(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, FakturoidClient $client, string $reference = OrderReferences::ROLE_INVOICE, ?string $role = null,
        array $links = [], bool $final = false): array
    {
        $document = $this->queries->findByExternal(self::PROVIDER, $connection->id(), $connection->environment(), (string) $invoice->id);
        $role ??= LegalOriginal::role(self::country($connection), $order);
        $subjectKey = self::subjectKey($order, $reference);

        if ($document === null) {
            return $this->create($connection, $order, $invoice, $client, $role, $subjectKey, $reference, $links, $final);
        }

        if ($document->files === []) {
            // Recorded before (payments may be on it now): only the job fetches its PDF.
            $this->enqueue($connection, $document->id, $invoice, $role, $subjectKey);
        }

        $this->references->attachDocument($connection, $order, $reference, $invoice, $document->id);

        return ['document_id' => $document->id, 'pdf' => $document->files !== [] ? 'held' : 'pending'];
    }

    /**
     * Recording the document wakes the order's parked payments, so the PDF is read first, and the document, its PDF
     * (or the job that fetches it) and the order's reference are committed together: a woken payment never finds
     * the invoice without its original or its job.
     *
     * @return array{document_id: string, pdf: string}
     */
    private function create(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, FakturoidClient $client, string $role, string $subjectKey, string $reference, array $links = [], bool $final = false): array
    {
        try {
            $pdf = $client->download("invoices/{$invoice->id}/download.pdf");
        } catch (FakturoidException) {
            $pdf = null; // the job fetches it
        }

        return DB::connection()->transaction(function () use ($connection, $order, $invoice, $role, $subjectKey, $pdf, $reference, $links, $final): array {
            try {
                $document = $this->registry->record($this->change($connection, $order, $invoice, $reference, $links))->document;
            } catch (DocumentConflictException $e) {
                throw self::changed($order, $invoice, $e);
            }

            if ($pdf instanceof Pdf) {
                $this->store($document->id, $pdf, $role, $invoice->number, $subjectKey, $invoice->id);
            } else {
                $this->enqueue($connection, $document->id, $invoice, $role, $subjectKey);
            }

            $this->references->attachDocument($connection, $order, $reference, $invoice, $document->id);

            if ($this->mails?->active() ?? false) {
                if ($invoice->mailOrigin() !== IssuedInvoice::UNMAILED && !str_starts_with($reference, OrderReferences::ROLE_TAX_DOCUMENT . ':')) {
                    $this->enqueueEmail($connection, $order, $invoice, $reference, $final,
                        ['backfill' => $this->emails?->history() ?? false, 'by_person' => $invoice->mailOrigin() === IssuedInvoice::FOUND]);
                }
            } elseif ($invoice->emailDue && !$invoice->adopted) {
                $this->enqueueEmail($connection, $order, $invoice, $reference, $final);
            }

            // Before anyone else sees the document; afterwards only DocumentSync replaces the link, in the order of the answers.
            BuyerLinks::keep($this->registry, $document->id, $invoice->publicUrl);

            return ['document_id' => $document->id, 'pdf' => $pdf instanceof Pdf ? 'stored' : 'pending'];
        });
    }

    /**
     * For a document recorded earlier: null when it holds a file, else `pending` with the job queued again (once per
     * connection and invoice while one is active).
     */
    public function ensurePdf(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId, string $reference = OrderReferences::ROLE_INVOICE, ?string $role = null): ?string
    {
        $document = $this->queries->find($documentId);

        // Held, or the job gave up: queuing it again would hold the payments once more.
        if ($document === null || $document->files !== [] || $this->gaveUp($connection, $order, $reference)) {
            return null;
        }

        $this->enqueue($connection, $documentId, $invoice, $role ?? LegalOriginal::role(self::country($connection), $order), self::subjectKey($order, $reference));

        return 'pending';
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
    public function fetch(Connection $connection, string $documentId, IssuedInvoice $invoice, string $role, FakturoidClient $client, string $subjectKey, bool $queue = true): string
    {
        $pdf = $client->download("invoices/{$invoice->id}/download.pdf");

        if (!$pdf instanceof Pdf) {
            if ($queue) {
                $this->enqueue($connection, $documentId, $invoice, $role, $subjectKey);
            }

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

    /**
     * A proforma may have been paid: with an aFina that then drops its waiting e-mail (0.1.94+), a job asks Fakturoid and
     * tells it. Call it in the transaction that records the payment's news, or after the payment was written.
     */
    public function proformaPaid(Connection $connection, int $invoiceId, string $trigger): void
    {
        if (($this->mails?->active() ?? false) && defined(BuyerMail::class . '::PAID_ALREADY')) {
            $this->jobs->enqueue(EmailJob::paidRequest($connection, $invoiceId, $trigger, $this->clock->now()));
        }
    }

    private function enqueueEmail(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $reference, bool $final, array $facts = []): void
    {
        $now = $this->clock->now();
        $created = $invoice->createdAt === null ? false : strtotime($invoice->createdAt);
        $type = match ($reference) {
            OrderReferences::ROLE_PROFORMA => InvoiceIssuer::PROFORMA,
            OrderReferences::ROLE_INVOICE => $final ? InvoiceIssuer::FINAL : InvoiceIssuer::INVOICE,
            default => InvoiceIssuer::CORRECTION,
        };

        $this->jobs->enqueue(EmailJob::request($connection, $invoice->id, $invoice->number, $type, self::subjectKey($order, 'email:' . $invoice->id),
            $created === false ? $now : (new \DateTimeImmutable())->setTimestamp($created), $now, $facts));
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

    /** @param list<DocumentLink> $links */
    private function change(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $reference, array $links = []): DocumentChange
    {
        $proforma = $reference === OrderReferences::ROLE_PROFORMA;
        $correction = $reference === OrderReferences::ROLE_CORRECTION || str_starts_with($reference, OrderReferences::ROLE_CORRECTION . ':');
        $taxDocument = str_starts_with($reference, OrderReferences::ROLE_TAX_DOCUMENT . ':');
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
            kind: $proforma ? LegalDocument::ADVANCE_INVOICE : ($taxDocument ? LegalDocument::TAX_INVOICE : ($correction ? LegalDocument::CREDIT_NOTE : LegalDocument::INVOICE)),
            externalId: (string) $invoice->id,
            connectionId: $connection->id(),
            issuerId: strlen($issuer) <= 64 ? $issuer : 'fakturoid:h-' . substr(hash('sha256', $slug), 0, 32),
            jurisdiction: $country,
            // Proformas are numbered apart from invoices, and K44's legal number is unique per issuer and series only.
            series: $proforma ? 'proforma:' . ($invoice->numberFormatId ?? '') : ($taxDocument ? 'tax_document:' . ($invoice->numberFormatId ?? '')
                : ($correction ? 'correction:' . ($invoice->numberFormatId ?? '') : ($invoice->numberFormatId ?? ''))),
            number: $invoice->number !== '' ? $invoice->number : null,
            format: LegalDocument::PDF,
            dates: new DocumentDates($zone, $invoice->issuedOn, $proforma ? null : $invoice->taxableOn),
            totals: $this->totals($connection, $correction ? $invoice->unsigned() : $invoice, $accountCurrency),
            links: [DocumentLink::order($order->source, $order->localId), ...$links],
            // The payment reference the buyer pays a proforma with; the shop's order email reads it from here.
            identifiers: $proforma && $invoice->variableSymbol !== null ? ['payment_reference' => $invoice->variableSymbol] : [],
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
