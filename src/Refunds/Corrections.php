<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\CustomIds;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The correction of an order's invoice (spec §13.1, §13.3; A.18), for a VAT payer only (LB-CZ-VAT-42; a Slovak
 * account the same way, LB-SK-VAT-25-1):
 *
 * - **one per invoice**: a correction referenced for the order under another intent, another intent of the order that
 *   may exist (checked again under the order's lock right before the POST), or Fakturoid's 422 on `correction_id` is
 *   the review CORRECTION_EXISTS, and nothing is issued;
 * - `correction.create` through InvoiceIssuer::create() as a financial write, adopted by its custom_id
 *   `…:correction:<fact>` (a cancelled order: `…:correction:cancel`; one order of a refund of several:
 *   `…:correction-allocation:<ref>`, keyed apart, as no fact id can spell it);
 * - the payload copies the invoice's subject, currency, rate, language and tax regime; it is issued today, made on
 *   the day of the corrective event (`taxable_fulfillment_due`, LB-CZ-VAT-42-3; a Slovak one keeps the original
 *   supply date, LB-SK-VAT-74-3C) and states its reason in `note` (LB-CZ-VAT-45-1), the operator's own when given;
 * - its lines: a refund's in gross prices (one line at the invoice's dominant rate, or the refunded order lines), a
 *   cancel's are the invoice's lines with the sign of the quantity turned;
 * - reference role `correction`, K44 `credit_note` with a `corrects` link to the invoice's document, its PDF with the
 *   role of the invoice's original;
 * - a refund payment on it only when asked (payRefund()), sent without an amount so Fakturoid pays back what is left
 *   whatever sign it uses (A.18 unverified).
 *
 * A correction is not watched by the inbound side (InboundTargets ignores the role), so its payments never meet rule 3.
 *
 * With aFina's correction ledger (ACC-12, LedgerCorrections) and the invoice in K44, the correction is reserved before
 * the POST (a refusal is the review CORRECTION_NOT_CORRECTABLE and nothing is sent), recorded with its credit note
 * after, blocked (`second_correction_unsupported`, `correction_type_unsupported`) where Fakturoid cannot issue it, and
 * abandoned when Fakturoid refuses it for sure; a correction in doubt stays reserved. The ledger never moves money.
 */
final class Corrections
{
    public const SCOPE_PAYMENT = 'fakturoid.refund.write';
    public const CANCEL = 'cancel';
    /** What a cancelled order leaves of its unpaid invoice after a partial correction: aFina's ledger holds it, Fakturoid takes no second correction. */
    public const CANCEL_REST = 'cancel-rest';
    public const GROSS = 'from_total_with_vat';
    /** The term of a correction's intent that keeps the day it was sent with. */
    public const SENT_DAY = 'corrected_on';

    public function __construct(
        private readonly InvoiceIssuer $issuer,
        private readonly IssueIntents $intents,
        private readonly OrderReferences $references,
        private readonly DocumentRecorder $documents,
        private readonly DocumentQueries $queries,
        private readonly DocumentRegistry $registry,
        private readonly OperationRunner $runner,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?LedgerCorrections $ledger = null,
    ) {
    }

    /** aFina's correction ledger, when this aFina has one and its tables are there. */
    public function ledger(): ?LedgerCorrections
    {
        return $this->ledger?->installed() ? $this->ledger : null;
    }

    /** `$split`: `$ref` is one order's of a refund of several orders (Refund::$split), keyed apart from any fact id. */
    public static function operationKey(Connection $connection, OrderSnapshot $order, string $ref, bool $split = false): string
    {
        $what = match (true) {
            $split => 'allocation-' . $ref,
            $ref === self::CANCEL => 'cancel-order-' . rawurlencode($order->source) . '-' . rawurlencode($order->localId),
            $ref === self::CANCEL_REST => 'cancel-rest-order-' . rawurlencode($order->source) . '-' . rawurlencode($order->localId),
            default => 'refund-' . $ref,
        };

        return InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/correction.create/' . $what);
    }

