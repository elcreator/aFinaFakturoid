<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;

function fakturoidLockSetup(object $t, bool $lock): void
{
    fakturoidBoot();
    $t->fake = FakeFakturoid::seeded();
    fakturoidFreeze($t->fake, '2026-12-08T10:00:00Z');
    $t->s = fakturoidInbound($t->fake, ['invoice' => ['taxable_date' => 'issue_date', 'lock_after_paid' => $lock]]);
    $t->connection = $t->s['connection'];
    $snapshot = $t->s['orders']->put(fakturoidOrder(['localId' => '1001', 'total' => 12100]));
    $t->id = $t->s['exporter']->export($t->connection, $snapshot, $t->s['client'], InvoiceExporter::MANUAL, null, $t->fake->now())['invoice_id'];
}

it('locks the invoice in Fakturoid once it is paid when invoice.lock_after_paid is on', function () {
    fakturoidLockSetup($this, true);
    $this->fake->merchant()->pay($this->id);
    $this->s['inboundQueue']->enqueue($this->connection, $this->id);
    fakturoidWork($this->s);

    expect($this->fake->record('invoices', $this->id)['locked_at'])->not->toBeNull();

    // A second read of the locked invoice sends nothing.
    $this->s['inboundQueue']->enqueue($this->connection, $this->id);
    fakturoidWork($this->s);

    expect(array_filter($this->fake->calls('POST'), static fn ($c) => str_ends_with($c->path, 'fire.json')))->toHaveCount(1);
});

it('does not lock an unpaid invoice, nor any invoice while the setting is off', function () {
    fakturoidLockSetup($this, true);
    $this->s['inboundQueue']->enqueue($this->connection, $this->id);
    fakturoidWork($this->s);

    expect($this->fake->record('invoices', $this->id)['locked_at'] ?? null)->toBeNull();

    fakturoidLockSetup($this, false);
    $this->fake->merchant()->pay($this->id);
    $this->s['inboundQueue']->enqueue($this->connection, $this->id);
    fakturoidWork($this->s);

    expect($this->fake->record('invoices', $this->id)['locked_at'] ?? null)->toBeNull();
});

it('retries the job after a lost lock answer and recovers by reading, without sending the lock again', function () {
    fakturoidLockSetup($this, true);
    $this->fake->merchant()->pay($this->id);
    $this->fake->inject(\Elcreator\aFinaFakturoid\Testing\Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices/*/fire.json');
    $this->s['inboundQueue']->enqueue($this->connection, $this->id);
    fakturoidWork($this->s, 1);

    $job = \Illuminate\Support\Facades\DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Inbound\InboundJob::TYPE)->first();

    expect($job->status)->toBe('retry')
        ->and($this->fake->record('invoices', $this->id)['locked_at'])->not->toBeNull();

    fakturoidTravel($this->fake, 4000);
    fakturoidWork($this->s);

    expect(\Illuminate\Support\Facades\DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaFakturoid\Inbound\InboundJob::TYPE)->value('status'))->toBe('succeeded')
        ->and(array_filter($this->fake->calls('POST'), static fn ($c) => str_ends_with($c->path, 'fire.json')))->toHaveCount(1);
});

it('does not lock a document that is no longer paid when it is read again just before the lock', function () {
    fakturoidLockSetup($this, true);
    $paymentId = $this->fake->merchant()->pay($this->id);
    $stale = $this->fake->record('invoices', $this->id);
    $this->fake->merchant()->removePayment($this->id, $paymentId);
    $target = $this->s['targets']->find($this->connection, $this->id);
    $locker = new \Elcreator\aFinaFakturoid\Inbound\InvoiceLocker($this->s['runner'], $this->s['settings']);

    expect($locker->lock($this->connection, $target, $stale, $this->s['client']))->toBeNull()
        ->and(array_filter($this->fake->calls('POST'), static fn ($c) => str_ends_with($c->path, 'fire.json')))->toHaveCount(0)
        ->and($this->fake->record('invoices', $this->id)['locked_at'] ?? null)->toBeNull();
});
