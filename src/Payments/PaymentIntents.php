<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Support\Locks;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The package's own payments posted to Fakturoid, recorded before they are sent (spec §4.2 rule 3, table
 * `fakturoid_payment_intents`). The inbound side (FK06: classify(), FK08) asks before it captures a Fakturoid payment:
 * a payment whose id is bound to an intent, or that matches a pending intent of the same document by amount,
 * currency and `paid_on`, is the package's own and is never captured. bind() and own() take the intent rows under a
 * lock, so an answer to `payment.create` cannot slip between the inbound check and its capture.
 */
final class PaymentIntents
{
    public const TABLE = 'fakturoid_payment_intents';

    public const PENDING = 'pending';
    public const POSTED = 'posted';
    public const FAILED = 'failed';
    /** Never sent and not to be: its capture was refunded in full before it could be posted. */
    public const VOID = 'void';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /**
     * Records the intent unless it exists (one per connection and operation key) and answers it. Called outside any
     * transaction, before the operation runs, so the intent is committed before anything is sent.
     */
    public function open(Connection $connection, int $documentId, int $amountMinor, string $currency, string $paidOn, string $factRef, string $operationKey): PaymentIntent
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'document_id' => $documentId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'paid_on' => $paidOn,
            'fact_ref' => Capture::ref($factRef),
            'operation_key' => $operationKey,
            'status' => self::PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        // A refused attempt is tried again only after the cause was fixed; until it is sent again it is pending.
        $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('operation_key', $operationKey)
            ->where('status', self::FAILED)->whereNull('payment_id')->update(['status' => self::PENDING, 'updated_at' => $now]);

