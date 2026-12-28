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
 * so the entity is `invoice` for both. The metadata is the issued document (IssuedInvoice, under `invoice` for both)
 * and the id of its K44 document; a proforma's also its terms under `proforma` (variable symbol, advance scenario).
 */
final class OrderReferences
{
    public const PROVIDER = 'fakturoid';
    public const ENTITY = 'invoice';
    public const ROLE_INVOICE = 'invoice';
    public const ROLE_PROFORMA = 'proforma';
    /** A tax document of a proforma payment, one reference per document: `tax_document:<id>`. */
    public const ROLE_TAX_DOCUMENT = 'tax_document';
    /**
     * The correction of the order's invoice (FK09): one per invoice, so one per order and connection. One a person
     * issued by hand for a later refund and the package adopted (ACC-13) is `correction:<id>`.
     */
    public const ROLE_CORRECTION = 'correction';

    public function __construct(private readonly ExternalReferenceRepository $references)
    {
    }

    /** The order's invoice in the connection, null before it is issued. */
    public function invoice(Connection $connection, OrderSnapshot $order): ?IssuedInvoice
    {
        return $this->issued($connection, $order, self::ROLE_INVOICE);
    }

    /** The order's proforma in the connection as Fakturoid issued it, null before it is attached. */
    public function issuedProforma(Connection $connection, OrderSnapshot $order): ?IssuedInvoice
    {
        return $this->issued($connection, $order, self::ROLE_PROFORMA);
    }

    /** The correction of the order's invoice in the connection, null before one is attached. */
    public function correction(Connection $connection, OrderSnapshot $order): ?IssuedInvoice
    {
        return $this->issued($connection, $order, self::ROLE_CORRECTION);
    }

    /** Whether the order has an invoice or a proforma referenced in the connection (an order cancel may concern it). */
    public function hasDocuments(Connection $connection, string $orderSource, string $orderLocalId): bool
    {
        return $this->has($connection, $orderSource, $orderLocalId, self::ROLE_INVOICE) || $this->has($connection, $orderSource, $orderLocalId, self::ROLE_PROFORMA);
    }

    /** Whether the order has a document of `$role` referenced in the connection. */
    public function has(Connection $connection, string $orderSource, string $orderLocalId, string $role): bool
    {
        return $this->externalId($connection, $orderSource, $orderLocalId, $role) !== null;
    }

    /** The Fakturoid id of the order's document of `$role` in the connection; null when none is referenced. */
    public function externalId(Connection $connection, string $orderSource, string $orderLocalId, string $role): ?int
    {
        $id = $this->references->find(new ReferenceQuery(self::PROVIDER, self::ENTITY, 'order', $orderLocalId, $connection->id(), $connection->environment(), $orderSource, $role))?->externalId;

        return $id === null ? null : (int) $id;
    }

    private function issued(Connection $connection, OrderSnapshot $order, string $role): ?IssuedInvoice
    {
        $reference = $this->references->find($this->query($connection, $order, $role));

        if ($reference === null) {
            return null;
        }

        $invoice = IssuedInvoice::fromArray((array) ($reference->metadata['invoice'] ?? []));

        // Fakturoid's id is the reference itself; the metadata only completes it.
        return $invoice->id === (int) $reference->externalId ? $invoice
            : new IssuedInvoice((int) $reference->externalId, $invoice->number, $invoice->status, $invoice->currency ?: $order->currency, $invoice->totalMinor,
                $invoice->subtotalMinor, $invoice->issuedOn, $invoice->taxableOn, $invoice->dueOn, $invoice->numberFormatId, $invoice->adopted, $invoice->createdAt, $invoice->exchangeRate,
                $invoice->variableSymbol, mail: $invoice->mail);
    }

    /** The id of the K44 document of the order's invoice (or of its document of `$role`), once recorded. */
    public function documentId(Connection $connection, OrderSnapshot $order, string $role = self::ROLE_INVOICE): ?string
    {
        $id = $this->references->find($this->query($connection, $order, $role))?->metadata['document_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Binds the invoice to the order; again with the K44 document id once it is recorded. */
    public function attachInvoice(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, ?string $documentId = null): ExternalReference
    {
        return $this->attachDocument($connection, $order, self::ROLE_INVOICE, $invoice, $documentId);
    }

    /**
     * Binds the document of `$role` to the order. The kernel replaces the metadata whole, so what an earlier attach
     * stored (the K44 document id, a proforma's terms) is carried over unless given anew in `$extra`.
     *
     * @param array<string, mixed> $extra more metadata, such as `proforma` (variable symbol, advance scenario)
     */
    public function attachDocument(Connection $connection, OrderSnapshot $order, string $role, IssuedInvoice $invoice, ?string $documentId = null, array $extra = []): ExternalReference
    {
        $query = $this->query($connection, $order, $role);
        $stored = $this->references->find($query)?->metadata ?? [];
        $documentId ??= is_string($stored['document_id'] ?? null) && $stored['document_id'] !== '' ? $stored['document_id'] : null;
        $metadata = array_merge(array_diff_key($stored, ['invoice' => 1, 'document_id' => 1]), $extra, ['invoice' => $invoice->toArray(), 'document_id' => $documentId]);

        return $this->references->attach(new ReferenceBinding($query, (string) $invoice->id, array_filter($metadata, static fn ($v) => $v !== null)));
    }

    /** The order's proforma in the connection (issued from FK07 on). */
    public function proforma(Connection $connection, OrderSnapshot $order): ?ExternalReference
    {
        return $this->references->find($this->query($connection, $order, self::ROLE_PROFORMA));
    }

    /** What the order's correction was issued for: `cancel`, a refund's fact ref; null when not known. */
    public function correctionRef(Connection $connection, OrderSnapshot $order): ?string
    {
        $ref = $this->references->find($this->query($connection, $order, self::ROLE_CORRECTION))?->metadata['correction']['ref'] ?? null;

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    public function query(Connection $connection, OrderSnapshot $order, string $role): ReferenceQuery
    {
        return new ReferenceQuery(self::PROVIDER, self::ENTITY, 'order', $order->localId, $connection->id(), $connection->environment(), $order->source, $role);
    }
}
