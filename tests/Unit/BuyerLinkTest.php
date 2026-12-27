<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\BuyerLink;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Http\Redactor;
use Elcreator\aFinaFakturoid\Inbound\WebhookVerifier;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['taxable_date' => 'issue_date']]);
    ProformaTrigger::$supportOverride = null;
    $this->connection = $this->s['connection'];
    Container::getInstance()->instance('log', $this->log = fakturoidLogger());
    $this->issue = function (string $order = '1001'): array {
        $snapshot = $this->s['orders']->put(fakturoidOrder(['localId' => $order, 'total' => 12100]));

        return $this->s['exporter']->export($this->connection, $snapshot, $this->s['client'], InvoiceExporter::MANUAL, null, $this->fake->now());
    };
    $this->sync = function (int $invoiceId): void {
        $this->s['inboundQueue']->enqueue($this->connection, $invoiceId);
        fakturoidWork($this->s);
    };
    $this->link = function (string $documentId): ?string {
        $stored = DB::table('afina_documents')->where('uuid', $documentId)->value(BuyerLink::COLUMN);

        return BuyerLink::opened($documentId, $stored);
    };
    $this->linkOf = fn (int $invoiceId): string => $this->fake->record('invoices', $invoiceId)['public_html_url'];
    // Every table but the kernel's encrypted column, plus what was logged.
    $this->everywhere = function (): string {
        $dump = [$this->log->records ?? []];

        foreach (DB::connection()->getSchemaBuilder()->getTables() as $table) {
            $dump[] = DB::table($table['name'])->get()->toArray();
        }

        return (string) json_encode($dump, JSON_UNESCAPED_SLASHES);
    };
});

$old = !method_exists(DocumentRegistry::class, 'setBuyerLink');

it('gives aFina the link of an issued invoice and keeps the address nowhere else', function () {
    $receipt = ($this->issue)();

    expect(($this->link)($receipt['document_id']))->toBe(($this->linkOf)($receipt['invoice_id']))
        ->and(($this->everywhere)())->not->toContain('fake-token-');
})->skip($old, 'This aFina keeps no links of documents.');

it('replaces a link changed in Fakturoid and keeps it when the answer has none', function () {
    $receipt = ($this->issue)();
    $this->fake->merchant()->edit($receipt['invoice_id'], ['public_html_url' => 'https://app.fakturoid.cz/demo/p/other-token/document']);
    ($this->sync)($receipt['invoice_id']);
    $changed = ($this->link)($receipt['document_id']);
    fakturoidTravel($this->fake, 60);
    $this->fake->merchant()->edit($receipt['invoice_id'], ['public_html_url' => null]);
    ($this->sync)($receipt['invoice_id']);

    expect($changed)->toBe('https://app.fakturoid.cz/demo/p/other-token/document')
        ->and(($this->link)($receipt['document_id']))->toBe($changed);
})->skip($old, 'This aFina keeps no links of documents.');

it('leaves a link read by a sync alone when the invoice is asked for again', function () {
    $receipt = ($this->issue)();
    $newer = 'https://app.fakturoid.cz/demo/p/newer-token/document';
    DB::table('afina_documents')->update([BuyerLink::COLUMN => BuyerLink::sealed($receipt['document_id'], $newer)]);
    ($this->issue)();

    expect(($this->link)($receipt['document_id']))->toBe($newer);
})->skip($old, 'This aFina keeps no links of documents.');

it('gives the link of an invoice adopted by its custom_id', function () {
    $first = ($this->issue)();
    $invoice = $this->fake->record('invoices', $first['invoice_id']);
    DB::table('afina_operations')->delete();
    DB::table('afina_external_refs')->where('external_id', (string) $first['invoice_id'])->delete();
    DB::table('afina_documents')->delete();
    $again = ($this->issue)();

    expect($again['invoice_id'])->toBe($invoice['id'])
        ->and(($this->link)($again['document_id']))->toBe($invoice['public_html_url']);
})->skip($old, 'This aFina keeps no links of documents.');

