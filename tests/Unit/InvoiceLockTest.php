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
