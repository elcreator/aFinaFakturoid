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
 *
 * The same for a credit note of the package that stands in Fakturoid, which aFina's ledger still refuses after a person
 * accepted its total (CORRECTION_NOT_RECORDED, Corrections::notRecorded()): adopted, the credit note itself or another one
 * issued by hand is recorded by the external route; abandoned, the credit note stays in Fakturoid and in aFina's legal
 * documents, and the ledger does not count it. The refund's row is corrected already and is not changed.
 *
 * What aFina could not settle of an adopted correction stays due in its ledger, and the closed item keeps why, the refund
 * and a link to aFina's screen where a person settles it (ACC-13fk-match). settlement() reads the ledger, so a settlement
 * by hand shows at once and no copy of it can go stale.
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

        if ($ledger !== null && $item->code === ReviewRequired::CORRECTION_NOT_RECORDED) {
            return $this->standing($item, $ledger);
        }

        if ($ledger === null || $item->code !== ReviewRequired::CORRECTION_EXISTS) {
            return null;
        }

        if (preg_match('~^fakturoid_refund:([1-9]\d{0,18})$~', $item->subjectKey, $m) !== 1) {
            return $this->cancelled($item, $ledger);
        }

        $row = $this->log->byId((int) $m[1]);

        return $row === null || $row->status !== RefundLog::REVIEW ? null : $this->held($item, $row, $ledger);
    }

    /**
     * How the correction a person recorded for the item is settled now: `due_minor` is what is still open, `link` where a
     * person settles it. Null when the item has no such correction.
     *
     * @return array{correction: string, amount_minor: int, due_minor: int, currency: string, link: ?string}|null
     */
    public function settlement(ReviewItem $item): ?array
    {
        $ledger = $this->corrections->ledger();

        if ($ledger === null || $item->code !== ReviewRequired::CORRECTION_EXISTS) {
            return null;
        }

        if (preg_match('~^fakturoid_refund:([1-9]\d{0,18})$~', $item->subjectKey, $m) !== 1) {
            $held = $this->cancelled($item, $ledger);
        } else {
            $row = $this->log->byId((int) $m[1]);
            $held = $row === null || $row->decision !== RefundLog::ADOPTED ? null : $this->held($item, $row, $ledger);
        }

        $record = $held['record'] ?? null;

        if ($record?->status !== CorrectionRecord::ISSUED) {
            return null;
        }

        $due = LedgerCorrections::dueOf($record);

        return ['correction' => $record->id, 'amount_minor' => abs($record->netMinor), 'due_minor' => $due, 'currency' => $record->currency,
            'link' => $due > 0 ? LedgerCorrections::settleLink($held['original'], $record->id) : null];
    }

    /**
     * The correction the ledger holds for the refund row of the item, blocked or documented.
     *
     * @return array{row: object, record: CorrectionRecord, key: string, original: string, connection: Connection, order: OrderSnapshot}|null
     */
    private function held(ReviewItem $item, object $row, LedgerCorrections $ledger): ?array
    {
        $connection = $this->connections->get($item->connectionId);

        if ($connection === null || (string) $row->connection_id !== $item->connectionId || (int) $row->review_id !== $item->id) {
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
     * The reservation of a credit note that stands in Fakturoid (`standing`: its id), or the outcome documented for it;
     * the refund's row when it names that credit note already, `cancel` for a cancelled order's.
     *
     * @return array<string, mixed>|null
     */
    private function standing(ReviewItem $item, LedgerCorrections $ledger): ?array
    {
        ['order_source' => $source, 'order_local_id' => $localId, 'currency' => $currency, 'correction_id' => $correction] = $item->details
            + ['order_source' => null, 'order_local_id' => null, 'currency' => null, 'correction_id' => null];
        $connection = $this->connections->get($item->connectionId);

        if (!is_string($source) || !is_string($localId) || !is_string($currency) || !is_int($correction) || $connection === null || ($key = $this->corrections->keyOf($connection, $correction)) === null) {
            return null;
        }

        $order = self::snapshot($connection, $source, $localId, $currency);

        if (SubjectResolver::orderKey($order) !== $item->subjectKey || ($original = $this->references->documentId($connection, $order)) === null) {
            return null;
        }

        $record = $ledger->reserved($original, $key)[0] ?? $ledger->documented($original, $key, self::NOT_DUE);

        return $record === null ? null : ['row' => $this->log->ofCorrection($connection->id(), $source, $localId, $correction), 'record' => $record, 'key' => $key,
            'original' => $original, 'connection' => $connection, 'order' => $order, 'standing' => $correction,
            'cancel' => $key === Corrections::operationKey($connection, $order, Corrections::CANCEL)];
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
        $standing = $blocked['standing'] ?? null;
        // The package's own credit note, whose total a person accepted already.
        $itself = $standing !== null && $standing === (int) ($doc['id'] ?? 0);
        $cancel = $blocked['cancel'] ?? $row === null;

        $refused = match (true) {
            ($doc['document_type'] ?? null) !== InvoiceIssuer::CORRECTION || $invoice === null || (int) ($doc['correction_id'] ?? 0) !== $invoice->id => 'review_adopt_not_correction',
            ($doc['status'] ?? null) === 'cancelled' => 'review_adopt_cancelled',
            strtoupper((string) ($doc['currency'] ?? '')) !== $currency => 'review_adopt_currency',
            !$itself && $own !== null && $own->id === (int) $doc['id'] => 'review_adopt_own',
            $total === null || (!$itself && abs($total - $record->netMinor) > $tolerance) => 'review_adopt_amount',
            default => null,
        };

        if ($refused !== null) {
            throw new ReviewException(Lang::get($refused, ['id' => $m[1], 'amount' => $total === null ? '?' : RefundAllocation::decimal($total, $currency),
                'reserved' => RefundAllocation::decimal($record->netMinor, $currency), 'currency' => $currency]));
        }

        self::check($actor, $reason, $requireReason);
        $issued = IssuedInvoice::fromApi($doc, $currency)->withMail(IssuedInvoice::FOUND);
        $note = [];

        try {
            $recorded = $this->corrections->record($connection, $order, $issued, $client,
                OrderReferences::ROLE_CORRECTION . ($itself ? '' : ':' . $issued->id), $record->relation);
            // Once more under the lock: a delivery may have recorded the credit note, or another person released it, meanwhile.
            $adopted = Corrections::underLock($original, function () use ($standing, $item, $original, $record, $currency, $recorded, $issued, $actor, $cancel, $blocked): ?array {
                $standing === null || $this->sameRecord($original, $blocked['key'], $record);

                return $this->corrections->ledger()?->adopt($original, $record->key, $currency, $recorded['document_id'], $issued->issuedOn,
                mb_substr('Fakturoid correction ' . $issued->number . ' (id ' . $issued->id . ')', 0, 191), mb_substr($actor, 0, 64), $record->relation,
                    $cancel ? 'cancel' : 'refund', $blocked['key']);
            });

            if ($cancel) {
                $unapplied = $adopted === null ? null : $this->applyRest($client, $invoice, $adopted['id'], $original, $currency, $issued);
                $note = $unapplied === null ? [] : self::open($unapplied, $adopted['id'], $original);
            } elseif ($row !== null) {
                // The refund already paid the customer: the correction is settled against it now, as a refund's own correction is.
                $this->corrections->linkRefund($recorded['document_id'], (string) $row->refund_id);

                $note = $adopted === null ? [] : $this->settle($adopted['id'], $original, $row, $issued);
            }
        } catch (CorrectionException $e) {
            throw new ReviewException(Lang::get('review_adopt_refused', ['reason' => $e->reason]));
        } catch (FakturoidException $e) {
            throw new ReviewException(Lang::get('review_adopt_unreadable', ['reason' => $e->deliveryReason()]));
        }

        $close = fn () => $note === [] ? $this->reviews->resolve($item->id, $actor, $reason, $requireReason)
            : $this->reviews->resolveNoted($item->id, $actor, $reason, $requireReason, $note);

        if ($row === null || $standing !== null) {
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

        $standing = isset($blocked['standing']);

        try {
            if ($standing) {
                Corrections::underLock($blocked['original'], function () use ($blocked): void {
                    if ($blocked['record']->status !== CorrectionRecord::PENDING) {
                        return;
                    }

                    $this->sameRecord($blocked['original'], $blocked['key'], $blocked['record']);

                    // Each key under the operation's own is this refund's: one left pending would hold its amount with nobody to ask.
                    foreach ($this->corrections->ledger()?->reserved($blocked['original'], $blocked['key']) ?? [] as $held) {
                        $this->corrections->ledger()?->abandon($held->id, self::NOT_DUE);
                    }
                });
            } elseif ($blocked['record']->status === CorrectionRecord::PENDING) {
                $this->corrections->ledger()?->abandon($blocked['record']->id, self::NOT_DUE);
            }
        } catch (CorrectionException $e) {
            throw new ReviewException(Lang::get('review_adopt_refused', ['reason' => $e->reason]));
        }

        if ($blocked['row'] === null || $standing) {
            return $this->reviews->dismiss($item->id, $actor, $reason);
        }

        return $this->close($blocked['row'], $item, ['status' => RefundLog::RESOLVED, 'decision' => RefundLog::NOT_DUE, 'resolution_reason' => mb_substr($reason, 0, 191), 'resolved_by' => mb_substr($actor, 0, 64)]
            + $this->log->resolution(Carbon::now()), fn () => $this->reviews->dismiss($item->id, $actor, $reason));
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

    /** @throws CorrectionException when the reservation is no longer pending: a delivery or another person was first */
    private function sameRecord(string $original, string $key, CorrectionRecord $record): void
    {
        if ($record->status === CorrectionRecord::PENDING && !in_array($record->id, array_column($this->corrections->ledger()?->reserved($original, $key) ?? [], 'id'), true)) {
            throw new CorrectionException('not_pending', "Correction {$record->id} is no longer pending.");
        }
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

    /**
     * Settles the adopted correction against the refund that already paid the customer. When aFina refuses (it does not know
     * the refund, or it is another order's, used up or in another currency) or a part stays open, the adoption stands and
     * the answer is what the closed item keeps for the person who settles the rest by hand. The ledger decides what is
     * open: a person may have settled it meanwhile, which is no refusal to tell.
     *
     * @return array<string, string>
     */
    private function settle(string $ledgerId, string $original, object $row, IssuedInvoice $issued): array
    {
        $refused = null;

        try {
            $this->corrections->settleAdopted($ledgerId, $row, $issued);
        } catch (CorrectionException|\InvalidArgumentException $e) {
            $refused = $e instanceof CorrectionException ? $e->reason : 'invalid';
        }

        $due = $this->corrections->ledger()?->due($ledgerId) ?? 0;

        if ($due === 0) {
            return [];
        }

        $currency = (string) $row->currency;
        $note = $refused === null ? Lang::get('review_adopt_part_open', ['amount' => RefundAllocation::decimal($due, $issued->currency), 'currency' => $issued->currency])
            : Lang::get('review_adopt_unmatched', ['reason' => Lang::has('review_settle_' . $refused) ? Lang::get('review_settle_' . $refused) : $refused]);

        return self::open($note, $ledgerId, $original) + [
            'settlement_refund' => (string) ((bool) $row->manual ? $row->fact_ref : $row->refund_id),
            'settlement_refund_amount' => RefundAllocation::decimal((int) $row->amount_minor, $currency) . ' ' . $currency,
            'settlement_refunded_on' => Carbon::parse((string) $row->refunded_on)->toDateString(),
            'settlement_evidence' => 'Fakturoid correction ' . $issued->number . ' (id ' . $issued->id . ')',
        ];
    }

    /** @return array<string, string> what the closed item keeps of a settlement still open */
    private static function open(string $note, string $ledgerId, string $original): array
    {
        return array_filter(['settlement_note' => $note, 'settlement_link' => LedgerCorrections::settleLink($original, $ledgerId), 'settlement_correction' => $ledgerId]);
    }

    /**
     * What the person who just recorded the correction is told when its settlement stays open: the note, and what to look
     * for on aFina's Documents tab. Null when nothing is open.
     */
    public static function notice(ReviewItem $closed): ?string
    {
        $d = $closed->details;

        if (!is_string($d['settlement_note'] ?? null)) {
            return null;
        }

        parse_str((string) parse_url((string) ($d['settlement_link'] ?? ''), PHP_URL_QUERY), $query);

        return $d['settlement_note'] . (!is_string($query['number'] ?? null) ? '' : ' ' . Lang::get('review_settle_where', ['invoice' => $query['number']]))
            . (!isset($d['settlement_refund']) ? '' : ' ' . Lang::get('review_settle_refund', ['refund' => $d['settlement_refund'],
                'amount' => $d['settlement_refund_amount'] ?? '?', 'day' => $d['settlement_refunded_on'] ?? '?']));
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
