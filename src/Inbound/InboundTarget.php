<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;

/**
 * A Fakturoid document the package issued, as its order reference knows it: the order, the role (`invoice` or
 * `proforma`), the issued content (the reference's metadata) and the K44 document, once recorded.
 */
final readonly class InboundTarget
{
    public function __construct(
        public string $connectionId,
        public string $environment,
        public int $invoiceId,
        public string $role,
        public string $orderSource,
        public string $orderLocalId,
        public ?IssuedInvoice $issued,
        public ?string $documentId,
    ) {
    }

    /** The review subject of the order (`order:<source>:<id>`, as SubjectResolver::orderKey()). */
    public function subjectKey(): string
    {
        return substr("order:{$this->orderSource}:{$this->orderLocalId}", 0, 128);
    }
}
