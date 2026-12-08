<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Documents\LegalOriginal;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Support\Facades\DB;

/** A job runtime at attempt `$attempt`. */
function fakturoidRuntime(int $attempt): JobRuntime
{
    return new class ($attempt) implements JobRuntime {
        public function __construct(private readonly int $attempt)
        {
        }

        public function jobId(): JobId
        {
            return new JobId(1);
        }

        public function attempt(): int
        {
            return $this->attempt;
        }

        public function cancellationRequested(): bool
        {
            return false;
        }

        public function heartbeat(): bool
        {
            return true;
        }

        public function progress(string $message, ?int $percent = null): bool
        {
            return true;
        }
    };
}

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = ['invoice' => ['taxable_date' => 'issue_date']], string $slug = FakeFakturoid::ACCOUNT): void {
        $this->s = fakturoidExport($this->fake, $package, $slug);
    };
    ($this->setUp)();
    $this->issue = fn (array $order = []) => $this->s['exporter']->export($this->s['connection'], $this->s['orders']->put(fakturoidOrder($order + ['total' => 12100])),
        $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $this->job = fn () => DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->first();
    $this->request = function (): JobRequest {
        $row = ($this->job)();

        return new JobRequest(DocumentRecorder::JOB, 1, json_decode($row->payload, true), new \Elcreator\aFina\Jobs\ExecutionContext('afinafakturoid', $this->s['connection']->id(), 'live'),
            '', '', new \Elcreator\aFina\Jobs\RetryPolicy(DocumentRecorder::JOB_ATTEMPTS, DocumentRecorder::JOB_DELAY_SECONDS, 3600));
    };
});

it('leaves a PDF Fakturoid is still rendering to the job, which stores it once', function () {
    $this->fake->inject(Fault::pdfNotReady(), 'GET', 'accounts/*/invoices/*/download.pdf', 4);

    $receipt = ($this->issue)();
    $job = ($this->job)();
    $first = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(1));
    $again = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(2));
    $document = $this->s['queries']->find($receipt['document_id']);

    expect($receipt['pdf'])->toBe('pending')
        ->and($job->deduplication_key)->toBe('pdf:' . $this->s['connection']->id() . ':' . $receipt['invoice_id'])
        ->and($first)->toEqual(JobOutcome::succeeded(['pdf' => 'stored', 'sha256' => $document->original()->sha256]))
        ->and($again)->toEqual(JobOutcome::succeeded(['pdf' => 'held']))
        ->and($document->files)->toHaveCount(1);
});

it('raises PDF_NOT_READY on the job\'s last attempt without a PDF, and retries before', function () {
    $this->fake->inject(Fault::pdfNotReady(), 'GET', 'accounts/*/invoices/*/download.pdf', 12);
    ($this->issue)();

    $early = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(1));
    $last = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(DocumentRecorder::JOB_ATTEMPTS));
    $review = $this->s['reviews']->findOpen($this->s['connection']->id(), 'PDF_NOT_READY', 'order:shop:1001');

    expect($early)->toEqual(JobOutcome::retry('Fakturoid is still rendering the PDF.'))
        ->and($last)->toEqual(JobOutcome::permanent('The PDF is still not rendered.'))
        ->and($review)->not->toBeNull();
});

it('keeps the PDF recoverable when the first download fails: the job is queued before the order points to the document', function () {
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/invoices/*/download.pdf', 20);

    $receipt = ($this->issue)();
    $queued = ($this->job)();
    // The job row is lost too: a redelivery that finds the document without a file queues it again.
    DB::table('afina_jobs')->delete();
    $again = ($this->issue)();
    $requeued = ($this->job)();
    $this->fake->clearFaults();
    $stored = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(1));
    $held = ($this->issue)();

    expect($receipt['pdf'])->toBe('pending')
        ->and($queued)->not->toBeNull()
        ->and($this->s['orderRefs']->documentId($this->s['connection'], fakturoidOrder()))->toBe($receipt['document_id'])
        ->and($again['pdf'])->toBe('pending')
        ->and($requeued)->not->toBeNull()
        ->and($stored->result['pdf'] ?? null)->toBe('stored')
        ->and($this->s['queries']->find($receipt['document_id'])->files)->toHaveCount(1)
        ->and($held)->not->toHaveKey('pdf');
});

it('raises PDF_NOT_READY from the job when every download of a new invoice fails', function () {
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/invoices/*/download.pdf', 50);

    $receipt = ($this->issue)();
    $last = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(DocumentRecorder::JOB_ATTEMPTS));

    expect($receipt['pdf'])->toBe('pending')
        ->and($last->kind)->toBe(JobOutcome::PERMANENT)
        ->and($this->s['reviews']->findOpen($this->s['connection']->id(), 'PDF_NOT_READY', 'order:shop:1001'))->not->toBeNull();
});

