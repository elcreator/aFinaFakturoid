<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

/**
 * What the delivery knows and the invoice builder does not look up itself, so that building stays free of clocks and
 * requests: the resolved subject, the time of issue, the capture and the line links (LineItems::link() per line).
 */
final readonly class InvoiceContext
{
    /**
     * @param \DateTimeImmutable $now the moment of issue; `issued_on` is its date in `fakturoid.timezone`
     * @param \DateTimeImmutable|null $paymentDate when the capture that paid the order happened (`payment_date`)
     * @param \DateTimeImmutable|null $triggerDate when the trigger fired (`trigger_date`)
     * @param string|null $trigger `on_payment`, `on_status` or `manual`; null reads `invoice.trigger`
     * @param string|null $paymentMethodCode the capture's `method_code`, mapped before the order's own method
     * @param array<string, array{sku?: string, inventory_item_id?: int}> $links inventory links by line key
     * @param bool $sharedSubject the subject is shared by many buyers (`catch_all`, SubjectMatch::CATCH_ALL)
     * @param string $documentType `invoice`, `proforma` (spec §11.7) or `final_invoice` (the settlement of a proforma's tax documents, §11.4)
     * @param string|null $customId the custom_id to send; null builds the document type's own
     * @param string|null $variableSymbol a proforma's variable symbol; null lets Fakturoid derive it
     * @param string|null $followupDocument a proforma's `proforma_followup_document` (the advance scenario)
     */
    public function __construct(
        public int $subjectId,
        public \DateTimeImmutable $now,
        public ?\DateTimeImmutable $paymentDate = null,
        public ?\DateTimeImmutable $triggerDate = null,
        public ?string $trigger = null,
        public ?string $paymentMethodCode = null,
        public array $links = [],
        public bool $sharedSubject = false,
        public string $documentType = 'invoice',
        public ?string $customId = null,
        public ?string $variableSymbol = null,
        public ?string $followupDocument = null,
    ) {
        if ($subjectId < 1) {
            throw new \InvalidArgumentException('An invoice needs a Fakturoid subject id.');
        }

        if (!in_array($documentType, ['invoice', 'proforma', 'final_invoice'], true)) {
            throw new \InvalidArgumentException('The document type is invoice, proforma or final_invoice.');
        }
    }
}
