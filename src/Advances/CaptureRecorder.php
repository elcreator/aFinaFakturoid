<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionResult;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Inbound\DocumentSync;
use Elcreator\aFinaFakturoid\Inbound\InboundTarget;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\Buyer;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Payments met on the package's proformas (spec §11.5, §12.3), after a fresh detail read of the proforma (the job
 * `fakturoid.inbound`, never a row of the poller's index):
 *
 * - **Advances.** Every payment gets its row in `fakturoid_advances`: the package's own (bound to a payment intent,
 *   its Finance payment the gateway capture) and others. Each row follows its tax document (Fakturoid's
 *   `tax_document_id`, not K44) and the final invoice; the deadline is Advances::dueOn().
 * - **Capture of a bank payment.** A payment of class `foreign` (PaymentIntents::classify(), again under the intent
 *   lock inside the capture's transaction; never `pending` or `ambiguous`) is recorded in aFina Finance through
 *   InternalPayments as source `fakturoid`, reference `fakturoid:<account>:payment:<payment id>`, method
 *   `bank_transfer`, on the day `paid_on` (capturedAt(), which also says when a payment waits for its day). In that transaction, under the proforma's lock:
 *   the reference `fakturoid/payment` → Finance payment, the row (with the ledger kind fixed at capture) and a wake
 *   of deliveries parked on the order.
 * - **Held, never guessed.** Each doubt holds the capture under a review and in the row: the proforma's hold gate
 *   (ProformaExporter::holdFor()), attribution (one reference of the proforma, the custom_id of its intent), the
 *   order (known, not cancelled or deleted, same environment and currency), the payment (amount, a `paid_on` not in
 *   the future), Finance (bound; the order's payments readable in its currency) and the sum: Finance's payments of
 *   the order plus this one above max(order total, proforma total) is POSSIBLE_DUPLICATE_PAYMENT. A person resolving
 *   that review lets this money in; dismissing any hold means it is never captured. Other holds pass once their cause
 *   is gone. AdvanceDeadlines reads held rows again every hour.
 * - **Repeat.** A captured payment met again is nothing; with another amount or day it is PAYMENT_CHANGED, and gone
 *   from the proforma PAYMENT_REMOVED, once each: Finance is never changed or reversed from here (KR-17). Another day
 *   alone is asked about by aFina's ledger where it does that (0.1.86+, asksDay()) and has been told the day: then there
 *   is no PAYMENT_CHANGED, one open about the day only closes, and the final invoice waits for aFina's answer (dayWaits()).
 * - **External money ledger** (aFina with ExternalMoneyLedger, ACC-07). A bank payment that passes the holds above is
 *   reported to the ledger (source `fakturoid`, organization = the account, remote id = the payment id) instead of
 *   being captured here: the ledger adopts it once for the order the proforma is bound to (a part of what is open by
 *   itself, an excess or anything unclear in its review `external_money`, which replaces POSSIBLE_DUPLICATE_PAYMENT)
 *   and the row follows what it decided, read again on every pass. A changed amount is reported again (a corrected
 *   event), a removed payment is withdrawn as reversed (again on later passes while Finance refuses) and a restored one reported again, next to PAYMENT_CHANGED
 *   (not for the day alone, see Repeat) and PAYMENT_REMOVED, which still park the final invoice. A held row the ledger knows is read there first (find(),
 *   aFina 0.1.84+): adopted it is captured, declined not captured, and while its review is open a package hold waits
 *   (its open review closes); a dismissed package hold then decides nothing, as the ledger's review does.
 * - **Captures made before the ledger** (no `ledger_movement`, or a capture reference that names the Finance payment)
 *   are imported once as adopted for that payment (adoptExisting(), aFina 0.1.84+) and then follow the ledger like any
 *   other. On an older kernel, or while the ledger refuses the import, they keep the path above and are never
 *   reported: the ledger cannot tell those captures (`fakturoid:<account>:payment:<id>`) from new money. One removed
 *   before that import existed is imported and withdrawn by importRemoved(), unless a person settled its removal.
 */
final class CaptureRecorder
{
    public const SOURCE = 'fakturoid';
    public const METHOD = 'bank_transfer';

    private const TIME = 'Y-m-d\TH:i:s.v\Z';

    public const PAYMENT_NOT_CAPTURED = 'PAYMENT_NOT_CAPTURED';
    public const FINANCE_MISSING = 'FINANCE_MISSING';

    /** importRemoved(): the ledger took the payment as adopted and as reversed after it. */
    public const WITHDRAWN = 'withdrawn';
    /** importRemoved(): the ledger refused one of the two; nothing was written. */
    public const REFUSED = 'refused';

    private const ACCEPTED = 'accepted';

    /** Holds a person may let through by resolving the review; every other hold passes only once its cause is gone. */
    private const ACCEPTABLE = ['duplicate'];

    /** Whether the ledger's table keeps the reported day; only a yes is remembered. */
    private bool $dated = false;

    /**
     * @param \Closure(): ?InternalPayments $finance aFina Finance, null when it is not installed
     * @param \Closure(OrderSnapshot): ?list<PaymentRecord> $financePayments the order's Finance payments, null when not all are read
     * @param \Closure(Connection, int, int): void|null $taxDocuments queues the tax document of a payment (proforma id, payment id)
     * @param \Closure(Connection, string, string, string): void|null $finalInvoice queues the final invoice (order source, local id, date of supply)
     * @param \Closure(): ?object|null $ledger aFina's ExternalMoneyLedger, null on a kernel without it (bank payments are captured here)
     */
    public function __construct(
        private readonly Advances $advances,
        private readonly PaymentIntents $intents,
        private readonly ReviewQueue $reviews,
        private readonly ProformaExporter $proformas,
        private readonly OrderReader $orders,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly \Closure $finance,
        private readonly \Closure $financePayments,
        private readonly ?\Closure $taxDocuments = null,
        private readonly ?\Closure $finalInvoice = null,
        private readonly ?\Closure $ledger = null,
    ) {
    }

    public static function reference(Connection $connection, int $paymentId): string
    {
        return self::SOURCE . ':' . $connection->accountKey() . ':payment:' . $paymentId;
    }

    /** The reference from a Fakturoid payment to the Finance payment its capture made. */
    public static function captureQuery(Connection $connection, InboundTarget $target, int $paymentId): ReferenceQuery
    {
        return new ReferenceQuery(OrderReferences::PROVIDER, 'payment', 'finance_payment', 'fakturoid-payment:' . $paymentId, $connection->id(),
            $connection->environment(), $target->orderSource, 'capture');
    }

    /**
     * @param array<string, mixed> $invoice the proforma as a detail read answered it just now
     * @return array<string, mixed> what happened, by payment id
     * @throws FakturoidException from the hold gate's comparison (rate limit, outage): the job retries
     */
    public function record(Connection $connection, InboundTarget $target, array $invoice, FakturoidClient $client): array
    {
        if ($target->role !== OrderReferences::ROLE_PROFORMA || !is_array($invoice['payments'] ?? null)) {
            return ['skipped' => 'not_a_proforma_detail'];
        }

        $currency = is_string($invoice['currency'] ?? null) ? strtoupper($invoice['currency']) : '';
        $payments = self::payments($invoice['payments'], $currency);
        $rows = self::keyed($this->advances->forProforma($connection->id(), $target->invoiceId));
        $receipt = ['proforma_id' => $target->invoiceId, 'captured' => [], 'held' => [], 'reviews' => []];
        $candidates = array_filter($payments, static fn (array $p) => !isset($rows[$p['id']]) || $rows[$p['id']]->capture_status === Advances::HELD);
        $context = $candidates === [] ? null : $this->context($connection, $target, $invoice, $client, $currency);
        $ledger = $this->ledger === null ? null : ($this->ledger)();
        $ledger = $ledger instanceof ExternalMoneyLedger ? $ledger : null;

        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $target, $invoice, $currency, $payments, $context, $receipt, $ledger): array {
            // What an import of a capture made before the ledger names (it needs no read of the order).
            $proforma = ['total' => $currency === '' ? null : Decimal::minor($invoice['total'] ?? null, $currency), 'label' => self::label($invoice)];
            Locks::hold($db, DocumentSync::lockName($target));
            $rows = self::keyed($this->advances->forProforma($connection->id(), $target->invoiceId, $db));
            $classes = $this->classify($connection, $target, $currency, $payments);
            $terms = $this->terms($connection, $target);
            $scenario = AdvanceScenario::fromTerms($terms)?->scenario;
            $finalIssued = ($invoice['status'] ?? null) === 'paid' && (int) ($invoice['related_id'] ?? 0) > 0;
            $vatPayer = AccountSnapshots::vatPayer($connection);
            // Kept as last known when the order cannot be read now.
            $business = $context['order'] ?? null;
            $business = $business === null ? [] : ['business_buyer' => (int) Buyer::isBusiness($business)];
            $finance = null;
            $sum = null;
            $wake = false;
            // Review items to close, closed after the loop: a close wakes, and a later capture publishes, which must come first.
            $closes = [];

            foreach ($payments as $payment) {
                $row = $rows[$payment['id']] ?? null;
                $status = Advances::statusFor($vatPayer, $scenario, $payment['tax_document_id'], $finalIssued, $row?->status);
                $common = ['status' => $status, 'tax_document_id' => $payment['tax_document_id'], 'scenario' => $scenario] + $business;

                if (in_array($payment['id'], $classes['own'], true)) {
                    if ($row === null) {
                        $this->insert($db, $connection, $target, $payment, $currency, $common + ['origin' => Advances::OWN,
                            'capture_ref' => $this->intents->financePaymentOf($connection->id(), $target->invoiceId, $payment['id']), 'capture_status' => Advances::CAPTURED]);
                        $receipt['own'][] = $payment['id'];
                        // Its money and perhaps its tax document are in now: a final invoice waiting on the order may go on.
                        $wake = true;
                        $this->queueTaxDocument($connection, $target, $scenario, $status, $payment);
                    } else {
                        $wake = $this->refresh($db, $row, $common, $connection, $target, $scenario, $payment, $closes) || $wake;
                    }

                    continue;
                }

                // A removed payment back in Fakturoid: captured again, its removal closed; other values than captured
                // follow the PAYMENT_CHANGED rule below. Deliveries waiting on the order may go on.
                if ($row !== null && $row->capture_status === Advances::REMOVED) {
                    $this->advances->update($db, (int) $row->id, ['capture_status' => Advances::CAPTURED, 'hold_reason' => null]);
                    $removed = $this->reviews->findOpen($connection->id(), ReviewRequired::PAYMENT_REMOVED, 'fakturoid_payment:' . $payment['id']);

                    if ($removed !== null) {
                        $closes[$removed->id] = 'The payment is back in Fakturoid.';
                    }

                    $row = $this->advances->find($connection->id(), $payment['id'], $db);
                    $receipt['restored'][] = $payment['id'];
                    $wake = true;
                }

                // Marked not captured by a dismissed package hold before the package read the ledger: adopted there, Finance
                // holds the money and the row says captured; still in its review, the row waits for it again.
                if ($ledger !== null && $row !== null && $row->capture_status === Advances::NOT_CAPTURED && $row->ledger_movement !== null) {
                    $repaired = $this->decided($db, $ledger, $connection, $target, $row, $payment, $currency, $common, $closes);

                    if ($repaired === Advances::HELD) {
                        $this->advances->update($db, (int) $row->id, ['capture_status' => Advances::HELD, 'hold_reason' => 'external_money']);
                    }

                    if ($repaired === Advances::CAPTURED) {
                        $receipt['captured'][] = $payment['id'];
                        $wake = true;
                        $this->queueTaxDocument($connection, $target, $scenario, $status, $payment);
                    }

                    $row = $this->advances->find($connection->id(), $payment['id'], $db);
                }

                if ($row !== null && $row->capture_status !== Advances::HELD) {
                    if ($ledger !== null && $row->ledger_movement === null) {
                        $row = $this->import($db, $ledger, $connection, $target, $row, $payment, $proforma, $receipt);
                    }

                    $reported = $ledger !== null && $row->ledger_movement !== null && $row->capture_status === Advances::CAPTURED
                        ? $this->report($db, $ledger, $connection, $row, $payment, $currency, $receipt) : null;
                    // After the report: only a day the ledger was told is left to it.
                    $asked = $this->asksDay($reported, $row, $payment, $currency);

                    if ($asked) {
                        $closes += $this->dayReview($connection, $payment['id']);
                        // Answered or set back: a final invoice waiting on the order for the answer may go on.
                        $wake = $wake || ($reported->code === null && self::dayChanged($row, $payment));
                    }

                    $changed = Advances::shown($payment['amount_minor'], $payment['paid_on']);

                    if ($asked) {
                        // The day told last, also the recorded one set back: the poller need not read it again.
                        if (self::dayChanged($row, $payment)) {
                            $this->advances->update($db, (int) $row->id, ['held_fingerprint' => $changed, 'hold_review_id' => null]);
                        }
                    } elseif ($row->origin === Advances::BANK && $row->capture_status === Advances::CAPTURED && $row->held_fingerprint !== $changed
                        && ((int) $row->amount_minor !== $payment['amount_minor'] || substr((string) $row->received_on, 0, 10) !== $payment['paid_on'])) {
                        // Once per new amount or day: Finance keeps what was captured.
                        $item = $this->raise($connection, $target, ReviewRequired::PAYMENT_CHANGED, $payment, ['captured_minor' => (int) $row->amount_minor]);
                        $this->advances->update($db, (int) $row->id, ['held_fingerprint' => $changed, 'hold_review_id' => $item->id]);
                        $receipt['reviews'][] = $item->code;
                    }

                    $wake = $this->refresh($db, $row, $common, $connection, $target, $scenario, $payment, $closes) || $wake;

                    continue;
                }

                if (!in_array($payment['id'], $classes['foreign'], true)) {
                    // Pending or ambiguous: perhaps the package's own payment, so never money of its own.
                    continue;
                }

                // What the ledger decided on a row it knows comes before any hold of the package.
                $decided = $ledger === null || $row === null ? null : $this->decided($db, $ledger, $connection, $target, $row, $payment, $currency, $common, $closes);

                if ($decided === Advances::CAPTURED) {
                    $this->report($db, $ledger, $connection, $this->advances->find($connection->id(), $payment['id'], $db), $payment, $currency, $receipt);
                    $receipt['captured'][] = $payment['id'];
                    $wake = true;
                    $this->queueTaxDocument($connection, $target, $scenario, $status, $payment);

                    continue;
                }

                if ($decided === Advances::NOT_CAPTURED) {
                    $receipt['not_captured'][] = $payment['id'];

                    continue;
                }

                // Dismissed by a person: never captured, even when the cause of the hold is gone meanwhile.
                if ($decided === null && $row !== null && $row->hold_reason !== 'proforma_held' && $row->hold_review_id !== null
                    && $this->reviews->find((int) $row->hold_review_id)?->status === ReviewItem::DISMISSED) {
                    $this->advances->update($db, (int) $row->id, ['capture_status' => Advances::NOT_CAPTURED]);
                    $receipt['not_captured'][] = $payment['id'];

                    continue;
                }

                // Captured before the ledger (its capture reference is there): reporting it would count the money twice.
                if ($ledger !== null && ($legacy = $this->references->find(self::captureQuery($connection, $target, $payment['id']))) !== null) {
                    $values = $common + ['origin' => Advances::BANK, 'capture_ref' => (string) ($legacy->metadata['finance_payment_id'] ?? ''), 'capture_status' => Advances::CAPTURED,
                        'hold_reason' => null] + $this->money($connection, $payment, $currency);

                    if ($row === null) {
                        $this->insert($db, $connection, $target, $payment, $currency, $values);
                    } else {
                        $this->advances->update($db, (int) $row->id, $values);
                    }

                    $receipt['already_captured'][] = $payment['id'];
                    $imported = $this->import($db, $ledger, $connection, $target, $this->advances->find($connection->id(), $payment['id'], $db), $payment, $proforma, $receipt);

                    if ($imported->ledger_movement !== null) {
                        $this->report($db, $ledger, $connection, $imported, $payment, $currency, $receipt);
                    }

                    // A row recreated or released from a hold: its money is in now, as after a capture of this pass.
                    if ($row === null || $row->capture_status !== Advances::CAPTURED) {
                        $wake = true;
                        $this->queueTaxDocument($connection, $target, $scenario, $status, $payment);
                    }

                    continue;
                }

                $finance ??= $context === null ? null : $this->financeState($context);
                $blocker = $this->blocker($connection, $currency, $payment, $context, $finance, $sum, $ledger !== null);

                // The ledger's review is open: a hold of the package (a cancelled order, say) waits for its decision
                // instead of asking a second question; the next pass reads that decision.
                if ($decided === Advances::HELD && $blocker !== null) {
                    $this->handOver($row, $closes);
                    $this->advances->update($db, (int) $row->id, $common + ['hold_reason' => 'external_money', 'hold_review_id' => null, 'held_fingerprint' => null]
                        + $this->money($connection, $payment, $currency, $row));
                    $receipt['held'][] = $payment['id'];

                    continue;
                }

                $outcome = $this->gate($db, $connection, $target, $row, $payment, $currency, $common, $blocker);

                if ($outcome !== null) {
                    $receipt[$outcome === Advances::NOT_CAPTURED ? 'not_captured' : 'held'][] = $payment['id'];

                    continue;
                }

                // The day has not begun for aFina: Finance refuses a time ahead, and an earlier one would be another day than
                // the ledger is told later. No review: the hourly pass records it.
                if ($this->capturedAt($connection, $payment['paid_on']) === null) {
                    // In the ledger's review already: that decision keeps it.
                    if ($decided !== Advances::HELD) {
                        $this->wait($db, $connection, $target, $row, $payment, $currency, $common, $closes);
                    }

                    $receipt['held'][] = $payment['id'];

                    continue;
                }

                $captured = $ledger === null ? null : $this->adopt($db, $ledger, $connection, $target, $context, $row, $payment, $currency, $common, $finance, $sum, $closes, $receipt);

                // Before aFina's migrations made the ledger's tables (then for the rest of the pass too): the duplicate
                // check the ledger would have made applies again before a direct capture.
                if ($captured === null && $ledger !== null) {
                    $ledger = null;
                    $outcome = $this->gate($db, $connection, $target, $row, $payment, $currency, $common,
                        $this->blocker($connection, $currency, $payment, $context, $finance, $sum));

                    if ($outcome !== null) {
                        $receipt[$outcome === Advances::NOT_CAPTURED ? 'not_captured' : 'held'][] = $payment['id'];

                        continue;
                    }
                }

                $captured ??= $this->capture($db, $connection, $target, $context, $row, $payment, $currency, $common, $finance, $sum);

                if (is_string($captured)) {
                    $receipt[$captured === Advances::NOT_CAPTURED ? 'not_captured' : 'held'][] = $payment['id'];

                    continue;
                }

                $receipt['captured'][] = $payment['id'];
                $wake = true;
                $this->queueTaxDocument($connection, $target, $scenario, $status, $payment);
            }

            foreach ($rows as $id => $row) {
                if (isset($payments[$id]) || $row->origin !== Advances::BANK) {
                    continue;
                }

                // Captured before the ledger and gone now: imported first, so the removal is withdrawn like any other. An
                // import the ledger refused (or could not be asked) is asked again on later passes, as a pending withdrawal.
                $unimported = false;

                if ($ledger !== null && $row->ledger_movement === null && ($row->capture_status === Advances::CAPTURED
                    || ($row->capture_status === Advances::REMOVED && $row->hold_reason === Advances::WITHDRAW_PENDING))) {
                    $row = $this->import($db, $ledger, $connection, $target, $row, ['id' => $id, 'variable_symbol' => null], $proforma, $receipt);
                    // Only a kernel that can import retries it: on an older one the retry would never end.
                    $unimported = $row->ledger_movement === null && method_exists($ledger, 'adoptExisting');
                }

                // Gone from the proforma Fakturoid answered just now: the ledger keeps it as reversed (an open choice closes).
                // A withdrawal the ledger refused, or could not be asked (unavailable), is asked again on later passes.
                $withdraw = $row->ledger_movement !== null && (in_array($row->capture_status, [Advances::CAPTURED, Advances::HELD], true)
                    || ($row->capture_status === Advances::REMOVED && $row->hold_reason === Advances::WITHDRAW_PENDING));
                $withdrawn = !$withdraw || ($ledger !== null && $this->withdraw($db, $ledger, $connection, $id, $receipt));

                if ($row->capture_status === Advances::REMOVED && $withdraw && $withdrawn) {
                    $this->advances->update($db, (int) $row->id, ['hold_reason' => null]);
                }

                if ($row->capture_status === Advances::CAPTURED) {
                    $this->advances->update($db, (int) $row->id, ['capture_status' => Advances::REMOVED] + ($withdrawn && !$unimported ? [] : ['hold_reason' => Advances::WITHDRAW_PENDING]));
                    $receipt['reviews'][] = $this->raise($connection, $target, ReviewRequired::PAYMENT_REMOVED, ['id' => $id, 'amount_minor' => (int) $row->amount_minor,
                        'paid_on' => substr((string) $row->received_on, 0, 10)], ['finance_payment_id' => $row->capture_ref])->code;
                }
            }

            // Reviews the operator closed while the pass waited for the lock are not closed here: the pass reports them.
            $skipped = array_values(array_diff(array_keys($closes), $this->reviews->resolveAll($closes, 'afinafakturoid')));
            sort($skipped);

            if ($skipped !== []) {
                $receipt['skipped_closed'] = $skipped;
            }

            if ($wake) {
                Parking::wakeKey($db, Subject::of(self::orderSubject($target))->key(), Carbon::now());
            }

            // on_full_payment: the paid proforma whose every payment has its tax document is settled by its final
            // invoice, dated by the last payment; FinalInvoices checks everything again.
            $dates = array_filter(array_column($payments, 'paid_on'));

            if ($this->finalInvoice !== null && $scenario === AdvanceScenario::TAX_DOCUMENT && ($invoice['status'] ?? null) === 'paid' && $payments !== []
                && count($dates) === count($payments) && array_filter($payments, static fn (array $p) => $p['tax_document_id'] === null) === []
                && FinalInvoices::trigger($connection, $this->settings) === FinalInvoices::ON_FULL_PAYMENT) {
                ($this->finalInvoice)($connection, $target->orderSource, $target->orderLocalId, max($dates));
                $receipt['final_queued'] = true;
            }

            return array_filter($receipt, static fn ($v) => $v !== []);
        });
    }

    /** Whether aFina's ledger is here and can import a capture made before it (aFina 0.1.84+). */
    public function importsExisting(): bool
    {
        $ledger = $this->ledger === null ? null : ($this->ledger)();

        return $ledger instanceof ExternalMoneyLedger && method_exists($ledger, 'adoptExisting');
    }

    /**
     * A bank payment captured and removed in Fakturoid before its import existed: imported as adopted for its own
     * capture and withdrawn as reversed in one transaction, so aFina's review asks a person about the money Finance
     * still holds. Nothing is refunded and PAYMENT_REMOVED is not raised again. A payment whose PAYMENT_REMOVED a person
     * closed is settled and left alone. The removal is the one Fakturoid showed when the row was marked; it is asked
     * nothing here.
     *
     * @param string|null $code set to aFina's code when it refused (EXTERNAL_MONEY_EXISTING_*, `finance_refused`)
     * @return string|null WITHDRAWN, REFUSED, or null when there is nothing to do
     */
    public function importRemoved(Connection $connection, int $paymentId, ?string &$code = null): ?string
    {
        $code = null;

        if (!$this->importsExisting()) {
            return null;
        }

        $ledger = ($this->ledger)();

        try {
            return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $paymentId, $ledger, &$code): ?string {
                $proformaId = $this->advances->find($connection->id(), $paymentId, $db)?->proforma_id;

                if ($proformaId === null) {
                    return null;
                }

                Locks::hold($db, DocumentSync::LOCK . $connection->id() . ':' . $proformaId);
                $row = $this->advances->findRemovedUnimported($connection->id(), $paymentId, $db);
                $subject = 'fakturoid_payment:' . $paymentId;

                if ($row === null || ($this->reviews->findOpen($connection->id(), ReviewRequired::PAYMENT_REMOVED, $subject) === null
                    && $this->reviews->exists($connection->id(), ReviewRequired::PAYMENT_REMOVED, $subject))) {
                    return null;
                }

                $target = new InboundTarget($connection->id(), $connection->environment(), (int) $row->proforma_id, OrderReferences::ROLE_PROFORMA,
                    (string) $row->commerce_source, (string) $row->order_local_id, null, null);
                $receipt = [];
                $row = $this->import($db, $ledger, $connection, $target, $row, ['id' => $paymentId, 'variable_symbol' => null], ['total' => null, 'label' => ''], $receipt);

                if ($row->ledger_movement === null) {
                    $code = $receipt['ledger_import_refused'][$paymentId] ?? null;

                    return self::REFUSED;
                }

                $this->reverse($ledger, $connection, $paymentId);

                return self::WITHDRAWN;
            });
        } catch (FinanceException) {
            // The withdrawal was refused: the import is rolled back with it, and both are tried again.
            $code = 'finance_refused';

            return self::REFUSED;
        }
    }

    /** @return array{source: string, entity_type: string, entity_id: string} */
    public static function orderSubject(InboundTarget $target): array
    {
        return ['source' => $target->orderSource, 'entity_type' => 'order', 'entity_id' => $target->orderLocalId];
    }

    /**
     * What is read before the lock (the order port, the hold gate, which may call Fakturoid): the order and why it is
     * refused, the attribution, the gate.
     *
     * @return array<string, mixed>
     */
    private function context(Connection $connection, InboundTarget $target, array $invoice, FakturoidClient $client, string $currency): array
    {
        $context = ['order' => null, 'refused' => null, 'attribution' => null, 'gate' => null, 'proforma_total' => null,
            'label' => self::label($invoice)];
        $context['proforma_total'] = $currency === '' ? null : Decimal::minor($invoice['total'] ?? null, $currency);
        $proformas = array_filter($this->references->reverse(new ExternalIdentity(OrderReferences::PROVIDER, OrderReferences::ENTITY, (string) $target->invoiceId,
            $connection->id(), $connection->environment())), static fn ($r) => $r->local->role === OrderReferences::ROLE_PROFORMA && $r->local->localType === 'order');
        try {
            $intent = $this->proformas->findRecoverable($target->orderLocalId, $target->orderSource, $connection->id());
        } catch (ReviewRequired) {
            // PROFORMA_AMBIGUOUS: held for a person like any unclear attribution.
            $intent = null;
        }

        if (count($proformas) !== 1 || $intent === null || $intent->connectionId !== $connection->id()
            || !is_string($invoice['custom_id'] ?? null) || $invoice['custom_id'] !== $intent->customId) {
            $context['attribution'] = count($proformas) !== 1 ? 'references' : 'custom_id';

            return $context;
        }

        try {
            $snapshot = $this->orders->snapshot($target->orderLocalId);

            if ($snapshot->source !== $target->orderSource) {
                throw new OrderRefused(OrderRefused::ORDER_NOT_FOUND, 'Another order source answered.');
            }

            $context['order'] = $snapshot;
            $this->orders->read($connection, $snapshot->localId);
        } catch (OrderRefused $e) {
            $context['refused'] = strtolower($e->errorCode);
        }

        if ($context['order'] !== null && $context['refused'] === null) {
            $context['gate'] = $this->proformas->holdFor($connection, $context['order'], $client, $this->orders);
        }

        return $context;
    }

    /**
     * Finance as the capture needs it: the service, and the order's net captured sum in its currency (null when not
     * all records are read or one is in another currency).
     *
     * @return array{service: ?InternalPayments, sum: ?int, total: ?int}
     */
    private function financeState(array $context): array
    {
        $order = $context['order'];
        $service = ($this->finance)();

        if ($order === null || $service === null) {
            return ['service' => $service, 'sum' => null, 'total' => null];
        }

        $records = ($this->financePayments)($order);
        $sum = $records === null ? null : 0;

        foreach ($records ?? [] as $record) {
            if (strtoupper($record->currency) !== strtoupper($order->currency)) {
                $sum = null;

                break;
            }

            $sum += max(0, $record->capturedMinor - $record->refundedMinor);
        }

        $total = $order->total;

        return ['service' => $service, 'sum' => $sum,
            'total' => strtoupper($total->currency) === strtoupper($order->currency) && $total->amount_minor > 0 ? $total->amount_minor : null];
    }

    /**
     * Why the payment cannot be captured now, null when nothing stops it. $ledger: the ledger weighs it against what is open.
     *
     * @return array{reason: string, code: string, review_id?: int, details: array<string, mixed>}|null
     */
    private function blocker(Connection $connection, string $currency, array $payment, ?array $context, ?array $finance, ?int &$sum, bool $ledger = false): ?array
    {
        $hold = static fn (string $reason, array $details = [], string $code = self::PAYMENT_NOT_CAPTURED): array => ['reason' => $reason, 'code' => $code, 'details' => $details];
        $today = $this->clock->now()->setTimezone(new \DateTimeZone((string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague')))->format('Y-m-d');
        // A day begun in Fakturoid's zone or at the website is no mistake; one not begun at the website waits (capturedAt()).
        $today = class_exists(SiteDay::class) ? max($today, SiteDay::today()) : $today;

        return match (true) {
            $context === null || $context['attribution'] !== null => $hold('attribution', ['why' => $context['attribution'] ?? 'unknown']),
            $payment['amount_minor'] === null || $payment['amount_minor'] <= 0 => $hold('amount_unknown'),
            $payment['paid_on'] === null || $payment['paid_on'] > $today => $hold('date_invalid'),
            $context['refused'] !== null => $hold('order_refused', ['order_state' => $context['refused']]),
            $context['order'] === null => $hold('order_unknown'),
            $currency === '' || strtoupper($context['order']->currency) !== $currency => $hold('currency_mismatch', ['currency' => $currency]),
            $context['gate'] !== null => ['reason' => 'proforma_held', 'code' => ReviewRequired::PROFORMA_ORDER_CHANGED, 'review_id' => (int) $context['gate']['review_id'],
                'details' => ['fields' => $context['gate']['fields']]],
            $finance === null || $finance['service'] === null => $hold('finance_missing', [], self::FINANCE_MISSING),
            ($sum ??= $finance['sum']) === null || $finance['total'] === null || $context['proforma_total'] === null => $hold('payments_unknown'),
            // With the ledger, money beyond what the order owes is its review EXTERNAL_MONEY_EXCESS.
            !$ledger && $sum + $payment['amount_minor'] > max($finance['total'], $context['proforma_total']) => $hold('duplicate', ['captured_minor' => $sum,
                'total_minor' => $finance['total'], 'proforma_total_minor' => $context['proforma_total']], ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT),
            default => null,
        };
    }

    /** Whether a person let this very hold through: resolved its review (only where that may decide it). */
    private function accepted(?object $row, array $hold, array $payment): bool
    {
        return $row !== null && in_array($hold['reason'], self::ACCEPTABLE, true) && $row->accepted_fingerprint !== null
            && $row->accepted_fingerprint === self::fingerprint($hold, $payment);
    }

    /**
     * Applies a blocker: null when nothing stops the capture (or a person let it through; $row is read again), else
     * the outcome of the hold.
     */
    private function gate(ConnectionInterface $db, Connection $connection, InboundTarget $target, ?object &$row, array $payment, string $currency, array $common, ?array $hold): ?string
    {
        if ($hold === null || $this->accepted($row, $hold, $payment)) {
            return null;
        }

        $outcome = $this->hold($db, $connection, $target, $row, $payment, $currency, $common, $hold);

        if ($outcome !== self::ACCEPTED) {
            return $outcome;
        }

        $row = $this->advances->find($connection->id(), $payment['id'], $db);

        return null;
    }

    /**
     * Holds the payment under its review. A closed review of the same hold is final when dismissed; resolved, it lets
     * an ACCEPTABLE hold through (answers ACCEPTED) and leaves any other held until its cause is gone.
     */
    private function hold(ConnectionInterface $db, Connection $connection, InboundTarget $target, ?object $row, array $payment, string $currency, array $common, array $hold): string
    {
        $fingerprint = self::fingerprint($hold, $payment);

        if ($row === null) {
            $this->insert($db, $connection, $target, $payment, $currency, $common + ['origin' => Advances::BANK, 'capture_status' => Advances::HELD]);
            $row = $this->advances->find($connection->id(), $payment['id'], $db);
        }

        $values = $common + ['hold_reason' => $hold['reason']] + $this->money($connection, $payment, $currency);

        if ($hold['reason'] === 'proforma_held') {
            // The proforma's own gate keeps that review and decides when it passes.
            $this->advances->update($db, (int) $row->id, $values + ['hold_review_id' => $hold['review_id'], 'held_fingerprint' => $fingerprint]);

            return Advances::HELD;
        }

        $review = $row->hold_review_id === null ? null : $this->reviews->find((int) $row->hold_review_id);

        if ($review !== null && $row->held_fingerprint === $fingerprint) {
            if ($review->status === ReviewItem::DISMISSED) {
                $this->advances->update($db, (int) $row->id, $values + ['capture_status' => Advances::NOT_CAPTURED]);

                return Advances::NOT_CAPTURED;
            }

            if ($review->status === ReviewItem::RESOLVED && in_array($hold['reason'], self::ACCEPTABLE, true)) {
                $this->advances->update($db, (int) $row->id, ['accepted_fingerprint' => $fingerprint]);

                return self::ACCEPTED;
            }

            return Advances::HELD;
        }

        $item = $this->raise($connection, $target, $hold['code'], $payment, ['reason' => $hold['reason']] + $hold['details']);
        $this->advances->update($db, (int) $row->id, $values + ['hold_review_id' => $item->id, 'held_fingerprint' => $fingerprint]);

        return Advances::HELD;
    }

    /**
     * The capture itself, inside the caller's transaction. Answers the Finance payment id, or the hold reason when
     * Finance refused it (the refusal holds the payment for a person).
     */
    private function capture(ConnectionInterface $db, Connection $connection, InboundTarget $target, array $context, ?object $row, array $payment, string $currency,
        array $common, array $finance, ?int &$sum): string|array
    {
        $order = $context['order'];
        $cumulative = $sum + $payment['amount_minor'];
        $kind = $cumulative >= min($finance['total'], $context['proforma_total']) ? 'final' : 'deposit';
        $occurred = $this->capturedAt($connection, $payment['paid_on']);

        try {
            // A savepoint: a refused capture must not abort the rest of the pass.
            $result = $db->transaction(fn () => $finance['service']->capture(new InternalCapture(self::SOURCE, self::reference($connection, $payment['id']),
                new Money($payment['amount_minor'], $currency), $connection->environment(), $kind, $order->source, $order->localId, self::METHOD, 'order', $occurred)));
        } catch (FinanceException $e) {
            $this->hold($db, $connection, $target, $row, $payment, $currency, $common, ['reason' => 'finance_refused', 'code' => self::PAYMENT_NOT_CAPTURED,
                'details' => ['finance' => substr(preg_replace('~[^A-Za-z0-9 .,:/_-]~', '', $e->getMessage()) ?? '', 0, 120)]]);

            return 'finance_refused';
        }

        $values = $common + ['origin' => Advances::BANK, 'capture_ref' => $result->paymentId, 'capture_status' => Advances::CAPTURED, 'ledger_kind' => $kind,
            'hold_reason' => null] + $this->money($connection, $payment, $currency);

        if ($row === null) {
            $this->insert($db, $connection, $target, $payment, $currency, $values);
        } else {
            $this->advances->update($db, (int) $row->id, $values);
        }

        $this->references->attach(new ReferenceBinding(self::captureQuery($connection, $target, $payment['id']), (string) $payment['id'],
            ['finance_payment_id' => $result->paymentId, 'proforma_id' => $target->invoiceId, 'evidence' => 'fakturoid_payment']));
        $sum = $cumulative;

        return ['finance_payment_id' => $result->paymentId];
    }

    /**
     * The ledger's decision on a bank payment that passed the holds, inside the caller's transaction: the Finance
     * payment id once it counts for the order, Advances::HELD while the ledger's review is open, NOT_CAPTURED when it
     * was declined, or the hold reason when Finance refused it; null while aFina's migrations have not made the
     * ledger's tables. A decision taken in the review is read on a later pass.
     *
     * @param array<int, string> $closes
     */
    private function adopt(ConnectionInterface $db, ExternalMoneyLedger $ledger, Connection $connection, InboundTarget $target, array $context, ?object $row, array $payment,
        string $currency, array $common, array $finance, ?int &$sum, array &$closes, array &$receipt): string|array|null
    {
        $order = $context['order'];
        $cumulative = $sum + $payment['amount_minor'];
        $kind = $cumulative >= min($finance['total'], $context['proforma_total']) ? 'final' : 'deposit';
        $candidate = new AdoptionTarget(new OrderIdentity($connection->environment(), $order->source, $order->localId, 'order'), $connection->accountKey(), $currency,
            max($finance['total'], $context['proforma_total']), new ExternalIdentity(OrderReferences::PROVIDER, OrderReferences::ENTITY, (string) $target->invoiceId,
                $connection->id(), $connection->environment()), $context['label']);

        try {
            // A savepoint: a refused adoption must not abort the rest of the pass.
            $result = $db->transaction(fn () => $ledger->observe($this->movement($connection, $payment, $currency, [$candidate], $kind,
                $this->capturedAt($connection, $payment['paid_on']), $payment['paid_on'])));
        } catch (QueryException $e) {
            if (!LedgerCorrections::missingTable($e)) {
                throw $e;
            }

            return null;
        } catch (FinanceException $e) {
            $this->hold($db, $connection, $target, $row, $payment, $currency, $common, ['reason' => 'finance_refused', 'code' => self::PAYMENT_NOT_CAPTURED,
                'details' => ['finance' => substr(preg_replace('~[^A-Za-z0-9 .,:/_-]~', '', $e->getMessage()) ?? '', 0, 120)]]);

            return 'finance_refused';
        }

        if ($row !== null) {
            $this->handOver($row, $closes);
        }

        if ($result->status !== AdoptionResult::UNCHANGED) {
            $receipt['ledger'][$payment['id']] = $result->code ?? $result->status;
        }

        $adopted = $result->state === ExternalMoneyLedger::ADOPTED && $result->paymentId !== null;
        $declined = in_array($result->state, [ExternalMoneyLedger::DECLINED, ExternalMoneyLedger::OWN_EXPORT], true);
        $values = $common + ['origin' => Advances::BANK, 'ledger_movement' => $result->movementId, 'hold_review_id' => null, 'held_fingerprint' => null,
            'capture_status' => $adopted ? Advances::CAPTURED : ($declined ? Advances::NOT_CAPTURED : Advances::HELD),
            'hold_reason' => $adopted || $declined ? null : 'external_money'] + $this->money($connection, $payment, $currency, $row);

        // The day changed while the ledger's review was open: the row keeps the first one, so report() must still send it.
        if ($row !== null && property_exists($row, 'day_changed') && self::dayChanged($row, $payment)) {
            $values['day_changed'] = true;
        }

        if ($adopted) {
            // The Finance payment's kind as the ledger tells it (aFina 0.1.84+): also of one a person adopted or one the
            // ledger linked to a payment recorded in the shop. An older kernel tells it for none, so only for a capture made now.
            $values += ['capture_ref' => $result->paymentId, 'ledger_kind' => self::kindOf($result) ?? ($result->status === AdoptionResult::ADOPTED ? $kind : null)];
        }

        if ($row === null) {
            $this->insert($db, $connection, $target, $payment, $currency, $values);
        } else {
            $this->advances->update($db, (int) $row->id, $values);
        }

        if (!$adopted) {
            return $declined ? Advances::NOT_CAPTURED : Advances::HELD;
        }

        $this->references->attach(new ReferenceBinding(self::captureQuery($connection, $target, $payment['id']), (string) $payment['id'],
            ['finance_payment_id' => $result->paymentId, 'proforma_id' => $target->invoiceId, 'evidence' => 'fakturoid_payment', 'ledger_movement' => $result->movementId]));

        if ($result->status === AdoptionResult::ADOPTED) {
            $sum = $cumulative;
        }

        return ['finance_payment_id' => $result->paymentId];
    }

    /**
     * A bank payment captured here before the ledger, recorded there once as adopted for its Finance payment (aFina
     * 0.1.84+, ExternalMoneyLedger::adoptExisting()), so its later changes and removals take the ledger path. The
     * movement carries what Finance captured (the row's amount); a later amount is reported after it. Answers the row as
     * it is now: without `ledger_movement` when the ledger refused it or cannot be asked, and it keeps the path before
     * the ledger (asked again on the next pass).
     *
     * @param array{id: int, variable_symbol: ?string} $payment
     * @param array{total: ?int, label: string} $proforma
     */
    private function import(ConnectionInterface $db, ExternalMoneyLedger $ledger, Connection $connection, InboundTarget $target, object $row, array $payment,
        array $proforma, array &$receipt): object
    {
        if (!method_exists($ledger, 'adoptExisting') || $row->ledger_movement !== null || $row->origin !== Advances::BANK || !in_array($row->capture_status, [Advances::CAPTURED, Advances::REMOVED], true)
            || (string) $row->capture_ref === '' || (int) $row->amount_minor <= 0 || $row->received_on === null || strlen((string) $row->currency) !== 3) {
            return $row;
        }

        $candidate = new AdoptionTarget(new OrderIdentity($connection->environment(), $target->orderSource, $target->orderLocalId, 'order'), $connection->accountKey(),
            (string) $row->currency, $proforma['total'] !== null && $proforma['total'] >= 0 ? $proforma['total'] : null,
            new ExternalIdentity(OrderReferences::PROVIDER, OrderReferences::ENTITY, (string) $target->invoiceId, $connection->id(), $connection->environment()), $proforma['label']);
        $captured = ['id' => (int) $row->payment_id, 'amount_minor' => (int) $row->amount_minor, 'variable_symbol' => $payment['variable_symbol']];

        try {
            // A savepoint: a refused import must not abort the rest of the pass.
            $result = $db->transaction(fn () => $ledger->adoptExisting($this->movement($connection, $captured, (string) $row->currency, [$candidate],
                (string) ($row->ledger_kind ?? 'final'), $this->noon($connection, substr((string) $row->received_on, 0, 10))->format(self::TIME),
                substr((string) $row->received_on, 0, 10), named: false), (string) $row->capture_ref));
        } catch (QueryException $e) {
            if (!LedgerCorrections::missingTable($e)) {
                throw $e;
            }

            return $row;
        } catch (FinanceException) {
            $receipt['ledger_import_refused'][$captured['id']] = 'finance_refused';

            return $row;
        }

        if ($result->state !== ExternalMoneyLedger::ADOPTED || $result->paymentId !== (string) $row->capture_ref) {
            $receipt['ledger_import_refused'][$captured['id']] = $result->code ?? $result->status;

            return $row;
        }

        $this->advances->update($db, (int) $row->id, ['ledger_movement' => $result->movementId, 'ledger_kind' => $row->ledger_kind ?? self::kindOf($result)]);
        $receipt['ledger_imported'][] = $captured['id'];

        return $this->advances->find($connection->id(), $captured['id'], $db) ?? $row;
    }

    /**
     * What the ledger decided on a row it knows (aFina 0.1.84+, ExternalMoneyLedger::find()), read before any hold of the
     * package: Advances::CAPTURED once it was adopted (by a person in aFina's review, say; the row is captured now),
     * NOT_CAPTURED when declined, HELD while its review is open, null when the ledger has nothing to say (an older
     * kernel, a movement it never saw or withdrew).
     *
     * @param array<int, string> $closes
     */
    private function decided(ConnectionInterface $db, ExternalMoneyLedger $ledger, Connection $connection, InboundTarget $target, object $row, array $payment, string $currency,
        array $common, array &$closes): ?string
    {
        if ($row->ledger_movement === null || $row->origin !== Advances::BANK || !method_exists($ledger, 'find')) {
            return null;
        }

        $state = $ledger->find($connection->environment(), $connection->id(), $connection->accountKey(), ExternalMovement::PAYMENT, (string) $payment['id']);

        if ($state === null || $state->movementId !== (string) $row->ledger_movement) {
            return null;
        }

        if ($state->state === ExternalMoneyLedger::ADOPTED && $state->paymentId !== null) {
            $this->handOver($row, $closes);
            // The amount the ledger last saw: a later one is reported right after (report()), and PAYMENT_CHANGED compares with it.
            $this->advances->update($db, (int) $row->id, $common + ['capture_status' => Advances::CAPTURED, 'capture_ref' => $state->paymentId,
                'ledger_kind' => $row->ledger_kind ?? $state->ledgerKind, 'hold_reason' => null, 'hold_review_id' => null, 'held_fingerprint' => null]
                + ['amount_minor' => $state->money->amount_minor] + $this->money($connection, $payment, $currency, $row));
            $this->references->attach(new ReferenceBinding(self::captureQuery($connection, $target, $payment['id']), (string) $payment['id'],
                ['finance_payment_id' => $state->paymentId, 'proforma_id' => $target->invoiceId, 'evidence' => 'fakturoid_payment', 'ledger_movement' => $state->movementId]));

            return Advances::CAPTURED;
        }

        if (in_array($state->state, [ExternalMoneyLedger::DECLINED, ExternalMoneyLedger::OWN_EXPORT], true)) {
            if ($row->capture_status !== Advances::NOT_CAPTURED) {
                $this->handOver($row, $closes);
                $this->advances->update($db, (int) $row->id, $common + ['capture_status' => Advances::NOT_CAPTURED, 'hold_reason' => null, 'hold_review_id' => null,
                    'held_fingerprint' => null]);
            }

            return Advances::NOT_CAPTURED;
        }

        return $state->state === ExternalMoneyLedger::REVIEW && $state->inReview() ? Advances::HELD : null;
    }

    /** An open review of an earlier package hold has nothing left to ask: the ledger decides from now on. */
    private function handOver(object $row, array &$closes): void
    {
        if ($row->hold_review_id !== null && $row->hold_reason !== 'proforma_held' && $this->reviews->find((int) $row->hold_review_id)?->status === ReviewItem::OPEN) {
            $closes[(int) $row->hold_review_id] = 'The payment is decided in aFina\'s review of external money now.';
        }
    }

    /** The ledger kind of the Finance payment a result names (aFina 0.1.84+), also of one it linked to; null when unknown. */
    private static function kindOf(object $result): ?string
    {
        $kind = property_exists($result, 'ledgerKind') ? $result->ledgerKind : null;

        return is_string($kind) && $kind !== '' && strlen($kind) <= 16 ? $kind : null;
    }

    /** How a person recognises the proforma: its number when it fits. */
    private static function label(array $invoice): string
    {
        return is_string($invoice['number'] ?? null) && strlen($invoice['number']) <= 191 ? $invoice['number'] : '';
    }

    /**
     * Whether a captured payment that differs from its capture at most in the day is asked about by the ledger, which has
     * just been told that day ($reported, null when it was not). Any doubt leaves the question to the package.
     */
    private function asksDay(?AdoptionResult $reported, object $row, array $payment, string $currency): bool
    {
        return $reported !== null && $reported->state === ExternalMoneyLedger::ADOPTED && $payment['paid_on'] !== null
            && (int) $row->amount_minor === $payment['amount_minor'] && strtoupper((string) $row->currency) === $currency
            && defined(ExternalMoneyLedger::class . '::CASH_REDATED')
            // The constant is there before the kernel's migration, the ledger watches the day only after it.
            && ($this->dated = $this->dated || DB::getSchemaBuilder()->hasColumns(ExternalMoneyLedger::TABLE, ['reported_occurred_at', 'settled_occurred_at']));
    }

    /**
     * The open PAYMENT_CHANGED of a payment when it was raised for the day only, to close.
     *
     * @return array<int, string>
     */
    private function dayReview(Connection $connection, int $paymentId): array
    {
        $item = $this->reviews->findOpen($connection->id(), ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $paymentId);
        $captured = $item?->details['captured_minor'] ?? null;

        return $captured === null || $captured !== ($item->details['amount_minor'] ?? null) ? [] : [$item->id => 'aFina watches the day of this payment now.'];
    }

    /**
     * For the final invoice, with the payment as Fakturoid shows it now: whether it waits for aFina's answer about another
     * day of the payment, which the ledger is told here if it was not yet. Null when aFina does not ask about it, so the
     * package does.
     *
     * @param array<string, mixed> $listed the payment as the proforma's detail lists it
     */
    public function dayWaits(Connection $connection, object $row, array $listed, string $currency): ?bool
    {
        $ledger = $this->ledger === null ? null : ($this->ledger)();
        $payment = self::payments([$listed], $currency)[(int) $row->payment_id] ?? null;

        if (!$ledger instanceof ExternalMoneyLedger || $payment === null || $row->ledger_movement === null || $row->capture_status !== Advances::CAPTURED
            || !self::dayChanged($row, $payment)) {
            return null;
        }

        $receipt = [];
        $reported = $this->report(DB::connection(), $ledger, $connection, $row, $payment, $currency, $receipt);

        if (!$this->asksDay($reported, $row, $payment, $currency)) {
            return null;
        }

        $this->reviews->resolveAll($this->dayReview($connection, $payment['id']), 'afinafakturoid');

        return $reported->code !== null;
    }

    /**
     * A payment the ledger adopted, met again: its amount now (a corrected event, or back at what Finance captured) and its
     * day once that changed. Null when the ledger was not told or refused it.
     */
    private function report(ConnectionInterface $db, ExternalMoneyLedger $ledger, Connection $connection, object $row, array $payment, string $currency, array &$receipt): ?AdoptionResult
    {
        if ($payment['amount_minor'] === null || $payment['amount_minor'] <= 0 || $currency === '') {
            return null;
        }

        // The day is told only once it differed from the one recorded: an unchanged payment may have been dated by the
        // time it was first read, which must not look like a change. Once told, it is told on, so a day set back is seen.
        $changed = defined(ExternalMoneyLedger::class . '::CASH_REDATED') && $payment['paid_on'] !== null && self::dayChanged($row, $payment);
        $occurredAt = $changed ? $this->noon($connection, $payment['paid_on'])->format(self::TIME) : null;

        try {
            $result = $db->transaction(fn () => $ledger->observe($this->movement($connection, $payment, $currency, [], (string) ($row->ledger_kind ?? 'final'), $occurredAt,
                $changed ? $payment['paid_on'] : null)));
        } catch (FinanceException) {
            $receipt['ledger_refused'][] = $payment['id'];

            return null;
        }

        if ($changed && property_exists($row, 'day_changed') && !$row->day_changed) {
            $this->advances->update($db, (int) $row->id, ['day_changed' => true]);
        }

        if ($result->status !== AdoptionResult::UNCHANGED) {
            $receipt['ledger'][$payment['id']] = $result->code ?? $result->status;
        }

        // Adopted before the kernel told the kind (a person's adoption, a linked receipt): filled in now.
        if ($row->ledger_kind === null && ($kind = self::kindOf($result)) !== null && $result->paymentId === $row->capture_ref) {
            $this->advances->update($db, (int) $row->id, ['ledger_kind' => $kind]);
        }

        return $result;
    }

    /** @throws FinanceException when Finance refused it */
    private function reverse(ExternalMoneyLedger $ledger, Connection $connection, int $paymentId): AdoptionResult
    {
        return $ledger->withdraw($connection->environment(), $connection->id(), $connection->accountKey(), ExternalMovement::PAYMENT, (string) $paymentId, '',
            ExternalMoneyLedger::REVERSED, 'fakturoid_payment_removed');
    }

    /** False when Finance refused the withdrawal. */
    private function withdraw(ConnectionInterface $db, ExternalMoneyLedger $ledger, Connection $connection, int $paymentId, array &$receipt): bool
    {
        try {
            $result = $db->transaction(fn () => $this->reverse($ledger, $connection, $paymentId));
        } catch (FinanceException) {
            $receipt['ledger_refused'][] = $paymentId;

            return false;
        }

        if ($result->status !== AdoptionResult::UNCHANGED) {
            $receipt['ledger'][$paymentId] = $result->code ?? $result->status;
        }

        return true;
    }

    /**
     * A bank payment as the ledger knows it: one movement per payment of the account (a Fakturoid payment belongs to one
     * document). A part of what is open is adopted by itself: advances on a proforma come in parts. Its variable symbol
     * is the reference that links it to a receipt a person recorded in the shop with the same one; it is no part of
     * the movement's identity. An aFina with days of the website (SiteDay, 0.1.87+) is told the day itself, an older one
     * the time. With the day goes `fakturoid.timezone`, the zone it is a day of (providerZone()).
     *
     * @param list<AdoptionTarget> $candidates
     * @param bool $named false for what Finance captured before the ledger: that payment is kept in the website's zone
     */
    private function movement(Connection $connection, array $payment, string $currency, array $candidates, string $kind, ?string $occurredAt, ?string $day, bool $named = true): ExternalMovement
    {
        $siteDays = class_exists(SiteDay::class);
        $told = $siteDays ? ['occurredOn' => $day] : [];

        // A movement recorded before keeps its zone; the ledger takes this one for a new movement only.
        if ($named && $siteDays && $day !== null && ($zone = $this->providerZone($connection)) !== null) {
            $told['dayZone'] = $zone;
        }

        return new ExternalMovement(self::SOURCE, $connection->id(), $connection->environment(), $connection->accountKey(), ExternalMovement::PAYMENT, (string) $payment['id'],
            new Money((int) $payment['amount_minor'], $currency), $candidates, '', ExternalMovement::REMOTE, null, true, $siteDays ? null : $occurredAt, self::METHOD, $kind,
            $payment['variable_symbol'], ...$told);
    }

    /** `fakturoid.timezone` for an aFina that takes the zone of a movement; null without one, or when it is no IANA name. */
    private function providerZone(Connection $connection): ?string
    {
        if (!property_exists(ExternalMovement::class, 'dayZone')) {
            return null;
        }

        $zone = (string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague');

        return EventTime::isZone($zone) ? $zone : null;
    }

    /**
     * Noon of the bank's day (Fakturoid keeps no time), for an aFina before 0.1.87. Its ledger compares UTC calendar days, so
     * this is also what it is told where nothing is captured, ahead of now or not: it never depends on when the payment is read.
     */
    private function noon(Connection $connection, string $paidOn): \DateTimeImmutable
    {
        $timezone = new \DateTimeZone((string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague'));

        return (new \DateTimeImmutable($paidOn . ' 12:00:00', $timezone))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The time of a capture, null while its day has not begun, as Finance refuses events from the future: at the website,
     * and in `fakturoid.timezone` where aFina takes the zone of a movement (providerZone()). Both, as a movement recorded
     * before keeps the website's. On
     * an aFina before 0.1.87 it is noon, or the start of its UTC day while noon is still ahead, and null while that day has
     * not begun (just after midnight east of UTC).
     */
    private function capturedAt(Connection $connection, string $paidOn): ?string
    {
        if (class_exists(SiteDay::class)) {
            $zone = $this->providerZone($connection);
            $begun = SiteDay::hasBegun($paidOn) && ($zone === null || SiteDay::hasBegun($paidOn, $zone));

            return $begun ? SiteDay::at($paidOn)->format(self::TIME) : null;
        }

        $noon = $this->noon($connection, $paidOn);
        $now = Carbon::now()->toDateTimeImmutable();
        $at = $noon <= $now ? $noon : $noon->setTime(0, 0);

        return $at <= $now ? $at->format(self::TIME) : null;
    }

    private static function dayChanged(object $row, array $payment): bool
    {
        return !empty($row->day_changed) || ($row->received_on !== null && substr((string) $row->received_on, 0, 10) !== $payment['paid_on']);
    }

    /** A new payment whose day cannot be dated yet, or a held one past its other holds: it waits without a review. */
    private function wait(ConnectionInterface $db, Connection $connection, InboundTarget $target, ?object $row, array $payment, string $currency, array $common,
        array &$closes): void
    {
        // Nothing of an earlier hold stays: a closed review of it must not decide about the waiting payment.
        $values = $common + ['hold_reason' => 'day_ahead', 'hold_review_id' => null, 'held_fingerprint' => null] + $this->money($connection, $payment, $currency);

        if ($row !== null && $row->hold_review_id !== null && $row->hold_reason !== 'proforma_held'
            && $this->reviews->find((int) $row->hold_review_id)?->status === ReviewItem::OPEN) {
            $closes[(int) $row->hold_review_id] = 'The payment waits without a review; it is recorded once its day has begun.';
        }

        if ($row === null) {
            $this->insert($db, $connection, $target, $payment, $currency, $values + ['origin' => Advances::BANK, 'capture_status' => Advances::HELD]);
        } else {
            $this->advances->update($db, (int) $row->id, $values);
        }
    }

    /** Status and tax document of a row brought up to date; true when a tax document appeared (deliveries may wake). */
    /** @param array<int, string> $closes review items to close after the pass, with their reasons */
    private function refresh(ConnectionInterface $db, object $row, array $common, Connection $connection, InboundTarget $target, ?string $scenario, array $payment, array &$closes): bool
    {
        $documented = ($row->tax_document_id === null && $payment['tax_document_id'] !== null) || ($common['status'] !== $row->status && $common['status'] === Advances::DOCUMENTED);
        $changes = array_filter($common, static fn ($v, $k) => (string) $row->{$k} !== (string) $v, ARRAY_FILTER_USE_BOTH);

        if ($changes !== []) {
            $this->advances->update($db, (int) $row->id, $changes);
        }

        // Documented (perhaps by Fakturoid itself): a deadline alert raised for it has nothing left to ask.
        if ($common['status'] === Advances::DOCUMENTED && $row->alerted !== null) {
            foreach ([AdvanceDeadlines::DUE, AdvanceDeadlines::OVERDUE] as $code) {
                $open = $this->reviews->findOpen($connection->id(), $code, 'fakturoid_payment:' . $payment['id']);

                if ($open !== null) {
                    $closes[$open->id] = 'The tax document is recorded.';
                }
            }
        }

        if ($common['status'] === Advances::AWAITING || $common['status'] === Advances::OVERDUE) {
            $this->queueTaxDocument($connection, $target, $scenario, $common['status'], $payment);
        }

        return $documented;
    }

    /** One tax document per payment, dated by it (LB-CZ-VAT-20A-2). */
    private function queueTaxDocument(Connection $connection, InboundTarget $target, ?string $scenario, string $status, array $payment): void
    {
        if ($this->taxDocuments !== null && $scenario === AdvanceScenario::TAX_DOCUMENT && in_array($status, [Advances::AWAITING, Advances::OVERDUE], true)) {
            ($this->taxDocuments)($connection, $target->invoiceId, $payment['id']);
        }
    }

    private function insert(ConnectionInterface $db, Connection $connection, InboundTarget $target, array $payment, string $currency, array $values): void
    {
        $this->advances->insert($db, $values + [
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'order_local_id' => $target->orderLocalId,
            'commerce_source' => $target->orderSource,
            'proforma_id' => $target->invoiceId,
            'payment_id' => $payment['id'],
        ] + $this->money($connection, $payment, $currency));
    }

    /** The row's copy of the payment and the deadline derived from it, as last seen in Fakturoid. */
    private function money(Connection $connection, array $payment, string $currency, ?object $row = null): array
    {
        $money = [
            'amount_minor' => (int) $payment['amount_minor'],
            'currency' => substr($currency, 0, 3),
            'received_on' => $payment['paid_on'],
            'due_on' => $payment['paid_on'] === null ? null : Advances::dueOn($connection, $this->settings, $payment['paid_on']),
        ];

        // The ledger keeps the day it first saw: a later day is asked about once the row counts, not before.
        if ($row !== null && $row->ledger_movement !== null && $row->received_on !== null) {
            unset($money['received_on'], $money['due_on']);
        }

        return $money;
    }

    /** @return array{own: list<int>, foreign: list<int>} */
    private function classify(Connection $connection, InboundTarget $target, string $currency, array $payments): array
    {
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        return $this->intents->classify($connection->id(), $target->invoiceId, $currency, array_values($payments), $margin, $this->clock->now());
    }

    /** @return array<string, mixed> the terms the proforma was issued with (its scenario) */
    private function terms(Connection $connection, InboundTarget $target): array
    {
        $reference = $this->references->find(new ReferenceQuery(OrderReferences::PROVIDER, OrderReferences::ENTITY, 'order', $target->orderLocalId, $connection->id(),
            $connection->environment(), $target->orderSource, OrderReferences::ROLE_PROFORMA));

        return (array) ($reference?->metadata['proforma'] ?? []);
    }

    private function raise(Connection $connection, InboundTarget $target, string $code, array $payment, array $details = []): ReviewItem
    {
        return $this->reviews->raise($connection->id(), $connection->environment(), $code, 'fakturoid_payment:' . $payment['id'], [
            'order_local_id' => $target->orderLocalId, 'proforma_id' => $target->invoiceId, 'payment_id' => $payment['id'],
            'amount_minor' => $payment['amount_minor'], 'paid_on' => $payment['paid_on'],
        ] + $details);
    }

    private static function fingerprint(array $hold, array $payment): string
    {
        return hash('sha256', (string) json_encode([$hold['reason'], $hold['review_id'] ?? null, $hold['details'], $payment['amount_minor'], $payment['paid_on']]));
    }

    /**
     * @param list<mixed> $listed
     * @return array<int, array{id: int, amount_minor: ?int, paid_on: ?string, created_at: ?string, tax_document_id: ?int, variable_symbol: ?string}> by id
     */
    private static function payments(array $listed, string $currency): array
    {
        $out = [];

        foreach ($listed as $payment) {
            if (!is_array($payment) || (int) ($payment['id'] ?? 0) <= 0) {
                continue;
            }

            $out[(int) $payment['id']] = [
                'id' => (int) $payment['id'],
                'amount_minor' => $currency === '' ? null : Decimal::minor($payment['amount'] ?? null, $currency),
                'paid_on' => Dates::orNull($payment['paid_on'] ?? null),
                'created_at' => is_string($payment['created_at'] ?? null) ? $payment['created_at'] : null,
                'tax_document_id' => (int) ($payment['tax_document_id'] ?? 0) > 0 ? (int) $payment['tax_document_id'] : null,
                'variable_symbol' => self::symbol($payment['variable_symbol'] ?? null),
            ];
        }

        ksort($out);

        return $out;
    }

    /** The payment's variable symbol as the ledger takes a reference: 1 to 191 bytes of UTF-8, else null. */
    public static function symbol(mixed $symbol): ?string
    {
        $symbol = is_int($symbol) ? (string) $symbol : $symbol;

        return is_string($symbol) && $symbol !== '' && strlen($symbol) <= 191 && preg_match('//u', $symbol) === 1 ? $symbol : null;
    }

    /** @param list<object> $rows @return array<int, object> */
    private static function keyed(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->payment_id] = $row;
        }

        return $out;
    }
}
