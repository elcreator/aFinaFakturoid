<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFinaFakturoid\Documents\BuyerLinks;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Brings one of the package's Fakturoid documents up to date from what Fakturoid answered about it (spec §15.2,
 * §16), for webhooks and polling alike. Every decision compares the document as it is now with what the package
 * holds, so a repeat, an overlap of webhook and poll, or events in any order change nothing twice. It runs in one
 * transaction under the document's named lock.
 *
 * - **Issued content** (number, currency, totals, legal dates, number format) is compared with the issued snapshot
 *   of the order reference, only where both are known; a difference is the review DOCUMENT_CHANGED_AFTER_ISSUE,
 *   once per new content. K44 is never changed: issued evidence is frozen.
 * - **K44 statuses**, with Fakturoid's own times: cancelled → lifecycle `cancelled`; `sent_at` → delivery `sent`. A
 *   cancellation undone in Fakturoid cannot be undone in K44: a review. Paid, overdue and uncollectible have no K44
 *   value and stay in `fakturoid_documents`.
 * - **Payments** are sorted by PaymentIntents::classify() (rule 3): the package's own are bound, never captured;
 *   ones that cannot be told apart are the review IN_DOUBT_AMBIGUOUS; a removed or changed own payment is
 *   PAYMENT_REMOVED or PAYMENT_CHANGED; payments beyond the document's total are POSSIBLE_DUPLICATE_PAYMENT, again
 *   whenever the overpaid sum changes.
 *   Nothing is captured here (FK08). A review is raised when its set of payments changes, not on every poll.
 * - **Follow-up documents** of a proforma (its paid final invoice, the tax documents of its payments) that K44 does not
 *   hold yet are handed to `$followups`, which queues FollowupJob for each: no HTTP inside the transaction. One K44
 *   holds already but `fakturoid_documents` does not watch (the job stopped between the two) is watched from here.
 */
final class DocumentSync
{
    public const LOCK = 'afinafakturoid:doc:';

    public function __construct(
        private readonly DocumentRegistry $registry,
        private readonly DocumentQueries $queries,
        private readonly PaymentIntents $intents,
        private readonly ReviewQueue $reviews,
        private readonly DocumentStates $states,
        private readonly Clock $clock,
        private readonly Settings $settings,
        /** @var \Closure(InboundTarget, list<int>): void|null */
        private readonly ?\Closure $followups = null,
        private readonly ?InboundTargets $targets = null,
        /** @var \Closure(Connection, int, string): void|null a proforma is paid; the last one names this change of it */
        private readonly ?\Closure $proformaPaid = null,
    ) {
    }

    public static function lockName(InboundTarget $target): string
    {
        return self::LOCK . $target->connectionId . ':' . $target->invoiceId;
    }

