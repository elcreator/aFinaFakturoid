<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * A person splits a refund over the invoice's lines when the package cannot tell them (ACC-13: REFUND_MIXED_RATES,
 * REFUND_LINE_UNKNOWN, REFUND_LINE_AMBIGUOUS, REFUND_ALLOCATION_CHANGED):
 *
 * - case(): the invoice's lines as Fakturoid has them now, with quantity, rate, amount, what earlier corrections in
 *   aFina's ledger took and what is left, those corrections, and the refund's correction deadline;
 * - confirm(): the split given without a confirmation code answers the proposed correction and its code, and changes
 *   nothing; given again with that code, it is stored on the refund's row and its review item resolved in one
 *   transaction, which wakes the refund's delivery (a refund by hand: its command is run again);
 * - recheck(): right before the correction is sent, the invoice read afresh and the ledger must give the same proposal,
 *   else REFUND_ALLOCATION_CHANGED and the person confirms again. aFina's ledger checks once more under its lock when it
 *   reserves the correction, per invoice line, so a concurrent correction never takes the same amount twice.
 */
final class RefundAllocations
{
    /** The codes whose refund a person splits over the invoice's lines. */
    public const CODES = [ReviewRequired::REFUND_MIXED_RATES, ReviewRequired::REFUND_LINE_UNKNOWN, ReviewRequired::REFUND_LINE_AMBIGUOUS,
        ReviewRequired::REFUND_ALLOCATION_CHANGED];

    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly FakturoidClients $clients,
        private readonly OrderReferences $references,
        private readonly Corrections $corrections,
        private readonly ReviewQueue $reviews,
        private readonly RefundLog $log,
        private readonly Settings $settings,
    ) {
    }

    /**
     * The refund's invoice line by line, as a person needs it to split the refund.
     *
     * @param array<string, mixed> $invoice the invoice as Fakturoid answers it now
     * @return array{invoice_id: int, number: string, currency: string, charged: bool, positions: list<array<string, mixed>>, prior: list<array<string, mixed>>,
     *     refund_minor: int, due_on: ?string, key: string}
     */
    public function case(Connection $connection, object $row, array $invoice): array
    {
        $order = self::order($connection, $row);
        $key = Corrections::operationKey($connection, $order, (string) $row->fact_ref, (bool) $row->split);
        $ledger = $this->corrections->ledger();
        $original = $ledger === null ? null : $this->references->documentId($connection, $order);
        $taken = $original === null ? ['taken' => [], 'unknown' => false] : $ledger->taken($original, $key);
        // No VAT under reverse charge or for a non-payer (unknown: as charged, the payer's case).
        $charged = ($invoice['transferred_tax_liability'] ?? false) !== true && AccountSnapshots::vatPayer($connection) !== false;

        return [
            'invoice_id' => (int) ($invoice['id'] ?? 0),
            'number' => (string) ($invoice['number'] ?? ''),
            'currency' => (string) $row->currency,
            'charged' => $charged,
            'positions' => RefundAllocation::positions($invoice, $charged, $taken['taken'], $taken['unknown']),
            'prior' => $original === null ? [] : $ledger->prior($original, $key),
            'refund_minor' => (int) $row->amount_minor,
            'due_on' => $row->due_on === null ? null : (string) $row->due_on,
            'key' => $key,
        ];
    }

    /**
     * The correction `$text` proposes for the refund, with the code that confirms it.
     *
     * @param array<string, mixed> $case as case() answers it
     * @return array<string, mixed> RefundAllocation::propose() and `code`, `amounts`
     * @throws AllocationRefused
     */
    public function propose(Connection $connection, array $case, array $amounts): array
    {
        $tolerance = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));

        return RefundAllocation::propose($case['positions'], $amounts, $case['refund_minor'], $tolerance, $case['currency'], $case['charged'])
            + ['code' => RefundAllocation::fingerprint($case['key'], $case['invoice_id'], $case['positions'], $amounts, $case['refund_minor']), 'amounts' => $amounts];
    }

    /**
     * The confirmed split of the refund's row checked against the invoice as Fakturoid has it now; null when the row has
     * none.
     *
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>|null the proposal to issue
     * @throws ReviewRequired REFUND_ALLOCATION_CHANGED
     */
    public function recheck(Connection $connection, OrderSnapshot $order, object $row, array $invoice): ?array
    {
        $stored = ($row->decision ?? null) === RefundLog::ALLOCATED && is_string($row->allocation ?? null) ? json_decode($row->allocation, true) : null;

        if (!is_array($stored) || !is_array($stored['amounts'] ?? null)) {
            return null;
        }

        $amounts = [];

        foreach ($stored['amounts'] as $n => $minor) {
            $amounts[(int) $n] = (int) $minor;
        }

        $case = $this->case($connection, $row, $invoice);

        try {
            $proposal = $this->propose($connection, $case, $amounts);
        } catch (AllocationRefused $e) {
            $proposal = ['code' => $e->reason];
        }

        if ($proposal['code'] !== ($stored['code'] ?? null)) {
            throw new ReviewRequired(ReviewRequired::REFUND_ALLOCATION_CHANGED, "The lines of Fakturoid invoice {$case['number']}, or what earlier corrections took of them, changed after the split of the refund was confirmed; no correction was issued.",
                SubjectResolver::orderKey($order), ['invoice_id' => $case['invoice_id'], 'amount_minor' => $case['refund_minor'], 'lines' => self::summary($case)]);
        }

        return $proposal;
    }

    /**
     * Applies a person's split (review action `allocate`): without `$code`, or with one that no longer matches, a
     * ReviewException answers the proposed correction and its code and nothing changes; with the matching code it is
     * stored and the item resolved.
     *
     * @throws ReviewException
     */
    public function confirm(ReviewItem $item, object $row, string $text, string $code, string $actor, string $reason, bool $requireReason): ReviewItem
    {
        $connection = $this->connections->get($item->connectionId) ?? throw new ReviewException(Lang::get('review_not_open', ['id' => $item->id]));

        try {
            $invoice = $this->invoice($connection, $row);
            $case = $this->case($connection, $row, $invoice);
            $proposal = $this->propose($connection, $case, RefundAllocation::parse($text, (string) $row->currency));
        } catch (AllocationRefused $e) {
            throw new ReviewException(Lang::get('review_allocation_refused_' . $e->reason, ['line' => $e->lineNumber ?? '-']));
        } catch (FakturoidException $e) {
            throw new ReviewException(Lang::get('review_allocation_unreadable_invoice', ['reason' => $e->deliveryReason()]));
        }

        if (trim($code) !== $proposal['code']) {
            throw new ReviewException(Lang::get(trim($code) === '' ? 'review_allocation_proposal' : 'review_allocation_proposal_changed', [
                'lines' => implode('; ', array_map(static fn (array $r) => Lang::get('review_allocation_row', ['position' => $r['n'], 'name' => $r['name'], 'rate' => $r['rate'],
                    'amount' => RefundAllocation::decimal(-$r['amount_minor'], $case['currency']), 'vat' => RefundAllocation::decimal(-$r['vat_minor'], $case['currency'])]), $proposal['rows'])),
                'total' => RefundAllocation::decimal(-$proposal['total_minor'], $case['currency']),
                'refund' => RefundAllocation::decimal($proposal['refund_minor'], $case['currency']),
                'difference' => RefundAllocation::decimal($proposal['difference_minor'], $case['currency']),
                'currency' => $case['currency'],
                'code' => $proposal['code'],
            ]));
        }

        $stored = json_encode(['amounts' => $proposal['amounts'], 'code' => $proposal['code'], 'invoice_id' => $case['invoice_id'], 'by' => mb_substr($actor, 0, 64),
            'at' => Carbon::now()->toIso8601String()], JSON_THROW_ON_ERROR);

        return $this->log->transaction(function ($db) use ($row, $item, $stored, $actor, $reason, $requireReason): ReviewItem {
            // Still under this item: a concurrent close or a second confirmation changed nothing yet.
            $marked = $db->table(RefundLog::TABLE)->where('id', $row->id)->where('status', RefundLog::REVIEW)->where('review_id', $item->id)
                ->update(['status' => RefundLog::PENDING, 'decision' => RefundLog::ALLOCATED, 'allocation' => $stored, 'updated_at' => Carbon::now()]);

            if ($marked !== 1) {
                throw new ReviewException(Lang::get('review_not_open', ['id' => $item->id]));
            }

            return $this->reviews->resolve($item->id, $actor, $reason, $requireReason);
        });
    }

    /**
     * The case of a review item's refund, read now (`fakturoid:reviews --show`).
     *
     * @return array<string, mixed>
     * @throws ReviewException
     * @throws FakturoidException
     */
    public function caseOf(ReviewItem $item, object $row): array
    {
        $connection = $this->connections->get($item->connectionId) ?? throw new ReviewException(Lang::get('review_not_open', ['id' => $item->id]));

        return $this->case($connection, $row, $this->invoice($connection, $row));
    }

    /**
     * The lines of the case in a few words each, for a review item's details.
     *
     * @param array<string, mixed> $case
     * @return list<string>
     */
    public static function summary(array $case): array
    {
        return array_map(static fn (array $p) => Lang::get('review_allocation_line', ['position' => $p['n'], 'name' => mb_substr($p['name'], 0, 60), 'quantity' => $p['quantity'],
            'rate' => $p['rate'], 'amount' => RefundAllocation::decimal($p['gross_minor'], $case['currency']),
            'left' => $p['remaining_minor'] === null ? '?' : RefundAllocation::decimal($p['remaining_minor'], $case['currency'])]), array_slice($case['positions'], 0, 20));
    }

    /**
     * @return array<string, mixed>
     * @throws FakturoidException
     * @throws ReviewException
     */
    private function invoice(Connection $connection, object $row): array
    {
        $issued = $this->references->invoice($connection, self::order($connection, $row)) ?? throw new ReviewException(Lang::get('review_allocation_no_invoice'));

        return (array) $this->clients->forConnection($connection)->get("invoices/{$issued->id}.json")->data;
    }

    /** Only the source and the id matter: the references and keys are keyed by them. */
    private static function order(Connection $connection, object $row): OrderSnapshot
    {
        $currency = (string) $row->currency;

        return new OrderSnapshot((string) $row->order_source, (string) $row->order_local_id, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '',
            $currency, new Money(0, $currency), [], true);
    }
}