it('reads the PDF before the document is recorded, so payments the record wakes find it stored', function () {
    $seen = [];
    $this->fake->route('GET', '/accounts/{slug}/invoices/{id}/download.pdf', function ($request) use (&$seen) {
        // A recorded document wakes the parked payments of the order: none may exist yet.
        $seen[] = $this->s['queries']->findByExternal(DocumentRecorder::PROVIDER, $this->s['connection']->id(), 'live', (string) $request->params['id']);

        return new \Elcreator\aFinaFakturoid\Testing\FakeResponse(200, "%PDF-1.4\n% early\n%%EOF\n", ['Content-Type' => 'application/pdf']);
    });

    $receipt = ($this->issue)();

    expect($seen)->toBe([null])
        ->and($receipt['pdf'])->toBe('stored')
        ->and($this->s['queries']->find($receipt['document_id'])->files)->toHaveCount(1)
        ->and(($this->job)())->toBeNull();
});

it('holds a payment while the PDF is pending, and the job that stores it wakes the payment, which is then posted', function () {
    $this->fake->inject(Fault::pdfNotReady(), 'GET', 'accounts/*/invoices/*/download.pdf', 4);
    $receipt = ($this->issue)();
    $deliver = fn () => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['factId' => 'fact-1']));
    $subject = DocumentRecorder::pdfSubject($this->s['connection']->id(), $receipt['invoice_id']);

    $parked = $deliver();
    $paymentsWhileParked = count($this->fake->records('invoices')[0]['payments'] ?? []);
    DB::enableQueryLog();
    $stored = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(1));
    $woke = collect(DB::getQueryLog())->contains(fn (array $q) => in_array(\Elcreator\aFina\Delivery\Subject::of($subject)->key(), $q['bindings'], true));
    DB::disableQueryLog();
    $posted = $deliver();

    expect($receipt['pdf'])->toBe('pending')
        ->and([$parked->kind, $parked->code])->toBe([\Elcreator\aFina\Delivery\DeliveryOutcome::PARKED, 'AWAITING_PDF'])
        ->and(array_map(fn ($w) => $w->toArray(), $parked->wakeOn))->toBe([$subject])
        ->and($paymentsWhileParked)->toBe(0)
        ->and($stored->result['pdf'] ?? null)->toBe('stored')
        ->and($woke)->toBeTrue()
        ->and($posted->kind)->toBe(\Elcreator\aFina\Delivery\DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->records('invoices')[0]['payments'])->toHaveCount(1);
});

it('posts a held payment once the job gives up on the PDF, and keeps the review open', function () {
    $this->fake->inject(Fault::pdfNotReady(), 'GET', 'accounts/*/invoices/*/download.pdf', 50);
    $receipt = ($this->issue)();
    $deliver = fn () => $this->s['delivery']->payment($this->s['connection']->id(), fakturoidCaptured(['factId' => 'fact-1']));

    $parked = $deliver();
    $last = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(DocumentRecorder::JOB_ATTEMPTS));
    $posted = $deliver();
    $jobs = DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->count();

    expect($parked->code)->toBe('AWAITING_PDF')
        ->and($last->kind)->toBe(JobOutcome::PERMANENT)
        ->and($posted->kind)->toBe(\Elcreator\aFina\Delivery\DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->records('invoices')[0]['payments'])->toHaveCount(1)
        ->and($this->s['reviews']->findOpen($this->s['connection']->id(), 'PDF_NOT_READY', 'order:shop:1001'))->not->toBeNull()
        ->and($this->s['queries']->find($receipt['document_id'])->files)->toBe([])
        ->and($jobs)->toBe(1);
});