it('issues once although aFina refuses the link, and logs no address', function () {
    Container::getInstance()->forgetInstance(Crypt::class);
    Container::getInstance()->bind(Crypt::class, static fn () => throw new CryptException('aFina has no secret key.'));
    $receipt = ($this->issue)();
    $again = ($this->issue)();

    expect($receipt['pdf'])->toBe('stored')
        ->and($again['invoice_id'])->toBe($receipt['invoice_id'])
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and(($this->link)($receipt['document_id']))->toBeNull()
        ->and(($this->everywhere)())->toContain('was not kept')->not->toContain('fake-token-');

    // The sync transaction goes on: the send is reported and the state saved.
    $this->fake->merchant()->send($receipt['invoice_id']);
    $job = $this->s['inboundQueue']->enqueue($this->connection, $receipt['invoice_id']);
    fakturoidWork($this->s);
    $result = (string) DB::table('afina_jobs')->where('id', $job->value)->value('result');

    expect($this->s['states']->find($this->connection->id(), $receipt['invoice_id'])['sent_at'])->not->toBeNull()
        ->and(json_decode($result, true)['k44'] ?? null)->toBe(['delivery:sent'])
        ->and(($this->link)($receipt['document_id']))->toBeNull();
})->skip($old, 'This aFina keeps no links of documents.');

it('gives the links of the proforma, the documents of its payments and a correction', function () {
    $order = $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $proforma = $this->s['proformas']->issue($this->connection, $order, $this->s['client'], ProformaExporter::MANUAL, 'console');
    $this->fake->merchant()->bankTransfer($proforma['variable_symbol'], 121.00, '2026-12-08');
    ($this->sync)($proforma['proforma_id']);
    fakturoidWork($this->s);
    $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->s['delivery']->payment($this->connection->id(), fakturoidCaptured(['amount' => 12100]));
    $this->s['delivery']->refund($this->connection->id(), fakturoidRefunded());

    $kinds = [];

    foreach (DB::table('afina_documents')->get() as $row) {
        $kinds[] = $row->kind;
        expect(($this->link)($row->uuid))->toBe(($this->linkOf)((int) $row->external_id), $row->kind);
        // aFina lists a document to the buyer only when it is linked to the order itself.
        expect(($this->s['queries']->find($row->uuid))->links)->toContainEqual(DocumentLink::order('shop', $row->kind === LegalDocument::INVOICE || $row->kind === LegalDocument::CREDIT_NOTE ? '1001' : '1002'));
    }

    expect($kinds)->toContain(LegalDocument::ADVANCE_INVOICE, LegalDocument::TAX_INVOICE, LegalDocument::INVOICE, LegalDocument::CREDIT_NOTE)
        ->and(($this->everywhere)())->not->toContain('fake-token-');
})->skip($old, 'This aFina keeps no links of documents.');

it('keeps the address out of what is stored from an invoice', function () {
    $invoice = IssuedInvoice::fromApi(['id' => 7, 'total' => '1.00', 'public_html_url' => 'https://app.fakturoid.cz/demo/p/secret/1'], 'CZK');

    expect($invoice->publicUrl)->toBe('https://app.fakturoid.cz/demo/p/secret/1')
        ->and($invoice->unsigned()->publicUrl)->toBe($invoice->publicUrl)
        ->and(json_encode($invoice->toArray()))->not->toContain('secret')
        ->and(IssuedInvoice::fromArray($invoice->toArray())->publicUrl)->toBeNull()
        ->and(IssuedInvoice::fromApi(['id' => 7, 'public_html_url' => ''], 'CZK')->publicUrl)->toBeNull();
});

it('keeps the address in a changed copy of an invoice', function () {
    $invoice = IssuedInvoice::fromApi(['id' => 7, 'number' => 'P1', 'public_html_url' => 'https://app.fakturoid.cz/demo/p/fake-token-7/P1'], 'CZK', false, true);
    $copy = $invoice->with(['variable_symbol' => '20261001', 'email_due' => false]);

    expect([$copy->id, $copy->variableSymbol, $copy->emailDue, $copy->publicUrl])->toBe([7, '20261001', false, $invoice->publicUrl]);
});

it('masks a public page address in text and in trees', function () {
    $url = 'https://app.fakturoid.cz/demo/p/AbC123/2026-0001';

    expect(Redactor::text("failed for {$url} today"))->not->toContain('AbC123')->toContain('/demo/p/')
        ->and(Redactor::tree(['public_html_url' => $url])['public_html_url'])->toBe(Redactor::MASK);
});

it('keeps the address out of a webhook body aFina may store', function () {
    $body = static fn (array $invoice) => (string) json_encode(['event_name' => 'invoice_updated', 'body' => $invoice]);
    $method = new ReflectionMethod(WebhookVerifier::class, 'withoutPublicUrl');
    $kept = $method->invoke(null, json_decode($body(['id' => 7, 'public_html_url' => 'https://app.fakturoid.cz/demo/p/secret/1']), true));

    expect($kept)->not->toContain('secret')->toContain('"id":7')
        ->and($method->invoke(null, json_decode($body(['id' => 7]), true)))->toBeNull();
});