    /**
     * The lines of a refund correction and their price mode: the refunded order lines when the refund names them and
     * `refunds.mode = lines`, else one line `refunds.line_name` at the invoice's single rate, both in gross prices
     * (`from_total_with_vat`); a refund of the whole invoice at several rates takes back its lines as a cancel does
     * (owner default 2026-12-08), in the invoice's own mode.
     *
     * @param array<string, mixed> $invoice the invoice as Fakturoid answers it now
     * @return array{lines: list<array<string, mixed>>, mode: string}
     * @throws ReviewRequired REFUND_MIXED_RATES, REFUND_LINE_UNKNOWN, REFUND_LINE_AMBIGUOUS
     */
    public function refundLines(Connection $connection, OrderSnapshot $order, ?OrderSnapshot $shopOrder, array $invoice, Refund $refund): array
    {
        $lang = is_string($invoice['language'] ?? null) ? $invoice['language'] : null;

        if ($refund->lines !== [] && (string) $this->settings->get($connection, 'refunds.mode', 'lines') === 'lines') {
            $lines = $this->namedLines($order, $shopOrder, $invoice, $refund);

            if (array_sum(array_map(static fn (array $l) => $l['gross_minor'], $lines)) === $refund->money->amount_minor) {
                return ['lines' => array_map(static fn (array $l) => array_diff_key($l, ['gross_minor' => 1]), $lines), 'mode' => self::GROSS];
            }
        }

        $rates = $this->rates($connection, $invoice);
        $total = abs(Decimal::minor($invoice['total'] ?? null, (string) ($invoice['currency'] ?? '')) ?? -1);

        if (count($rates) > 1 && $refund->money->amount_minor === $total) {
            return ['lines' => self::cancelLines($invoice), 'mode' => (string) ($invoice['vat_price_mode'] ?? 'without_vat')];
        }

        if (count($rates) !== 1) {
            throw new ReviewRequired(ReviewRequired::REFUND_MIXED_RATES, "Fakturoid invoice {$invoice['number']} has lines at " . (count($rates) === 0 ? 'no' : 'several') . ' VAT rates and the refund names no order lines; '
                . 'which rate the refund carries is not known, so no correction was issued.', SubjectResolver::orderKey($order),
                ['invoice_id' => (int) $invoice['id'], 'rates' => $rates, 'amount_minor' => $refund->money->amount_minor]);
        }

        return ['lines' => [self::line($this->label($connection, 'refunds.line_name', $lang, 'line_refund'), -1, $refund->money, $rates[0])], 'mode' => self::GROSS];
    }

