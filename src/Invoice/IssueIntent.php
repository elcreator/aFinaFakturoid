<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

/** One row of `fakturoid_issue_intents`. */
final readonly class IssueIntent
{
    /** @param array<string, mixed> $terms what the last attempt sent besides the amount (advance scenario and its revision) */
    public function __construct(
        public int $id,
        public string $connectionId,
        public string $orderSource,
        public string $orderLocalId,
        public string $documentType,
        public string $operationKey,
        public string $customId,
        public string $status,
        public ?string $variableSymbol,
        public ?int $totalMinor,
        public ?string $currency,
        public array $terms,
        public ?int $documentId,
        public ?string $issuedVariableSymbol,
        public ?string $sentAt,
    ) {
    }

    public static function fromRow(object $row): self
    {
        $terms = is_string($row->terms) ? json_decode($row->terms, true) : null;

        return new self((int) $row->id, (string) $row->connection_id, (string) $row->order_source, (string) $row->order_local_id, (string) $row->document_type,
            (string) $row->operation_key, (string) $row->custom_id, (string) $row->status, $row->variable_symbol === null ? null : (string) $row->variable_symbol,
            $row->total_minor === null ? null : (int) $row->total_minor, $row->currency === null ? null : (string) $row->currency, is_array($terms) ? $terms : [],
            $row->document_id === null ? null : (int) $row->document_id, $row->issued_variable_symbol === null ? null : (string) $row->issued_variable_symbol,
            $row->sent_at === null ? null : (string) $row->sent_at);
    }

    /** Sent at least once and not known to have stayed home, or issued: the document may exist in Fakturoid. */
    public function mayExist(): bool
    {
        return $this->status === IssueIntents::ISSUED || $this->sentAt !== null;
    }
}