    /**
     * A snapshot older than the one last applied (its `updated_at`) is refused, so a slow index read never undoes a
     * newer webhook sync. One of the same version is refused too unless `$fresh`: a detail read just made (the job,
     * the daily reconcile) may carry a payment that left `updated_at` alone.
     *
     * @param array<string, mixed> $invoice the document as Fakturoid answered it: the detail, or a row of the index;
     *                                      payments are judged only when the answer lists them
     * @return array{invoice_id: int, status: string, k44: list<string>, payments?: array<string, list<int>>, reviews: list<string>}|array{invoice_id: int, skipped: string}
     */
    public function apply(Connection $connection, InboundTarget $target, array $invoice, bool $fresh = false): array
    {
        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $target, $invoice, $fresh): array {
            Locks::hold($db, self::lockName($target));
            $state = $this->states->find($target->connectionId, $target->invoiceId) ?? [];
            $stored = self::time($state['remote_updated_at'] ?? null);
            $version = self::time($invoice['updated_at'] ?? null);

            if ($stored !== null && ($version === null ? !$fresh : ($version < $stored || ($version == $stored && !$fresh)))) {
                return ['invoice_id' => $target->invoiceId, 'skipped' => 'stale'];
            }

            $current = IssuedInvoice::fromApi($invoice, $target->issued?->currency ?? '');
            $cancelled = self::time($invoice['cancelled_at'] ?? null) !== null || ($invoice['status'] ?? null) === 'cancelled';
            $status = $cancelled ? 'cancelled' : (is_string($invoice['status'] ?? null) && $invoice['status'] !== '' ? $invoice['status'] : 'open');
            $hash = self::hash($current);
            $receipt = ['invoice_id' => $target->invoiceId, 'status' => $status, 'k44' => [], 'reviews' => []];
            $fields = self::changed($target->issued, $current);

            if ($fields !== [] && $hash !== ($state['content_hash'] ?? null)) {
                $receipt['reviews'][] = $this->raise($target, ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, [
                    'invoice_id' => $target->invoiceId, 'document_id' => $target->documentId, 'fields' => $fields,
                ]);
            }

            $receipt['k44'] = $this->statuses($target, $invoice, $cancelled, $state, $receipt['reviews']);
            $payments = $state['payments'] ?? [];

            if (is_array($invoice['payments'] ?? null)) {
                $payments = $this->payments($connection, $target, $invoice['payments'], $current, $payments, $receipt['reviews']);
                $receipt['payments'] = $payments;
            }

            if ($target->role === \Elcreator\aFinaFakturoid\Export\OrderReferences::ROLE_PROFORMA && $this->followups !== null) {
                $new = [];

                foreach (FollowupJob::named($invoice) as $id) {
                    if ($id === $target->invoiceId) {
                        continue;
                    }

                    if ($this->queries->findByExternal('fakturoid', $target->connectionId, $target->environment, (string) $id) === null) {
                        $new[] = $id;
                    } elseif ($this->states->find($target->connectionId, $id) === null && ($followup = $this->targets?->find($connection, $id)) !== null) {
                        $this->states->track($followup);
                        $receipt['watched'][] = $id;
                    }
                }

                if ($new !== []) {
                    ($this->followups)($target, $new);
                    $receipt['followups'] = $new;
                }
            }

            // With the state: a repeat of this answer is skipped as stale, so the news must not be lost in between.
            if ($target->role === \Elcreator\aFinaFakturoid\Export\OrderReferences::ROLE_PROFORMA && $status === 'paid' && ($state['status'] ?? null) !== 'paid' && $this->proformaPaid !== null) {
                // It may be paid, unpaid and paid again, and each time is asked about.
                ($this->proformaPaid)($connection, $target->invoiceId, substr(hash('sha256', ($invoice['updated_at'] ?? '') . "\n" . $hash), 0, 16));
            }

            $this->states->save($target, [
                'document_id' => $this->documentId($target),
                'status' => $status,
                'content_hash' => $hash,
                'paid_on' => Dates::orNull($invoice['paid_on'] ?? null),
                'sent_at' => self::text($invoice['sent_at'] ?? null),
                'cancelled_at' => self::text($invoice['cancelled_at'] ?? null),
                'payments' => $payments,
                'remote_updated_at' => self::text($invoice['updated_at'] ?? null),
            ]);

            // Under the document's lock and past the stale check, so an older answer never replaces a newer link.
            if (($documentId = $this->documentId($target)) !== null) {
                BuyerLinks::keep($this->registry, $documentId, $current->publicUrl);
            }

            return $receipt;
        });
    }

    /**
     * Fakturoid no longer has the document (404, `invoice_removed`): an issued document must not vanish, so a person
     * looks at it. Raised once.
     *
     * @return array{invoice_id: int, status: string, reviews: list<string>}
     */
    public function removed(InboundTarget $target): array
    {
        return DB::connection()->transaction(function (ConnectionInterface $db) use ($target): array {
            Locks::hold($db, self::lockName($target));
            $state = $this->states->find($target->connectionId, $target->invoiceId) ?? [];
            $reviews = [];

            if (($state['status'] ?? null) !== 'removed') {
                $reviews[] = $this->raise($target, ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, [
                    'invoice_id' => $target->invoiceId, 'document_id' => $target->documentId, 'removed' => true,
                ]);
            }

            $this->states->save($target, ['document_id' => $this->documentId($target), 'status' => 'removed', 'payments' => $state['payments'] ?? []]);

            return ['invoice_id' => $target->invoiceId, 'status' => 'removed', 'reviews' => $reviews];
        });
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $state
     * @param list<string> $reviews
     * @return list<string> what was reported to K44
     */
    private function statuses(InboundTarget $target, array $invoice, bool $cancelled, array $state, array &$reviews): array
    {
        $documentId = $this->documentId($target);
        $document = $documentId === null ? null : $this->queries->find($documentId);

        if ($document === null) {
            return [];
        }

        $reported = [];
        $lifecycle = $document->status(DocumentStatus::LIFECYCLE);

        if ($cancelled && $lifecycle === DocumentStatus::ISSUED) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED,
                $this->at($invoice, 'cancelled_at'), source: 'fakturoid'));
            $reported[] = 'lifecycle:cancelled';
        } elseif (!$cancelled && $lifecycle === DocumentStatus::CANCELLED && ($state['status'] ?? null) === 'cancelled') {
            $reviews[] = $this->raise($target, ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, [
                'invoice_id' => $target->invoiceId, 'document_id' => $document->id, 'reason' => 'cancellation_removed',
            ]);
        }

        $delivery = $document->status(DocumentStatus::DELIVERY);

        if (self::time($invoice['sent_at'] ?? null) !== null && !in_array($delivery, [DocumentStatus::SENT, DocumentStatus::DELIVERED], true)) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::SENT, $this->at($invoice, 'sent_at'), source: 'fakturoid'));
            $reported[] = 'delivery:sent';
        }

        return $reported;
    }

    /**
     * @param list<mixed> $listed `payments` of the document
     * @param array<string, list<int>> $previous the classes seen last time
     * @param list<string> $reviews
     * @return array<string, list<int>> the classes now
     */
    private function payments(Connection $connection, InboundTarget $target, array $listed, IssuedInvoice $current, array $previous, array &$reviews): array
    {
        $currency = $current->currency !== '' ? $current->currency : ($target->issued?->currency ?? '');
        $payments = [];
        $paid = 0;

        foreach ($listed as $payment) {
            if (!is_array($payment) || (int) ($payment['id'] ?? 0) <= 0) {
                continue;
            }

            $amount = $currency === '' ? null : Decimal::minor($payment['amount'] ?? null, $currency);
            $paidOn = Dates::orNull($payment['paid_on'] ?? null);
            $payments[] = ['id' => (int) $payment['id'], 'amount_minor' => $amount, 'paid_on' => $paidOn,
                'created_at' => is_string($payment['created_at'] ?? null) ? $payment['created_at'] : null];
            $paid += $amount ?? 0;
        }

        // PaymentPoster's send window: the HTTP timeout plus the margin before a write counts as absent.
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);
        $classes = $this->intents->classify($target->connectionId, $target->invoiceId, $currency, $payments, $margin, $this->clock->now());
        // The overpaid sum itself, so the review comes again when it changes, whoever's payment pushed it over.
        $classes['overpaid'] = $current->totalMinor !== null && $paid > $current->totalMinor ? [$paid] : [];
        $new = static fn (string $class): bool => $classes[$class] !== [] && $classes[$class] !== ($previous[$class] ?? []);
        $details = static fn (string $class): array => ['invoice_id' => $target->invoiceId, 'document_id' => $target->documentId, 'payment_ids' => $classes[$class]];

        if ($new('ambiguous')) {
            $reviews[] = $this->raise($target, ReviewRequired::IN_DOUBT_AMBIGUOUS, $details('ambiguous'));
        }

        if ($new('removed')) {
            $reviews[] = $this->raise($target, ReviewRequired::PAYMENT_REMOVED, $details('removed'));
        }

        if ($new('changed')) {
            $reviews[] = $this->raise($target, ReviewRequired::PAYMENT_CHANGED, $details('changed'));
        }

        if ($new('overpaid')) {
            $reviews[] = $this->raise($target, ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT, $details('foreign') + ['total_minor' => $current->totalMinor, 'paid_minor' => $paid]);
        }

        return $classes;
    }

    /** @param array<string, mixed> $details */
    private function raise(InboundTarget $target, string $code, array $details): string
    {
        $this->reviews->raise($target->connectionId, $target->environment, $code, $target->subjectKey(), array_filter($details, static fn ($v) => $v !== null));

        return $code;
    }

    private function documentId(InboundTarget $target): ?string
    {
        return $target->documentId ?? $this->queries->findByExternal('fakturoid', $target->connectionId, $target->environment, (string) $target->invoiceId)?->id;
    }

    /** Fakturoid's time of the change: the field itself, else the document's `updated_at`, else now. */
    private function at(array $invoice, string $field): \DateTimeImmutable
    {
        return self::time($invoice[$field] ?? null) ?? self::time($invoice['updated_at'] ?? null) ?? $this->clock->now();
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '' || strtotime($value) === false) {
            return null;
        }

        return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 40) : null;
    }

    /** The frozen content an issued document must keep; null fields stay null. */
    private static function hash(?IssuedInvoice $invoice): ?string
    {
        return $invoice === null ? null : 'sha256:' . hash('sha256', (string) json_encode([$invoice->number, $invoice->currency, $invoice->totalMinor,
            $invoice->subtotalMinor, $invoice->issuedOn, $invoice->taxableOn, $invoice->numberFormatId, $invoice->variableSymbol]));
    }

    /** @return list<string> frozen fields that differ, where both sides are known */
    private static function changed(?IssuedInvoice $issued, IssuedInvoice $current): array
    {
        if ($issued === null) {
            return [];
        }

        $pairs = [
            'number' => [$issued->number ?: null, $current->number ?: null],
            'currency' => [$issued->currency ?: null, $current->currency ?: null],
            'total' => [$issued->totalMinor, $current->totalMinor],
            'subtotal' => [$issued->subtotalMinor, $current->subtotalMinor],
            'issued_on' => [$issued->issuedOn, $current->issuedOn],
            'taxable_fulfillment_due' => [$issued->taxableOn, $current->taxableOn],
            'number_format_id' => [$issued->numberFormatId, $current->numberFormatId],
            // Bank pairing matches by it: a proforma whose symbol changed is no longer the payment request issued.
            'variable_symbol' => [$issued->variableSymbol, $current->variableSymbol],
        ];

        return array_keys(array_filter($pairs, static fn (array $p) => $p[0] !== null && $p[1] !== null && $p[0] !== $p[1]));
    }
}
