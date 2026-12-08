<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

/** One row of `fakturoid_payment_intents`. */
final readonly class PaymentIntent
{
    public function __construct(
        public int $id,
        public string $connectionId,
        public int $documentId,
        public int $amountMinor,
        public string $currency,
        public string $paidOn,
        public string $factRef,
        public string $operationKey,
        public ?int $paymentId,
        public string $status,
    ) {
    }

    public static function fromRow(object $row): self
    {
        return new self((int) $row->id, (string) $row->connection_id, (int) $row->document_id, (int) $row->amount_minor, (string) $row->currency,
            substr((string) $row->paid_on, 0, 10), (string) $row->fact_ref, (string) $row->operation_key,
            $row->payment_id === null ? null : (int) $row->payment_id, (string) $row->status);
    }
}
