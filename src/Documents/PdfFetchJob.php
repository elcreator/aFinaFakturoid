<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\Pdf;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;

/**
 * The job `fakturoid.pdf`: fetches an invoice PDF that Fakturoid had not rendered yet (204) and stores it in the K44
 * document. Each attempt asks once more (with the client's own short tries); the last attempt without a PDF raises
 * the review PDF_NOT_READY, so a missing original is seen rather than silently lost.
 */
final class PdfFetchJob implements JobHandlerInterface
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly FakturoidClients $clients,
        private readonly DocumentQueries $queries,
        private readonly DocumentRecorder $recorder,
        private readonly ReviewQueue $reviews,
    ) {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $p = $request->payload;

        try {
            $connection = $this->connections->get((string) ($p['connection_id'] ?? ''));
        } catch (ConnectionException) {
            $connection = null;
        }

        $document = $this->queries->find((string) ($p['document_id'] ?? ''));
        $invoiceId = (int) ($p['invoice_id'] ?? 0);
        $number = (string) ($p['number'] ?? '');
        $subjectKey = (string) ($p['subject_key'] ?? '');

        if ($connection === null || $document === null || $invoiceId <= 0) {
            return JobOutcome::permanent('The connection or the K44 document of the PDF is gone.');
        }

        if ($document->files !== []) {
            DocumentRecorder::wakePdf($connection->id(), $invoiceId);

            return JobOutcome::succeeded(['pdf' => 'held']);
        }

        try {
            $pdf = $this->clients->forConnection($connection)->download("invoices/{$invoiceId}/download.pdf");

            if ($pdf instanceof Pdf) {
                $this->recorder->store($document->id, $pdf, (string) ($p['role'] ?? 'original'), $number, $subjectKey, $invoiceId);
                DocumentRecorder::wakePdf($connection->id(), $invoiceId);

                return JobOutcome::succeeded(['pdf' => 'stored', 'sha256' => $pdf->sha256()]);
            }
        } catch (ReviewRequired $e) {
            $this->reviews->settle($e, $connection);
            DocumentRecorder::wakePdf($connection->id(), $invoiceId);

            return JobOutcome::permanent($e->getMessage());
        } catch (FakturoidException $e) {
            return $this->giveUp($request, $runtime) ? $this->notReady($connection, $number, $invoiceId, $document->id, $subjectKey, $runtime, $e->getMessage())
                : JobOutcome::retry($e->getMessage());
        }

        return $this->giveUp($request, $runtime) ? $this->notReady($connection, $number, $invoiceId, $document->id, $subjectKey, $runtime, 'The PDF is still not rendered.')
            : JobOutcome::retry('Fakturoid is still rendering the PDF.');
    }

    private function giveUp(JobRequest $request, JobRuntime $runtime): bool
    {
        return $runtime->attempt() >= $request->retryPolicy->maxAttempts;
    }

    private function notReady(Connection $connection, string $number, int $invoiceId, string $documentId, string $subjectKey, JobRuntime $runtime, string $reason): JobOutcome
    {
        $this->reviews->settle(new ReviewRequired(ReviewRequired::PDF_NOT_READY, "Fakturoid has not served the PDF of invoice {$number} after {$runtime->attempt()} attempts; the K44 document has no file.",
            $subjectKey, ['invoice_id' => $invoiceId, 'document_id' => $documentId]), $connection);
        // Payments cannot wait for ever: once the review is raised they are posted without the PDF.
        DocumentRecorder::wakePdf($connection->id(), $invoiceId);

        return JobOutcome::permanent($reason);
    }
}
