<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewItem;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * A refund's correction Fakturoid does not take as a second one (CORRECTION_EXISTS, ACC-13): aFina's ledger holds it
 * reserved and blocked, and its review stays open until the outcome is documented (Resolve and Dismiss are refused):
 *
 * - adopt(): a person issued it in Fakturoid's own screens and names that document; it is read from Fakturoid now and
 *   taken only when it is a correction of the same invoice, in its currency, for the reserved amount (within the
 *   rounding tolerance) and not the package's own correction. It is recorded in aFina's legal documents as a credit
 *   note that corrects the invoice, issued in the ledger by the external route with the person as actor and the
 *   document as evidence, and the refund counts as corrected;
 * - abandon(): no correction is due after all (a person's reason is required): the reservation is abandoned and the
 *   refund resolved with that reason.
 *
 * One document stands for one correction: the ledger refuses it for a second refund. A refund documented either way
 * is skipped when its delivery runs again (Refunds::handle()).
 *
 * The same for the rest of an unpaid invoice a cancelled order leaves after a partial correction (Corrections::
 * holdCancelRest(), the order's CORRECTION_EXISTS): adopted, the document `cancels` the invoice in aFina and its credit
 * is applied to the invoice while it is unpaid; either outcome closes the item alone, as there is no refund row.
 */
final class CorrectionAdoptions
{
    public const NOT_DUE = 'no_correction_due';

    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly FakturoidClients $clients,
        private readonly OrderReferences $references,
        private readonly Corrections $corrections,
        private readonly ReviewQueue $reviews,
        private readonly RefundLog $log,
        private readonly Settings $settings,
        private readonly ?RefundDeadlines $deadlines = null,
    ) {
    }

    /**
     * The refund row of an open CORRECTION_EXISTS item (null for a cancelled order's item) and the correction the ledger
     * holds blocked for it; null when there is none (no ledger, or one recorded meanwhile). When a person's outcome reached
     * the ledger but the item was not closed (a stop or a failure in between), that record is returned instead, so the
     * same action can be given again to close the item.
     *
     * @return array{row: ?object, record: CorrectionRecord, key: string, original: string, connection: Connection, order: OrderSnapshot}|null
     */
    public function blocked(ReviewItem $item): ?array
    {
        $ledger = $this->corrections->ledger();

        if ($ledger === null || $item->code !== ReviewRequired::CORRECTION_EXISTS) {
            return null;
        }

        if (preg_match('~^fakturoid_refund:([1-9]\d{0,18})$~', $item->subjectKey, $m) !== 1) {
            return $this->cancelled($item, $ledger);
        }

        $row = $this->log->byId((int) $m[1]);
        $connection = $this->connections->get($item->connectionId);

        if ($row === null || $connection === null || $row->status !== RefundLog::REVIEW || (string) $row->connection_id !== $item->connectionId || (int) $row->review_id !== $item->id) {
            return null;
        }

        $order = self::order($connection, $row);
        $original = $this->references->documentId($connection, $order);
        $key = Corrections::operationKey($connection, $order, (string) $row->fact_ref, (bool) $row->split);
        $record = $original === null ? null : $ledger->pending($original, $key) ?? $ledger->documented($original, $key, self::NOT_DUE);

        return $record === null ? null : ['row' => $row, 'record' => $record, 'key' => $key, 'original' => $original, 'connection' => $connection, 'order' => $order];
    }

    /**
     * The rest of a cancelled order's unpaid invoice held blocked for the order's item; the order as the item names it
     * in its details, and only when that is the item's subject.
     *
     * @return array{row: null, record: CorrectionRecord, key: string, original: string, connection: Connection, order: OrderSnapshot}|null
     */
    private function cancelled(ReviewItem $item, LedgerCorrections $ledger): ?array
    {
        ['order_source' => $source, 'order_local_id' => $localId, 'currency' => $currency] = $item->details + ['order_source' => null, 'order_local_id' => null, 'currency' => null];
        $connection = $this->connections->get($item->connectionId);

        if (!is_string($source) || !is_string($localId) || !is_string($currency) || CurrencyTable::exponent($currency) === null || $connection === null) {
            return null;
        }

        $order = self::snapshot($connection, $source, $localId, $currency);

        if (SubjectResolver::orderKey($order) !== $item->subjectKey || $this->references->invoice($connection, $order)?->currency !== $currency
            || ($original = $this->references->documentId($connection, $order)) === null) {
            return null;
        }

        $key = Corrections::operationKey($connection, $order, Corrections::CANCEL_REST);
        $record = $ledger->pending($original, $key) ?? $ledger->documented($original, $key, self::NOT_DUE);

        return $record === null ? null : ['row' => null, 'record' => $record, 'key' => $key, 'original' => $original, 'connection' => $connection, 'order' => $order];
    }

    /**
     * Takes the Fakturoid document `$document` (its id) as the correction the person issued by hand.
     *
     * @param array{row: ?object, record: CorrectionRecord, key: string, original: string, connection: Connection, order: OrderSnapshot} $blocked
     * @throws ReviewException
     */
    public function adopt(ReviewItem $item, array $blocked, string $document, string $actor, string $reason, bool $requireReason): ReviewItem
    {
        ['row' => $row, 'record' => $record, 'original' => $original, 'connection' => $connection, 'order' => $order] = $blocked;
        $client = $this->clients->forConnection($connection);
        self::refuseOther($item, $record, CorrectionRecord::ABANDONED, self::NOT_DUE);

        if (preg_match('~^\s*([1-9]\d{0,18})\s*$~', $document, $m) !== 1) {
            throw new ReviewException(Lang::get('review_adopt_document_id'));
        }

        try {
            $doc = (array) $client->get("invoices/{$m[1]}.json")->data;
        } catch (FakturoidException $e) {
            throw new ReviewException(Lang::get('review_adopt_unreadable', ['reason' => $e->deliveryReason()]));
        }

        $invoice = $this->references->invoice($connection, $order);
        $currency = $record->currency;
        $total = Decimal::minor($doc['total'] ?? null, $currency);
        $tolerance = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
        $own = $this->references->correction($connection, $order);

        $refused = match (true) {
            ($doc['document_type'] ?? null) !== InvoiceIssuer::CORRECTION || $invoice === null || (int) ($doc['correction_id'] ?? 0) !== $invoice->id => 'review_adopt_not_correction',
            ($doc['status'] ?? null) === 'cancelled' => 'review_adopt_cancelled',
            strtoupper((string) ($doc['currency'] ?? '')) !== $currency => 'review_adopt_currency',
            $own !== null && $own->id === (int) $doc['id'] => 'review_adopt_own',
            $total === null || abs($total - $record->netMinor) > $tolerance => 'review_adopt_amount',
            default => null,
        };

        if ($refused !== null) {
            throw new ReviewException(Lang::get($refused, ['id' => $m[1], 'amount' => $total === null ? '?' : RefundAllocation::decimal($total, $currency),
                'reserved' => RefundAllocation::decimal($record->netMinor, $currency), 'currency' => $currency]));
        }

        self::check($actor, $reason, $requireReason);
        $issued = IssuedInvoice::fromApi($doc, $currency);
        $unmatched = null;

        try {
            $recorded = $this->corrections->record($connection, $order, $issued, $client, OrderReferences::ROLE_CORRECTION . ':' . $issued->id, $record->relation);
            $adopted = $this->corrections->ledger()?->adopt($original, $record->key, $currency, $recorded['document_id'], $issued->issuedOn,
                mb_substr('Fakturoid correction ' . $issued->number . ' (id ' . $issued->id . ')', 0, 191), mb_substr($actor, 0, 64), $record->relation,
                $row === null ? 'cancel' : 'refund', $blocked['key']);

            if ($row === null) {
                $unmatched = $adopted === null ? null : $this->applyRest($client, $invoice, $adopted['id'], $original, $currency, $issued);
            } else {
                // The refund already paid the customer: the correction is settled against it now, as a refund's own correction is.
                $this->corrections->linkRefund($recorded['document_id'], (string) $row->refund_id);

                try {
                    if ($adopted !== null) {
                        $this->corrections->settleAdopted($adopted['id'], $row, $issued);
                    }
                } catch (CorrectionException|\InvalidArgumentException $e) {
                    // aFina does not know the refund (or it is not for this order): the settlement stays due in the ledger for a person, and the adoption stands.
                    $unmatched = Lang::get('review_adopt_unmatched', ['reason' => $e instanceof CorrectionException ? $e->reason : mb_substr($e->getMessage(), 0, 120)]);
                }
            }
        } catch (CorrectionException $e) {
            throw new ReviewException(Lang::get('review_adopt_refused', ['reason' => $e->reason]));
        } catch (FakturoidException $e) {
            throw new ReviewException(Lang::get('review_adopt_unreadable', ['reason' => $e->deliveryReason()]));
        }

        $close = fn () => $unmatched === null ? $this->reviews->resolve($item->id, $actor, $reason, $requireReason)
            : $this->reviews->resolveNoted($item->id, $actor, $reason, $requireReason, ['settlement_note' => $unmatched]);

        if ($row === null) {
            return $close();
        }

        $closed = $this->close($row, $item, ['status' => RefundLog::CORRECTED, 'decision' => RefundLog::ADOPTED, 'correction_id' => $issued->id, 'invoice_id' => $invoice->id], $close);
        $this->deadlines?->close($connection, $this->log->byId((int) $row->id) ?? $row, 'The refund is corrected by hand in Fakturoid.');

        return $closed;
    }

    /**
     * No correction is due for the refund after all: the reservation is abandoned, with the person's reason.
     *
     * @param array{row: ?object, record: CorrectionRecord, key: string, original: string, connection: Connection, order: OrderSnapshot} $blocked
     * @throws ReviewException
     */
    public function abandon(ReviewItem $item, array $blocked, string $actor, string $reason): ReviewItem
    {
        // A documented outcome: never without a reason, from any screen.
        self::check($actor, $reason, true);
        self::refuseOther($item, $blocked['record'], CorrectionRecord::ISSUED, ReviewActions::RECORD_EXTERNAL);

        try {
            if ($blocked['record']->status === CorrectionRecord::PENDING) {
                $this->corrections->ledger()?->abandon($blocked['record']->id, self::NOT_DUE);
            }
        } catch (CorrectionException $e) {
            throw new ReviewException(Lang::get('review_adopt_refused', ['reason' => $e->reason]));
        }

        if ($blocked['row'] === null) {
            return $this->reviews->dismiss($item->id, $actor, $reason);
        }

        return $this->close($blocked['row'], $item, ['status' => RefundLog::RESOLVED, 'decision' => RefundLog::NOT_DUE, 'resolution_reason' => mb_substr($reason, 0, 191), 'resolved_by' => mb_substr($actor, 0, 64),
            'resolved_at' => Carbon::now()], fn () => $this->reviews->dismiss($item->id, $actor, $reason));
    }

    /**
     * @param array<string, mixed> $values
     * @param \Closure(): ReviewItem $close
     * @throws ReviewException
     */
    private function close(object $row, ReviewItem $item, array $values, \Closure $close): ReviewItem
    {
        return $this->log->transaction(function ($db) use ($row, $item, $values, $close): ReviewItem {
            $marked = $db->table(RefundLog::TABLE)->where('id', $row->id)->where('status', RefundLog::REVIEW)->where('review_id', $item->id)
                ->update($values + ['updated_at' => Carbon::now()]);

            if ($marked !== 1) {
                throw new ReviewException(Lang::get('review_not_open', ['id' => $item->id]));
            }

            return $close();
        });
    }

    /** The ledger already holds the other outcome (`$status`): only that action closes the item now. */
    private static function refuseOther(ReviewItem $item, CorrectionRecord $record, string $status, string $action): void
    {
        if ($record->status === $status) {
            throw new ReviewException(Lang::get('review_outcome_recorded', ['id' => $item->id, 'action' => $action]));
        }
    }

    private static function check(string $actor, string $reason, bool $requireReason): void
    {
        if (trim($actor) === '' || strlen(trim($actor)) > 64 || ($requireReason && trim($reason) === '')) {
            throw new ReviewException(Lang::get('review_close_options'));
        }
    }

    /**
     * The adopted rest of a cancelled order's invoice applied to that invoice while Fakturoid shows it unpaid, as the
     * package's own cancel correction is (Corrections::applyToOriginal()). What aFina refuses is noted, and the adoption stands.
     */
    private function applyRest(FakturoidClient $client, IssuedInvoice $invoice, string $ledgerId, string $original, string $currency, IssuedInvoice $issued): ?string
    {
        if (!Corrections::unpaid((array) $client->get("invoices/{$invoice->id}.json")->data)) {
            return null;
        }

        $applied = $this->corrections->applyToOriginal($ledgerId, $original, $currency, $issued->issuedOn);

        return isset($applied['ledger_applied_error']) ? Lang::get('review_adopt_not_applied', ['reason' => $applied['ledger_applied_error']]) : null;
    }

    private static function order(Connection $connection, object $row): OrderSnapshot
    {
        return self::snapshot($connection, (string) $row->order_source, (string) $row->order_local_id, (string) $row->currency);
    }

    private static function snapshot(Connection $connection, string $source, string $localId, string $currency): OrderSnapshot
    {
        return new OrderSnapshot($source, $localId, null, 0, $connection->environment(), null, null, [], [], 0, 0, '', '',
            $currency, new Money(0, $currency), [], true);
    }
}