it('records an adopted or reissued invoice once and does not fetch the PDF again', function () {
    $first = ($this->issue)();
    $second = ($this->issue)();

    expect($second['document_id'])->toBe($first['document_id'])
        ->and($second)->not->toHaveKey('pdf')
        ->and(DB::table('afina_documents')->count())->toBe(1)
        ->and($this->fake->calls('GET', 'accounts/demo-shop/invoices/*/download.pdf'))->toHaveCount(1);
});

it('keeps an SK company invoice PDF as a visual rendering and a private buyer\'s as the original', function () {
    $company = fakturoidCustomer(['company' => 'Example Trade s.r.o.', 'companyId' => '31415920', 'taxId' => '2022123400', 'vatId' => 'SK2022123400', 'email' => 'buy@example.test']);

    expect(LegalOriginal::role('SK', fakturoidOrder(['customer' => $company])))->toBe(DocumentFile::VISUAL)
        ->and(LegalOriginal::role('SK', fakturoidOrder()))->toBe(DocumentFile::ORIGINAL)
        ->and(LegalOriginal::role('CZ', fakturoidOrder(['customer' => $company])))->toBe(DocumentFile::ORIGINAL);

    // A site with only the SK connection.
    fakturoidBoot();
    ($this->setUp)([], FakeFakturoid::SK_ACCOUNT);
    $receipt = $this->s['exporter']->export($this->s['connection'],
        $this->s['orders']->put(fakturoidOrder(['currency' => 'EUR', 'total' => 10000, 'lines' => [fakturoidLine(['currency' => 'EUR', 'pricesIncludeTax' => true])], 'customer' => $company, 'billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Bratislava', 'postcode' => '81101'])])),
        $this->s['client'], InvoiceExporter::ON_PAYMENT, \Elcreator\aFinaFakturoid\Export\Capture::fromEvent(fakturoidCaptured(['currency' => 'EUR', 'amount' => 10000]))[0]);
    $document = $this->s['queries']->find($receipt['document_id']);

    expect($document->jurisdiction)->toBe('SK')
        ->and($document->original())->toBeNull()
        ->and($document->filesOf(DocumentFile::VISUAL))->toHaveCount(1)
        ->and($document->totals->taxBase)->toBeNull();
});

it('records the exchange rate printed on a foreign-currency invoice, dated by its taxable supply', function () {
    ($this->setUp)(['invoice' => ['taxable_date' => 'issue_date'], 'currency' => ['rate_source' => 'fixed', 'fixed' => ['EUR' => '25.10']]]);
    $line = fakturoidLine(['currency' => 'EUR', 'unit' => 1000]);

    $receipt = ($this->issue)(['currency' => 'EUR', 'total' => 1210, 'lines' => [$line]]);
    $totals = $this->s['queries']->find($receipt['document_id'])->totals;

    expect($totals->total->currency)->toBe('EUR')
        ->and($totals->exchangeRate)->toBe(['rate' => '25.10', 'source' => 'fakturoid_invoice', 'date' => '2026-12-08']);
});

it('raises PDF_NOT_READY when the last attempt fails with an error, and retries such an error before', function () {
    $this->fake->inject(Fault::pdfNotReady(), 'GET', 'accounts/*/invoices/*/download.pdf', 4);
    ($this->issue)();
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/invoices/*/download.pdf', 50);

    $early = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(1));
    $last = $this->s['pdfJob']->execute(($this->request)(), fakturoidRuntime(DocumentRecorder::JOB_ATTEMPTS));

    expect($early->kind ?? null)->toBe('retry')
        ->and($last->kind ?? null)->toBe('permanent')
        ->and($this->s['reviews']->findOpen($this->s['connection']->id(), 'PDF_NOT_READY', 'order:shop:1001'))->not->toBeNull();
});