        return $this->find($connection->id(), $operationKey) ?? throw new \RuntimeException('The payment intent was not stored.');
    }

    /**
     * The capture's intent: the one stored for the key, else a new one for what is left of its Finance payment.
     * `$remaining` is that payment's captured less refunded amount (null without Finance: the capture's amount is
     * taken); the other captures' intents of the payment (pending or posted) are subtracted under a lock, so two
     * captures never claim the same money. Null when nothing is left and no intent exists.
     */
    public function claim(Connection $connection, int $documentId, int $amountMinor, ?int $remaining, ?string $financePaymentId, string $currency,
        string $paidOn, string $factRef, string $operationKey): ?PaymentIntent
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($connection, $documentId, $amountMinor, $remaining, $financePaymentId, $currency, $paidOn, $factRef, $operationKey): ?PaymentIntent {
            $existing = $this->find($connection->id(), $operationKey);

            if ($existing !== null && ($existing->status !== self::FAILED || $existing->paymentId !== null)) {
                return $existing;
            }

            if ($remaining !== null && $financePaymentId !== null) {
                // Without it two first captures of a payment both see no claims (no row to lock yet).
                Locks::hold($db, self::lockName($financePaymentId));
                $amountMinor = min($existing->amountMinor ?? $amountMinor, max(0, $remaining - $this->claimed($financePaymentId, $operationKey)));
            }

            // A refused attempt sent nothing: it is retried at what is left now, or voided when nothing is.
            if ($existing !== null) {
                $db->table(self::TABLE)->where('id', $existing->id)->update(['status' => $amountMinor > 0 ? self::PENDING : self::VOID,
                    'amount_minor' => $amountMinor > 0 ? $amountMinor : $existing->amountMinor, 'updated_at' => Carbon::now()]);

                return $this->find($connection->id(), $operationKey);
            }

            if ($remaining !== null && $financePaymentId !== null) {

                if ($amountMinor === 0) {
                    return null;
                }
            }

            $intent = $this->open($connection, $documentId, $amountMinor, $currency, $paidOn, $factRef, $operationKey);
            $db->table(self::TABLE)->where('id', $intent->id)->update(['finance_payment_id' => $financePaymentId]);

            return $intent;
        });
    }

    public static function lockName(string $financePaymentId): string
    {
        return 'afinafakturoid:finance-payment:' . $financePaymentId;
    }

    /**
     * What the other captures' intents of a Finance payment hold, pending or posted, in every connection. A plain
     * read: the named lock of the payment serialises claims (PostgreSQL locks no rows of an aggregate).
     */
    public function claimed(string $financePaymentId, string $exceptKey): int
    {
        return (int) $this->db()->table(self::TABLE)->where('finance_payment_id', $financePaymentId)
            ->where('operation_key', '!=', $exceptKey)->whereIn('status', [self::PENDING, self::POSTED])->sum('amount_minor');
    }

    /**
     * For a pending attempt known not to have landed, about to be sent: lowers it under the lock to what is left of
     * its Finance payment, voiding it when nothing is. Answers the amount to send (0: voided).
     */
    public function reprice(PaymentIntent $intent, int $remaining, string $financePaymentId): int
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($intent, $remaining, $financePaymentId): int {
            Locks::hold($db, self::lockName($financePaymentId));
            $amount = min($intent->amountMinor, max(0, $remaining - $this->claimed($financePaymentId, $intent->operationKey)));

            if ($amount !== $intent->amountMinor) {
                $db->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->whereNull('payment_id')->update($amount > 0
                    ? ['amount_minor' => $amount, 'updated_at' => Carbon::now()] : ['status' => self::VOID, 'updated_at' => Carbon::now()]);
            }

            return $amount;
        });
    }

    /** A pending intent proven never sent, whose capture is refunded in full now. */
    public function void(PaymentIntent $intent): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->whereNull('payment_id')
            ->update(['status' => self::VOID, 'updated_at' => Carbon::now()]);
    }

    public function find(string $connectionId, string $operationKey): ?PaymentIntent
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('operation_key', $operationKey)->first();

        return $row === null ? null : PaymentIntent::fromRow($row);
    }

    /**
     * Binds a Fakturoid payment to the intent and marks it posted. Idempotent for the same payment; false when the
     * payment is already bound to another intent of the document, or the intent to another payment.
     */
    public function bind(PaymentIntent $intent, int $paymentId): bool
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($intent, $paymentId): bool {
            $rows = $db->table(self::TABLE)->where('connection_id', $intent->connectionId)->where('document_id', $intent->documentId)->lockForUpdate()->get();
            $taken = $rows->first(static fn (object $r) => (int) $r->payment_id === $paymentId && (int) $r->id !== $intent->id);
            $own = $rows->first(static fn (object $r) => (int) $r->id === $intent->id);

            if ($taken !== null || $own === null || ($own->payment_id !== null && (int) $own->payment_id !== $paymentId)) {
                return false;
            }

            $db->table(self::TABLE)->where('id', $intent->id)->update(['payment_id' => $paymentId, 'status' => self::POSTED, 'updated_at' => Carbon::now()]);

            return true;
        });
    }

    public function fail(PaymentIntent $intent): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->update(['status' => self::FAILED, 'updated_at' => Carbon::now()]);
    }

    /** @return list<int> Fakturoid payment ids already bound to intents of the document */
    public function boundPayments(string $connectionId, int $documentId): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->whereNotNull('payment_id')
            ->pluck('payment_id')->map(static fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Whether a payment read from Fakturoid on the document is the package's own (rule 3): its id is bound, or it
     * matches a pending intent by amount, currency and `paid_on`; a match is bound to that intent at once.
     */
    public function own(string $connectionId, int $documentId, int $paymentId, int $amountMinor, string $currency, string $paidOn): bool
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($connectionId, $documentId, $paymentId, $amountMinor, $currency, $paidOn): bool {
            $rows = $db->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->lockForUpdate()->orderBy('id')->get();

            if ($rows->contains(static fn (object $r) => (int) $r->payment_id === $paymentId)) {
                return true;
            }

            $match = $rows->first(static fn (object $r) => $r->status === self::PENDING && $r->payment_id === null && (int) $r->amount_minor === $amountMinor
                && strtoupper((string) $r->currency) === strtoupper($currency) && substr((string) $r->paid_on, 0, 10) === $paidOn);

            if ($match === null) {
                return false;
            }

            $db->table(self::TABLE)->where('id', $match->id)->update(['payment_id' => $paymentId, 'status' => self::POSTED, 'updated_at' => Carbon::now()]);

            return true;
        });
    }

    /**
     * Sorts the payments Fakturoid lists on a document (inbound sync, rule 3) under the lock of the document's intent
     * rows, and binds what is the package's own:
     *
     * - a payment bound to an intent is `own`; `changed` when its amount or `paid_on` is no longer the intent's;
     * - the other payments and the pending unbound intents are grouped by amount, currency and `paid_on`: a group
     *   with no more payments than intents is bound pair by pair, oldest first (`own`); one without intents is
     *   `foreign`; one with more payments than intents cannot be told apart and is `ambiguous`, nothing bound;
     * - a payment without a readable amount is `ambiguous`;
     * - `removed`: payments bound to intents that the document no longer lists.
     *
     * @param list<array{id: int, amount_minor: ?int, paid_on: ?string}> $payments
     * @return array{own: list<int>, foreign: list<int>, ambiguous: list<int>, changed: list<int>, removed: list<int>}
     */
    public function classify(string $connectionId, int $documentId, string $currency, array $payments): array
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($connectionId, $documentId, $currency, $payments): array {
            $rows = $db->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->lockForUpdate()->orderBy('id')->get();
            $bound = [];

            foreach ($rows as $row) {
                if ($row->payment_id !== null) {
                    $bound[(int) $row->payment_id] = $row;
                }
            }

            $out = ['own' => [], 'foreign' => [], 'ambiguous' => [], 'changed' => [], 'removed' => []];
            $listed = [];
            $groups = [];
            usort($payments, static fn (array $a, array $b) => $a['id'] <=> $b['id']);

            foreach ($payments as $payment) {
                $listed[] = $payment['id'];

                if (isset($bound[$payment['id']])) {
                    $row = $bound[$payment['id']];
                    $out['own'][] = $payment['id'];

                    if ($payment['amount_minor'] !== (int) $row->amount_minor || $payment['paid_on'] !== substr((string) $row->paid_on, 0, 10)) {
                        $out['changed'][] = $payment['id'];
                    }
                } elseif ($payment['amount_minor'] === null || $payment['paid_on'] === null) {
                    $out['ambiguous'][] = $payment['id'];
                } else {
                    $groups[$payment['amount_minor'] . '|' . $payment['paid_on']][] = $payment['id'];
                }
            }

            $now = Carbon::now();

            foreach ($groups as $key => $ids) {
                [$amount, $paidOn] = explode('|', $key, 2);
                $intents = $rows->filter(static fn (object $r) => $r->status === self::PENDING && $r->payment_id === null && (int) $r->amount_minor === (int) $amount
                    && strtoupper((string) $r->currency) === strtoupper($currency) && substr((string) $r->paid_on, 0, 10) === $paidOn)->values();

                if ($intents->isEmpty()) {
                    array_push($out['foreign'], ...$ids);
                } elseif (count($ids) > $intents->count()) {
                    array_push($out['ambiguous'], ...$ids);
                } else {
                    foreach ($ids as $i => $id) {
                        $db->table(self::TABLE)->where('id', $intents[$i]->id)->update(['payment_id' => $id, 'status' => self::POSTED, 'updated_at' => $now]);
                        $out['own'][] = $id;
                    }
                }
            }

            $out['removed'] = array_values(array_diff(array_keys($bound), $listed));

            foreach ($out as $class => $ids) {
                sort($ids);
                $out[$class] = array_values($ids);
            }

            return $out;
        });
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
