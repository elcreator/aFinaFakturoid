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
    /** Whether Fakturoid emailed the document is not known (EmailJob); it is not emailed again by itself. */
    public const EMAIL_UNCONFIRMED = 'EMAIL_UNCONFIRMED';
    public const DOCUMENT_CHANGED_AFTER_ISSUE = 'DOCUMENT_CHANGED_AFTER_ISSUE';
    public const PAYMENT_REMOVED = 'PAYMENT_REMOVED';
    public const PAYMENT_CHANGED = 'PAYMENT_CHANGED';
    public const POSSIBLE_DUPLICATE_PAYMENT = 'POSSIBLE_DUPLICATE_PAYMENT';
    /** A refund's ref is held by another refund's row (a ref of 0.1.13 another fact spells). */
    public const POSSIBLE_DUPLICATE_REFUND = 'POSSIBLE_DUPLICATE_REFUND';
    public const VS_COLLISION = 'VS_COLLISION';
    public const VS_CHECK_UNAVAILABLE = 'VS_CHECK_UNAVAILABLE';
    public const VS_MISMATCH = 'VS_MISMATCH';
    public const PROFORMA_ORDER_CHANGED = 'PROFORMA_ORDER_CHANGED';
    public const PROFORMA_AMBIGUOUS = 'PROFORMA_AMBIGUOUS';
    public const LEGAL_DOCUMENT_MISSING = 'LEGAL_DOCUMENT_MISSING';
    // Refunds and cancellations (FK09, spec §13).
    public const CORRECTION_EXISTS = 'CORRECTION_EXISTS';
    public const CORRECTION_TOTAL_MISMATCH = 'CORRECTION_TOTAL_MISMATCH';
    /** aFina's correction ledger refuses the correction (more than is left, what is left unknown, ...): nothing is sent (ACC-12). */
    /** A credit note that stands in Fakturoid with its total accepted, which aFina's ledger still refuses while it holds the reservation. */
    public const CORRECTION_NOT_RECORDED = 'CORRECTION_NOT_RECORDED';
    public const CORRECTION_NOT_CORRECTABLE = 'CORRECTION_NOT_CORRECTABLE';
    public const REFUND_MIXED_RATES = 'REFUND_MIXED_RATES';
    public const REFUND_LINE_UNKNOWN = 'REFUND_LINE_UNKNOWN';
    public const REFUND_LINE_AMBIGUOUS = 'REFUND_LINE_AMBIGUOUS';
    public const REFUND_ALLOCATION_CHANGED = 'REFUND_ALLOCATION_CHANGED';
    public const REFUND_ON_ADVANCE = 'REFUND_ON_ADVANCE';
    public const REFUND_BEFORE_INVOICE = 'REFUND_BEFORE_INVOICE';
    public const REFUND_NOT_IN_SHOP = 'REFUND_NOT_IN_SHOP';
    public const PARTIAL_REFUND_NON_VAT = 'PARTIAL_REFUND_NON_VAT';
    public const CANCEL_WITH_PAYMENTS = 'CANCEL_WITH_PAYMENTS';
    public const CANCEL_PAYMENT_UNSETTLED = 'CANCEL_PAYMENT_UNSETTLED';
    /** The order is cancelled, but not known to be cancelled just now (CancellationOrigins). */
    public const CANCEL_UNCONFIRMED = 'CANCEL_UNCONFIRMED';
    public const CANCEL_REFUSED = 'CANCEL_REFUSED';
    public const CANCEL_NEEDS_DECISION = 'CANCEL_NEEDS_DECISION';
    public const REFUND_EXCEEDS_INVOICE = 'REFUND_EXCEEDS_INVOICE';

    /** The item already raised for this failure (a refund links its row to it); settle() reuses it instead of raising again. */
    public ?int $reviewId = null;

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
