<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * Nothing more can happen automatically: a person decides (spec §20.3). ReviewQueue::settle() records it in the
 * review queue and ends the delivery; `subjectKey` names what it is about (`order:<source>:<id>`), `details` holds
 * ids and field names only, never personal data.
 */
final class ReviewRequired extends FakturoidException
{
    public const SUBJECT_AMBIGUOUS = 'SUBJECT_AMBIGUOUS';
    public const SUBJECT_ID_MISMATCH = 'SUBJECT_ID_MISMATCH';
    public const SUBJECT_REFERENCE_STALE = 'SUBJECT_REFERENCE_STALE';
    public const PLAN_SUBJECT_LIMIT = 'PLAN_SUBJECT_LIMIT';
    public const TOTAL_MISMATCH = 'TOTAL_MISMATCH';
    public const IN_DOUBT_AMBIGUOUS = 'IN_DOUBT_AMBIGUOUS';
    public const ALREADY_PAID = 'ALREADY_PAID';
    public const PROFORMA_OPEN = 'PROFORMA_OPEN';
    public const ROUTE_PIN_CONFLICT = 'ROUTE_PIN_CONFLICT';
    public const PDF_NOT_READY = 'PDF_NOT_READY';
    public const DOCUMENT_CHANGED_AFTER_ISSUE = 'DOCUMENT_CHANGED_AFTER_ISSUE';
    public const PAYMENT_REMOVED = 'PAYMENT_REMOVED';
    public const PAYMENT_CHANGED = 'PAYMENT_CHANGED';
    public const POSSIBLE_DUPLICATE_PAYMENT = 'POSSIBLE_DUPLICATE_PAYMENT';
    public const VS_COLLISION = 'VS_COLLISION';
    public const VS_CHECK_UNAVAILABLE = 'VS_CHECK_UNAVAILABLE';
    public const VS_MISMATCH = 'VS_MISMATCH';
    public const PROFORMA_ORDER_CHANGED = 'PROFORMA_ORDER_CHANGED';
    public const PROFORMA_AMBIGUOUS = 'PROFORMA_AMBIGUOUS';
    public const LEGAL_DOCUMENT_MISSING = 'LEGAL_DOCUMENT_MISSING';

    /** @param array<string, mixed> $details */
    public function __construct(string $errorCode, string $message, public readonly string $subjectKey, public readonly array $details = [], ?int $httpStatus = null)
    {
        parent::__construct($errorCode, $message, $httpStatus);
    }

    public function retryable(): bool
    {
        return false;
    }
}
