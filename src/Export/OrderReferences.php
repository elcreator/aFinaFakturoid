<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Export;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;

/**
 * The documents of an order in one connection, as kernel references (spec §4.2 rule 4): at most one invoice and one
 * proforma per order and connection, told apart by the role. Fakturoid keeps every document type under `invoices`,
 * so the entity is `invoice` for both. The invoice's metadata is the issued invoice (IssuedInvoice) and the id of its
 * K44 document.
 */
final class OrderReferences
{
    public const PROVIDER = 'fakturoid';
    public const ENTITY = 'invoice';
    public const ROLE_INVOICE = 'invoice';
    public const ROLE_PROFORMA = 'proforma';

    public function __construct(private readonly ExternalReferenceRepository $references)
    {
    }

    /** The order's invoice in the connection, null before it is issued. */
    public function invoice(Connection $connection, OrderSnapshot $order): ?IssuedInvoice
    {
        $reference = $this->references->find($this->query($connection, $order, self::ROLE_INVOICE));

        if ($reference === null) {
            return null;
        }

        $invoice = IssuedInvoice::fromArray((array) ($reference->metadata['invoice'] ?? []));

        // Fakturoid's id is the reference itself; the metadata only completes it.
        return $invoice->id === (int) $reference->externalId ? $invoice
            : new IssuedInvoice((int) $reference->externalId, $invoice->number, $invoice->status, $invoice->currency ?: $order->currency, $invoice->totalMinor,
                $invoice->subtotalMinor, $invoice->issuedOn, $invoice->taxableOn, $invoice->dueOn, $invoice->numberFormatId, $invoice->adopted, $invoice->createdAt, $invoice->exchangeRate);
    }

    /** The id of the invoice's K44 document, once recorded. */
    public function documentId(Connection $connection, OrderSnapshot $order): ?string
    {
        $id = $this->references->find($this->query($connection, $order, self::ROLE_INVOICE))?->metadata['document_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Binds the invoice to the order; again with the K44 document id once it is recorded. */
    public function attachInvoice(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, ?string $documentId = null): ExternalReference
    {
        $documentId ??= $this->documentId($connection, $order);

        return $this->references->attach(new ReferenceBinding($this->query($connection, $order, self::ROLE_INVOICE), (string) $invoice->id,
            array_filter(['invoice' => $invoice->toArray(), 'document_id' => $documentId], static fn ($v) => $v !== null)));
    }

    /** The order's proforma in the connection (issued from FK07 on). */
    public function proforma(Connection $connection, OrderSnapshot $order): ?ExternalReference
    {
        return $this->references->find($this->query($connection, $order, self::ROLE_PROFORMA));
    }

    public function query(Connection $connection, OrderSnapshot $order, string $role): ReferenceQuery
    {
        return new ReferenceQuery(self::PROVIDER, self::ENTITY, 'order', $order->localId, $connection->id(), $connection->environment(), $order->source, $role);
    }
}
