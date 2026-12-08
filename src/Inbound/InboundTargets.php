<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;

/**
 * Which Fakturoid documents are the package's: those an order reference of the connection points at (spec §16.1:
 * unknown documents are acknowledged and ignored). Found by reverse lookup of the kernel's references.
 */
final class InboundTargets
{
    public function __construct(private readonly ExternalReferenceRepository $references)
    {
    }

    public function find(Connection $connection, int $invoiceId): ?InboundTarget
    {
        if ($invoiceId <= 0) {
            return null;
        }

        foreach ($this->references->reverse(new ExternalIdentity(OrderReferences::PROVIDER, OrderReferences::ENTITY, (string) $invoiceId, $connection->id(), $connection->environment())) as $reference) {
            $target = self::target($connection, $reference);

            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @param list<int> $invoiceIds
     * @return array<int, InboundTarget> by invoice id; documents without a reference are left out
     */
    public function many(Connection $connection, array $invoiceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id) => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $found = [];

        foreach ($this->references->reverseMany(OrderReferences::PROVIDER, OrderReferences::ENTITY, array_map('strval', $ids), $connection->id(), $connection->environment()) as $reference) {
            $target = self::target($connection, $reference);

            if ($target !== null && !isset($found[$target->invoiceId])) {
                $found[$target->invoiceId] = $target;
            }
        }

        return $found;
    }

    private static function target(Connection $connection, ExternalReference $reference): ?InboundTarget
    {
        $local = $reference->local;

        $role = str_starts_with((string) $local->role, OrderReferences::ROLE_TAX_DOCUMENT . ':') ? OrderReferences::ROLE_TAX_DOCUMENT : (string) $local->role;

        if ($local->localType !== 'order' || !in_array($role, [OrderReferences::ROLE_INVOICE, OrderReferences::ROLE_PROFORMA, OrderReferences::ROLE_TAX_DOCUMENT], true)) {
            return null;
        }

        $issued = is_array($reference->metadata['invoice'] ?? null) ? IssuedInvoice::fromArray($reference->metadata['invoice']) : null;
        $documentId = $reference->metadata['document_id'] ?? null;

        return new InboundTarget(
            $connection->id(),
            $connection->environment(),
            (int) $reference->externalId,
            $role,
            $local->source,
            $local->localId,
            $issued !== null && $issued->id === (int) $reference->externalId ? $issued : null,
            is_string($documentId) && $documentId !== '' ? $documentId : null,
        );
    }
}