    /**
     * The invoice's lines with the sign of each quantity turned: the whole invoice taken back (a cancelled order).
     *
     * @param array<string, mixed> $invoice
     * @return list<array<string, mixed>>
     */
    public static function cancelLines(array $invoice): array
    {
        $out = [];

        foreach (is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [] as $line) {
            if (!is_array($line)) {
                continue;
            }

            $out[] = array_filter([
                'name' => (string) ($line['name'] ?? ''),
                'quantity' => self::number(-1 * (float) ($line['quantity'] ?? 1)),
                'unit_name' => $line['unit_name'] ?? null,
                'unit_price' => (string) ($line['unit_price'] ?? '0'),
                'vat_rate' => isset($line['vat_rate']) ? (string) $line['vat_rate'] : null,
            ], static fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * Issues the correction, records it and answers its receipt. A correction issued for this same `$ref` before is
     * found again (reference, intent, custom_id) and only recorded, never sent twice.
     *
     * @param array<string, mixed> $invoice the invoice as Fakturoid answers it now
     * @param list<array<string, mixed>> $lines
     * @param string $day the day of the corrective event, YYYY-MM-DD (LB-CZ-VAT-42-3)
     * @param int $expectedMinor what the correction takes back, unsigned
     * @param string|null $reasonText the operator's own reason, stated instead of `$reasonKey`'s and kept on the reference
     * @param list<array{0: ?string, 1: string, 2: int, 3: int, 4: ?int, 5: ?int}>|null $ledgerLines what each invoice line gives back, for aFina's
     *        ledger (a person's split, RefundAllocation); null: per VAT rate of `$lines`
     * @return array<string, mixed>
     * @throws FakturoidException
     */
    public function issue(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, array $invoice, string $ref, array $lines, string $priceMode,
        string $day, string $reasonKey, int $expectedMinor, FakturoidClient $client, ?string $reasonText = null, bool $split = false, ?array $ledgerLines = null): array
    {
        $reasonText = $reasonText === null || trim($reasonText) === '' ? null : mb_substr(trim($reasonText), 0, 191);
        $key = self::operationKey($connection, $order, $ref, $split);
        $existing = $this->references->correction($connection, $order);
        $intent = $this->intents->find($connection->id(), $key);

        $original = $this->ledger?->installed() ? $this->references->documentId($connection, $order) : null;
        $rates = $original === null ? [] : self::ledgerRates($lines, $priceMode, $issued->currency);
        $reason = $ref === self::CANCEL ? 'cancel' : 'refund';

        // A person's outcome reached the ledger but its review is still open (CorrectionAdoptions::blocked()): nothing is held or sent again.
        // The credit note of this very refund stands: its outcome in the ledger is documented (CORRECTION_NOT_RECORDED), its payment back goes on.
        if ($original !== null && ($existing === null || $intent?->documentId !== $existing->id)
            && $this->ledger->documented($original, $key, CorrectionAdoptions::NOT_DUE) !== null) {
            throw self::exists($order, $issued, $existing?->id);
        }

        if ($existing !== null && $intent?->documentId !== $existing->id) {
            $this->blockSecond($order, $issued, $original, $key, $rates, $reason, $ledgerLines);

            throw self::exists($order, $issued, $existing->id);
        }

        $correction = $existing;

        if ($correction === null) {
            $reserved = $original === null ? null : $this->reserve($order, $issued, $original, $key, $rates, $reason, $ledgerLines);
            $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::CORRECTION, $key,
                CustomIds::correction((string) $this->settings->get($connection, 'site', 'default'), $order, $ref, $split), $ref === self::CANCEL ? 'cancel' : 'refund');
            $lang = is_string($invoice['language'] ?? null) ? $invoice['language'] : null;
            $payload = array_filter([
                'document_type' => InvoiceIssuer::CORRECTION,
                'correction_id' => $issued->id,
                'subject_id' => (int) ($invoice['subject_id'] ?? 0),
                'custom_id' => $intent->customId,
                'issued_on' => $this->clock->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'),
                // LB-CZ-VAT-42-3: a Czech correction is a supply of its own, made on the day of the corrective event. A Slovak
                // corrective invoice keeps the original supply date and is dated by its issue (LB-SK-VAT-71-2, LB-SK-VAT-74-3C).
                'taxable_fulfillment_due' => self::country($connection) === 'SK' && is_string($invoice['taxable_fulfillment_due'] ?? null)
                    ? $invoice['taxable_fulfillment_due'] : $day,
                'currency' => $invoice['currency'] ?? $issued->currency,
                // The invoice's own rate, so the correction takes back what the invoice charged (A.17).
                'exchange_rate' => $issued->currency !== strtoupper((string) (AccountSnapshots::stored($connection)['currency'] ?? $issued->currency)) ? $issued->exchangeRate : null,
                'language' => $lang,
                'vat_price_mode' => $priceMode,
                'oss' => $invoice['oss'] ?? null,
                'transferred_tax_liability' => $invoice['transferred_tax_liability'] ?? null,
                // LB-CZ-VAT-45-1: a corrective tax document states its reason.
                'note' => $reasonText ?? $this->label($connection, $reasonKey, $lang, $ref === self::CANCEL ? 'correction_reason_cancel' : 'correction_reason_refund'),
                'lines' => $lines,
            ], static fn ($v) => $v !== null);

            try {
                $correction = $this->issuer->create($connection, $order, $payload, $client, $intent,
                    ['total_minor' => -$expectedMinor, 'currency' => $issued->currency, 'terms' => [self::SENT_DAY => $day]],
                    function (ConnectionInterface $db) use ($intent, $order, $issued): void {
                        if ($this->intents->othersMayExist($intent, $db)) {
                            throw self::exists($order, $issued, null);
                        }
                    }, null, OperationClass::FINANCIAL_WRITE);
            } catch (ValidationFailed $e) {
                if ($reserved !== null) {
                    match ($e->errorCode) {
                        'VALIDATION_CORRECTION_ID' => $this->ledger->block($reserved['id'], LedgerCorrections::SECOND_UNSUPPORTED),
                        default => $e->errorCode === 'VALIDATION_DOCUMENT_TYPE' && AccountSnapshots::vatPayer($connection) === false
                            // A non-payer's partial refund (Refunds::correct()): a person issues the follow-up document.
                            ? $this->ledger->block($reserved['id'], LedgerCorrections::TYPE_UNSUPPORTED)
                            : $this->ledger->abandon($reserved['id'], LedgerCorrections::ISSUER_REFUSED),
                    };
                }

                throw $e->errorCode === 'VALIDATION_CORRECTION_ID' ? self::exists($order, $issued, null) : $e;
            } catch (ReviewRequired $e) {
                // Another correction of the order may exist (the guard before the POST): nothing was sent.
                if ($reserved !== null && $e->errorCode === ReviewRequired::CORRECTION_EXISTS) {
                    $this->ledger->block($reserved['id'], LedgerCorrections::SECOND_UNSUPPORTED);
                }

                throw $e;
            }

            $this->references->attachDocument($connection, $order, OrderReferences::ROLE_CORRECTION, $correction, null,
                ['correction' => array_filter(['ref' => substr($ref, 0, 191), 'reason' => $reasonText])]);
        }

        $receipt = $this->record($connection, $order, $correction, $client) + array_filter(['adopted' => $correction->adopted ?: null]);

        if ($original !== null) {
            $receipt += $this->recordInLedger($original, $key, $issued->currency, $rates, $receipt['document_id'], $correction->issuedOn, $reason, $ledgerLines);

            if ($ref === self::CANCEL && is_string($receipt['ledger_correction_id'] ?? null) && self::unpaid($invoice)) {
                $receipt += $this->applyToOriginal($receipt['ledger_correction_id'], $original, $issued->currency, $correction->issuedOn ?? $day);
            }
        }

        return $receipt + $this->totalReview($connection, $order, $correction, $expectedMinor, $receipt['ledger_error'] ?? null)
            + $this->notRecorded($connection, $order, $correction, $original, $key, $receipt['ledger_error'] ?? null);
    }

    /**
     * CORRECTION_NOT_RECORDED once a person accepted the total and aFina's ledger refuses the credit note again: its
     * reservation would stay pending for ever, so a person records or releases it (CorrectionAdoptions). The refund's
     * payment back does not wait for it. Closed by itself when a later delivery gets the credit note recorded.
     *
     * @return array<string, int>
     */
    private function notRecorded(Connection $connection, OrderSnapshot $order, IssuedInvoice $correction, ?string $original, string $key, ?string $ledgerError): array
    {
        $subject = SubjectResolver::orderKey($order);

        if ($original === null) {
            return [];
        }

        if ($ledgerError === null) {
            $open = $this->reviews->findOpen($connection->id(), ReviewRequired::CORRECTION_NOT_RECORDED, $subject);
            $open === null || $this->reviews->resolveAll([$open->id => 'The correction is recorded in aFina, or its outcome is documented.'], LedgerCorrections::ACTOR);

            return [];
        }

        // Until its total is decided CORRECTION_TOTAL_MISMATCH asks; that decision is about the payment back only.
        $undecided = $this->reviews->findOpen($connection->id(), ReviewRequired::CORRECTION_TOTAL_MISMATCH, $subject) !== null;

        if ($undecided || $this->keyOf($connection, $correction->id) !== $key || $this->ledger->reserved($original, $key) === []) {
            return [];
        }

        return ['ledger_review_id' => $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::CORRECTION_NOT_RECORDED, $subject,
            ['correction_id' => $correction->id, 'total_minor' => $correction->totalMinor, 'ledger_error' => $ledgerError, 'order_source' => $order->source,
                'order_local_id' => $order->localId, 'currency' => $correction->currency])->id];
    }

    /** The operation key a credit note of the package was issued under: a review item cannot carry it (long ones are masked). */
    public function keyOf(Connection $connection, int $correctionId): ?string
    {
        return $this->intents->keyOf($connection->id(), $correctionId);
    }

    /**
     * CORRECTION_TOTAL_MISMATCH for a credit note whose total is beyond the tolerance, or which aFina's ledger refused
     * to record, whatever the reason: the credit note is issued, nothing retries a refusal, so a person is asked.
     *
     * @return array<string, mixed>
     */
    private function totalReview(Connection $connection, OrderSnapshot $order, IssuedInvoice $correction, int $expectedMinor, ?string $ledgerError): array
    {
        $tolerance = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));

        // A person already closed the review of this very total: resolved, it stands accepted; dismissed, it is final.
        $closed = $this->reviews->lastClosed($connection->id(), ReviewRequired::CORRECTION_TOTAL_MISMATCH, SubjectResolver::orderKey($order));
        $decided = $closed !== null && (int) ($closed->details['correction_id'] ?? 0) === $correction->id
            && (int) ($closed->details['total_minor'] ?? 0) === (int) $correction->totalMinor ? $closed : null;

        if ($decided?->status === ReviewItem::DISMISSED) {
            return ['review_dismissed' => $decided->id];
        }

        // Accepting the total, or one refusal of the ledger, does not accept another one met later.
        if ($ledgerError !== null && ($decided?->details['ledger_error'] ?? null) !== $ledgerError) {
            $decided = null;
        }

        if ($decided === null && ($ledgerError !== null || ($correction->totalMinor !== null && abs($correction->totalMinor + $expectedMinor) > $tolerance))) {
            $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::CORRECTION_TOTAL_MISMATCH, SubjectResolver::orderKey($order),
                ['correction_id' => $correction->id, 'expected_minor' => -$expectedMinor, 'total_minor' => $correction->totalMinor] + array_filter(['ledger_error' => $ledgerError]));

            return ['review' => ReviewRequired::CORRECTION_TOTAL_MISMATCH, 'review_id' => $item->id];
        }

        return [];
    }

    /**
     * Records a correction referenced for the order in K44 (a `credit_note` that `corrects` the invoice's document, its
     * PDF with the role of the invoice's original); again after a crash between the reference and the record. A
     * correction issued by hand and adopted (CorrectionAdoptions) has a reference of its own, `correction:<id>`;
     * one that takes the rest of a cancelled order's invoice `cancels` it (`$relation`, as the ledger holds it).
     *
     * @return array{correction_id: int, number: string, document_id: string, pdf: string}
     */
    public function record(Connection $connection, OrderSnapshot $order, IssuedInvoice $correction, FakturoidClient $client, string $reference = OrderReferences::ROLE_CORRECTION,
        string $relation = 'corrects'): array
    {
        $invoiceDocument = $this->references->documentId($connection, $order);
        $original = $invoiceDocument === null ? null : $this->queries->find($invoiceDocument);
        $role = $original === null || $original->files === [] ? null : $original->files[0]->role;
        $recorded = $this->documents->record($connection, $order, $correction, $client, $reference, $role,
            $invoiceDocument === null ? [] : [DocumentLink::document($invoiceDocument, $relation)]);

        return ['correction_id' => $correction->id, 'number' => $correction->number, 'document_id' => $recorded['document_id'], 'pdf' => $recorded['pdf']];
    }

    /**
     * Records in aFina's ledger the order's cancel correction met again after its delivery stopped between the
     * reference and the record (Cancellations): its reservation is issued with the credit note. A refund's correction
     * is left to its own delivery, which comes back to issue(). Of an unpaid invoice (`$invoice` as Fakturoid answers
     * it now), the credit is applied to it, as issue() does.
     *
     * @param array{document_id: string} $recorded what record() answered
     * @param array<string, mixed>|null $invoice
     * @return array<string, mixed>
     */
    public function recordCancelInLedger(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued, IssuedInvoice $correction, array $recorded, ?array $invoice = null): array
    {
        $original = $this->ledger?->installed() ? $this->references->documentId($connection, $order) : null;

        if ($original === null || $this->references->correctionRef($connection, $order) !== self::CANCEL) {
            return [];
        }

        $receipt = $this->recordInLedger($original, self::operationKey($connection, $order, self::CANCEL), $issued->currency, [], $recorded['document_id'],
            $correction->issuedOn, 'cancel');

        if (isset($receipt['ledger_error'])) {
            return $receipt + $this->totalReview($connection, $order, $correction, abs((int) $issued->totalMinor), $receipt['ledger_error'])
                + $this->notRecorded($connection, $order, $correction, $original, self::operationKey($connection, $order, self::CANCEL), $receipt['ledger_error']);
        }

        $this->notRecorded($connection, $order, $correction, $original, self::operationKey($connection, $order, self::CANCEL), null);

        return $receipt + (isset($receipt['ledger_correction_id']) && $invoice !== null && self::unpaid($invoice)
            ? $this->applyToOriginal($receipt['ledger_correction_id'], $original, $issued->currency, $correction->issuedOn) : []);
    }

    /**
     * What a cancelled order leaves of its unpaid invoice after a partial correction (Cancellations), held in aFina's
     * ledger as a cancellation of everything left (CANCEL_REST) and blocked: Fakturoid takes one correction per
     * invoice, so a person issues it by hand (CorrectionAdoptions). One the ledger refuses (nothing or an unknown amount
     * left) is not held; the review stays CORRECTION_EXISTS either way. Only with an aFina that applies a credit to the
     * original (0.1.84), so the rest issued by hand can be settled; before it nothing is held, as before.
     *
     * @return bool whether a person already documented its outcome: then nothing is held again
     */
    public function holdCancelRest(Connection $connection, OrderSnapshot $order, IssuedInvoice $issued): bool
    {
        $original = $this->ledger?->installed() && $this->ledger->applies() ? $this->references->documentId($connection, $order) : null;

        if ($original === null) {
            return false;
        }

        $key = self::operationKey($connection, $order, self::CANCEL_REST);

        if ($this->ledger->documented($original, $key, CorrectionAdoptions::NOT_DUE) !== null) {
            return true;
        }

        try {
            $reserved = $this->ledger->reserveRest($original, $key, $issued->currency, 'cancel');
        } catch (CorrectionException|\InvalidArgumentException) {
            return false;
        }

        $this->ledger->block($reserved['id'], LedgerCorrections::SECOND_UNSUPPORTED);

        return false;
    }

    /**
     * The credit of a cancelled order's unpaid invoice applied to that invoice (LedgerCorrections::apply()), so no
     * settlement stays due; never for a paid or partly paid one. A refusal is only told.
     *
     * @return array<string, string>
     */
    public function applyToOriginal(string $ledgerId, string $original, string $currency, ?string $day): array
    {
        try {
            return array_filter(['ledger_applied_id' => $this->ledger?->apply($ledgerId, $original, $currency, $day)]);
        } catch (CorrectionException|\InvalidArgumentException $e) {
            return ['ledger_applied_error' => $e instanceof CorrectionException ? $e->reason : 'invalid'];
        }
    }

    /**
     * @param array<string, mixed> $invoice as Fakturoid answers it: not paid, and an empty payments list on it. A missing
     *                                      or malformed list proves nothing, so the settlement stays due.
     */
    public static function unpaid(array $invoice): bool
    {
        return ($invoice['status'] ?? null) !== 'paid' && ($invoice['payments'] ?? null) === [];
    }

    /** Links the refund to the correction's K44 document (relation `refund`). */
    public function linkRefund(string $documentId, string $refundId): void
    {
        $this->registry->amend($documentId, links: [DocumentLink::payment($refundId, 'refund')]);
    }

    /**
     * Pays the correction back on the refund's day (`refund.payment`, a financial write): the correction read afresh
     * first, already paid back → that payment; else a payment without an amount (Fakturoid pays what is left). Recovery
     * reads the correction's payments of that day once it is paid back in full. Answers the payment id, null when it is
     * not known yet.
     *
     * @throws FakturoidException
     */
    public function payRefund(Connection $connection, int $correctionId, string $day, string $factRef, FakturoidClient $client, bool $split = false): ?int
    {
        $refused = null;
        $result = $this->runner->run(
            new OperationRequest(
                idempotencyKey: InvoiceIssuer::key('afinafakturoid/' . $connection->id() . '/refund.payment/' . $correctionId . ($split ? '/split-' : '/fact-') . $factRef),
                class: OperationClass::FINANCIAL_WRITE,
                body: ['document_id' => $correctionId, 'fact_ref' => $factRef, 'paid_on' => $day],
                scope: self::SCOPE_PAYMENT,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'invoice:' . $correctionId,
                recovery: RecoveryStrategy::QUERY,
            ),
            function (OperationContext $context) use ($client, $correctionId, $day, &$refused): array {
                try {
                    $document = (array) $client->get("invoices/{$correctionId}.json")->data;
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                $paid = self::paymentOn($document, null);

                if ($paid !== null && self::settled($document)) {
                    return ['payment_id' => $paid, 'existing' => true];
                }

                try {
                    $payment = (array) $client->post("invoices/{$correctionId}/payments.json", ['paid_on' => $day, 'send_thank_you_email' => false])->data;
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                return ['payment_id' => (int) ($payment['id'] ?? 0)];
            },
            function (OperationContext $context) use ($connection, $client, $correctionId, $day): Recovery {
                try {
                    $document = (array) $client->get("invoices/{$correctionId}.json")->data;
                } catch (FakturoidException $e) {
                    return Recovery::inconclusive($e->errorCode);
                }

                // This payment is sent without an amount and pays all that is left: a payment of the day on a correction
                // still owing is someone else's partial one, not this one.
                $found = self::settled($document) ? self::paymentOn($document, $day) : null;

                if ($found !== null) {
                    return Recovery::found(['payment_id' => $found, 'existing' => true]);
                }

                $sent = $context->lastDispatchedAt ?? $context->createdAt;
                $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

                return $sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $margin
                    ? Recovery::inconclusive('the refund payment may still be in flight') : Recovery::absent();
            },
        );

        if ($result->succeeded()) {
            $id = (int) ($result->result['payment_id'] ?? 0);

            return $id > 0 ? $id : null;
        }

        if ($refused !== null) {
            throw $refused;
        }

        return null;
    }

    /**
     * Names in aFina's correction ledger the refund that paid the correction back (ACC-12): an aFina refund by its uuid
     * once the correction is recorded, a bank transfer sent back by hand (`fakturoid:refund`) once Fakturoid recorded
     * its payment back, as an external refund with that payment as evidence. Never moves money; a refusal is only told.
     *
     * @param array<string, mixed> $receipt what issue() answered
     * @return array<string, mixed>
     */
    public function settleRefund(array $receipt, Refund $refund, string $day, ?int $paymentId = null): array
    {
        $id = $receipt['ledger_correction_id'] ?? null;

        if ($this->ledger === null || !is_string($id) || ($refund->manual && $paymentId === null)) {
            return [];
        }

        try {
            $settled = $refund->manual
                ? $this->ledger->settle($id, true, 'fakturoid-payment-' . $paymentId, $refund->money->amount_minor, $refund->money->currency, $day,
                    mb_substr('Fakturoid payment ' . $paymentId . ' of correction ' . ($receipt['number'] ?? ''), 0, 191))
                : $this->ledger->settle($id, false, substr($refund->refundId, 0, 191), $refund->money->amount_minor, $refund->money->currency, $day);
        } catch (CorrectionException|\InvalidArgumentException $e) {
            return ['ledger_settlement_error' => $e instanceof CorrectionException ? $e->reason : 'invalid'];
        }

        return array_filter(['ledger_settlement_id' => $settled]);
    }

    /**
     * Settles a correction a person issued by hand and adopted (CorrectionAdoptions) against the refund that already paid
     * the customer: an aFina refund by its uuid, a refund sent back by hand as an external refund whose evidence is the
     * refund and the document. At most what is left to settle; a repeat finds its settlement.
     *
     * @param string $ledgerId the adopted correction in aFina's ledger
     * @param object $row the refund's row
     * @throws CorrectionException
     */
    public function settleAdopted(string $ledgerId, object $row, IssuedInvoice $issued): void
    {
        $day = Carbon::parse((string) $row->refunded_on)->toDateString();
        $manual = (bool) $row->manual;

        $this->ledger?->settle($ledgerId, $manual, $manual ? 'fakturoid-adopted-' . $issued->id : (string) $row->refund_id, (int) $row->amount_minor, (string) $row->currency, $day,
            $manual ? mb_substr('Refund ' . $row->fact_ref . ' sent back by hand, Fakturoid correction ' . $issued->number . ' (id ' . $issued->id . ')', 0, 191) : null);
    }

    /**
     * Signed tax base and VAT per VAT rate of the correction's lines, in minor units: gross prices split at the rate,
     * net prices taxed at it. An estimate held until the credit note is recorded, whose own total then counts.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, array{0: int, 1: int}>
     */
    public static function ledgerRates(array $lines, string $priceMode, string $currency): array
    {
        $rates = [];

        foreach ($lines as $line) {
            // The line's extended amount first: a unit price may carry more decimals than the currency.
            $amount = Decimal::minor((float) ($line['unit_price'] ?? 0) * (float) ($line['quantity'] ?? 1), $currency) ?? 0;
            $rate = (string) ($line['vat_rate'] ?? '0');
            $vat = (int) round($priceMode === self::GROSS ? $amount * (float) $rate / (100 + (float) $rate) : $amount * (float) $rate / 100);
            $base = $priceMode === self::GROSS ? $amount - $vat : $amount;
            $rates[$rate] = [($rates[$rate][0] ?? 0) + $base, ($rates[$rate][1] ?? 0) + $vat];
        }

        return $rates;
    }

    /**
     * Holds the correction in aFina's ledger before Fakturoid is asked; a refusal (more than is left, what is left
     * unknown, ...) is a review, and nothing is sent.
     *
     * @param array<string, array{0: int, 1: int}> $rates
     * @return array{id: string, key: string}|null null when the ledger cannot take what the package tells
     * @throws ReviewRequired CORRECTION_NOT_CORRECTABLE
     */
    private function reserve(OrderSnapshot $order, IssuedInvoice $issued, string $original, string $key, array $rates, string $reason, ?array $lines = null): ?array
    {
        try {
            return $this->ledger->reserve($original, $key, $issued->currency, $rates, $reason, $lines);
        } catch (\InvalidArgumentException) {
            // What the package told is not a correction the ledger takes: it is left out, the correction is not held back.
            return null;
        } catch (CorrectionException $e) {
            $code = $e->reason;

            throw new ReviewRequired(ReviewRequired::CORRECTION_NOT_CORRECTABLE, "aFina refuses the correction of Fakturoid invoice {$issued->number} ({$code}): {$e->getMessage()} No correction was issued.",
                SubjectResolver::orderKey($order), ['invoice_id' => $issued->id, 'reason' => $code]);
        }
    }

    /**
     * A correction Fakturoid's API cannot issue, as the invoice has one: reserved and blocked, so it stays due for a
     * person. One the ledger refuses (more than is left) is not held; the review stays CORRECTION_EXISTS either way.
     */
    private function blockSecond(OrderSnapshot $order, IssuedInvoice $issued, ?string $original, string $key, array $rates, string $reason, ?array $lines = null): void
    {
        try {
            $reserved = $original === null ? null : $this->reserve($order, $issued, $original, $key, $rates, $reason, $lines);
        } catch (ReviewRequired) {
            return;
        }

        if ($reserved !== null) {
            $this->ledger->block($reserved['id'], LedgerCorrections::SECOND_UNSUPPORTED);
        }
    }

    /** @return array<string, string> the ledger's id of the correction, or why it refused it (the credit note is issued all the same) */
    private function recordInLedger(string $original, string $key, string $currency, array $rates, string $documentId, ?string $issuedOn, string $reason, ?array $lines = null): array
    {
        try {
            return self::underLock($original, function () use ($original, $key, $currency, $rates, $documentId, $issuedOn, $reason, $lines): array {
                $done = $this->ledger->documented($original, $key, CorrectionAdoptions::NOT_DUE);

                // Recorded by the external route, or released: a person decided, nothing is recorded a second time.
                return $done !== null ? [$done->status === CorrectionRecord::ISSUED ? 'ledger_correction_id' : 'ledger_released' => $done->id]
                    : ['ledger_correction_id' => $this->ledger->record($original, $key, $currency, $rates, $documentId, $issuedOn, $reason, $lines)['id']];
            });
        } catch (CorrectionException|\InvalidArgumentException $e) {
            return ['ledger_error' => $e instanceof CorrectionException ? $e->reason : 'invalid'];
        }
    }

    /**
     * Runs $run while no other worker records or releases a correction of the original: a delivery and a person's
     * outcome of the same reservation come one after the other, and the second reads what the first did. The lock is the
     * ledger's own, on the original's row, and comes before any read: where a transaction keeps the view of its first read
     * (MySQL), a read made before it would hide from the ledger what others committed meanwhile.
     */
    public static function underLock(string $original, \Closure $run): mixed
    {
        return DB::connection()->transaction(static function (ConnectionInterface $db) use ($original, $run): mixed {
            $db->table('afina_documents')->where('uuid', $original)->lockForUpdate()->value('id');

            return $run();
        });
    }

    /**
     * The VAT rates of the invoice's lines with an amount, as Fakturoid writes them, leaving out only the rounding line
     * the package adds (its name, no rate or 0 %, within the tolerance). @return list<string>
     */
    public function rates(Connection $connection, array $invoice): array
    {
        $currency = (string) ($invoice['currency'] ?? '');
        $small = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
        $names = $this->settings->get($connection, 'rounding.line_name', []);
        $names = array_merge(is_array($names) ? array_values(array_filter($names, 'is_string')) : [], [Lang::get('line_rounding')]);
        $rates = [];

        foreach (is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [] as $line) {
            if (!is_array($line)) {
                continue;
            }

            $amount = Decimal::minor((float) ($line['quantity'] ?? 1) * (float) ($line['unit_price'] ?? 0), $currency) ?? 0;
            $rate = self::number((float) ($line['vat_rate'] ?? 0));
            $rounding = $rate === '0' && abs($amount) <= $small && in_array((string) ($line['name'] ?? ''), $names, true);

            if ($amount !== 0 && !$rounding) {
                $rates[$rate] = true;
            }
        }

        return array_map('strval', array_keys($rates));
    }

    /**
     * The refunded order lines, matched to the invoice's lines by the order line's name (Fakturoid's lines carry no
     * line key). A line key the order or the invoice does not know is a review, never a guess.
     *
     * @return list<array<string, mixed>>
     * @throws ReviewRequired REFUND_LINE_UNKNOWN, REFUND_LINE_AMBIGUOUS
     */
    private function namedLines(OrderSnapshot $order, ?OrderSnapshot $shopOrder, array $invoice, Refund $refund): array
    {
        $invoiceLines = array_values(array_filter(is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [], 'is_array'));
        $used = [];
        $out = [];

        foreach ($refund->lines as $refunded) {
            /** @var PaymentLine $refunded */
            $orderLine = null;

            foreach ($shopOrder?->lines ?? [] as $line) {
                if ($line->lineKey === $refunded->lineKey) {
                    $orderLine = $line;
                }
            }

            $candidates = [];

            foreach ($invoiceLines as $i => $line) {
                if (!isset($used[$i]) && $orderLine !== null && (string) ($line['name'] ?? '') === $orderLine->name) {
                    $candidates[$i] = self::number((float) ($line['vat_rate'] ?? 0));
                }
            }

            // Same-name lines at several rates: only the order line's own rate tells them apart, else a person decides.
            if (count(array_unique($candidates)) > 1) {
                $rate = MappingDomains::rate($orderLine->taxRate);
                $candidates = array_filter($candidates, static fn (string $r) => $r === $rate);

                if ($candidates === []) {
                    throw new ReviewRequired(ReviewRequired::REFUND_LINE_AMBIGUOUS, "The refund names order line {$refunded->lineKey}, which matches several lines at different VAT rates on Fakturoid invoice {$invoice['number']}; no correction was issued.",
                        SubjectResolver::orderKey($order), ['invoice_id' => (int) $invoice['id'], 'line_key' => substr($refunded->lineKey, 0, 64)]);
                }
            }

            $match = array_key_first($candidates);

            if ($match === null) {
                throw new ReviewRequired(ReviewRequired::REFUND_LINE_UNKNOWN, "The refund names order line {$refunded->lineKey}, which is not found on Fakturoid invoice {$invoice['number']}; no correction was issued.",
                    SubjectResolver::orderKey($order), ['invoice_id' => (int) $invoice['id'], 'line_key' => substr($refunded->lineKey, 0, 64)]);
            }

            $used[$match] = true;
            $quantity = $refunded->quantity !== null && is_numeric($refunded->quantity) && (float) $refunded->quantity > 0 ? (float) $refunded->quantity : 1.0;
            $unit = $refunded->amountMinor / $quantity;

            // A unit price that is not a whole minor amount is refunded as one line of the whole amount.
            if (abs($unit - round($unit)) > 1e-9) {
                $quantity = 1.0;
            }

            $out[] = self::line((string) $invoiceLines[$match]['name'], -$quantity, new Money((int) round($refunded->amountMinor / $quantity), $refund->money->currency),
                self::number((float) ($invoiceLines[$match]['vat_rate'] ?? 0)), $invoiceLines[$match]['unit_name'] ?? null) + ['gross_minor' => $refunded->amountMinor];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function line(string $name, float $quantity, Money $unitGross, string $rate, mixed $unitName = null): array
    {
        return array_filter(['name' => $name, 'quantity' => self::number($quantity), 'unit_name' => is_string($unitName) && $unitName !== '' ? $unitName : null,
            'unit_price' => $unitGross->toDecimalString(), 'vat_rate' => $rate], static fn ($v) => $v !== null);
    }

    /** A plain decimal string without trailing zeros: `-1`, `2.5`, `21`. */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /** Whether the document is paid back in full. */
    private static function settled(array $document): bool
    {
        return ($document['status'] ?? null) === 'paid' || abs((float) ($document['remaining_amount'] ?? 0)) < 0.005;
    }

    /** The id of the document's last payment, of `$day` when given. */
    private static function paymentOn(array $document, ?string $day): ?int
    {
        $found = null;

        foreach (is_array($document['payments'] ?? null) ? $document['payments'] : [] as $payment) {
            if (is_array($payment) && (int) ($payment['id'] ?? 0) > 0 && ($day === null || ($payment['paid_on'] ?? null) === $day)) {
                $found = (int) $payment['id'];
            }
        }

        return $found;
    }

    private function label(Connection $connection, string $key, ?string $lang, string $fallback): string
    {
        $texts = $this->settings->get($connection, $key, []);
        $texts = is_array($texts) ? array_filter($texts, static fn ($t) => is_string($t) && trim($t) !== '') : [];
        $lang = $lang === null ? '' : strtolower(trim($lang));

        return (string) ($texts[$lang] ?? $texts['en'] ?? ($texts === [] ? Lang::get($fallback) : reset($texts)));
    }

    private static function country(Connection $connection): string
    {
        return strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''));
    }

    private static function exists(OrderSnapshot $order, IssuedInvoice $invoice, ?int $correctionId): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::CORRECTION_EXISTS, "Fakturoid invoice {$invoice->number} has a correction already; one invoice takes one correction, so no other was issued.",
            SubjectResolver::orderKey($order), array_filter(['invoice_id' => $invoice->id, 'correction_id' => $correctionId]));
    }
}
