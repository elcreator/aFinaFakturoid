<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Times;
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

    private bool $marks = false;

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
        string $paidOn, string $factRef, string $operationKey, ?string $eventId = null): ?PaymentIntent
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($connection, $documentId, $amountMinor, $remaining, $financePaymentId, $currency, $paidOn, $factRef, $operationKey, $eventId): ?PaymentIntent {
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
            $db->table(self::TABLE)->where('id', $intent->id)->update(['finance_payment_id' => $financePaymentId, 'event_id' => $eventId]);

            return $this->find($connection->id(), $operationKey);
        });
    }

    public static function lockName(string $financePaymentId): string
    {
        return 'afinafakturoid:finance-payment:' . $financePaymentId;
    }

    /** Runs $run under the named lock of the Finance payment, in a transaction of its own. */
    public function underLock(string $financePaymentId, \Closure $run): void
    {
        $this->db()->transaction(static function (ConnectionInterface $db) use ($financePaymentId, $run): void {
            Locks::hold($db, self::lockName($financePaymentId));
            $run();
        });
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

    /** The first intent of a Finance payment in the connection (the lowest id): it alone exports under the payment's uuid. */
    public function firstOf(string $connectionId, string $financePaymentId): ?PaymentIntent
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('finance_payment_id', $financePaymentId)->orderBy('id')->first();

        return $row === null ? null : PaymentIntent::fromRow($row);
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

            if ($taken !== null || $own === null || ($own->payment_id !== null && (int) $own->payment_id !== $paymentId)
                || Advances::isCaptured($db, $intent->connectionId, $paymentId)) {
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

    /**
     * Whether the intent's payment may stand in Fakturoid without its answer being known. Known are: bound; refused or
     * voided; never sent; and an operation set back to pending, whose last attempt left nothing behind.
     */
    public function inDoubt(PaymentIntent $intent): bool
    {
        $row = $this->db()->table(self::TABLE)->where('id', $intent->id)->first();

        if ($row === null || $row->status !== self::PENDING || $row->payment_id !== null || $row->sent_at === null) {
            return false;
        }

        $key = PaymentPoster::idempotencyKey((string) $row->operation_key, (int) $row->amount_minor);

        return ((new OperationQueries())->states([$key])[$key] ?? null) !== OperationState::PENDING;
    }

    /** The Finance payment of the intent a Fakturoid payment is bound to: the gateway capture posted on the document. */
    public function financePaymentOf(string $connectionId, int $documentId, int $paymentId): ?string
    {
        $id = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->where('payment_id', $paymentId)->value('finance_payment_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Fakturoid payment ids of the document that are not free to adopt: bound to intents, or bank payments captured
     * into Finance (FK08), which a gateway payment of the same amount and day must never take over.
     *
     * @return list<int>
     */
    public function boundPayments(string $connectionId, int $documentId): array
    {
        $bound = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->whereNotNull('payment_id')
            ->pluck('payment_id')->map(static fn ($id) => (int) $id)->values()->all();

        return array_values(array_unique([...$bound, ...Advances::capturedPayments($this->db(), $connectionId, $documentId)]));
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

            if (Advances::isCaptured($db, $connectionId, $paymentId)) {
                return false;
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
     * Notes that the intent's payment is about to be sent: the window it may appear in.
     *
     * @return array<string, mixed> what was there before (`first_sent_at`, `sent_at` and their seconds), for restoreSent()
     */
    public function markSent(PaymentIntent $intent, \DateTimeInterface $at): array
    {
        $first = Times::columns($this->db(), self::TABLE, 'first_sent_at', $at);
        $last = Times::columns($this->db(), self::TABLE, 'sent_at', $at, Times::LATER);
        $row = $this->db()->table(self::TABLE)->where('id', $intent->id)->first(array_keys($first + $last));
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(($row?->first_sent_at === null ? $first : []) + $last + ['updated_at' => Carbon::now()]);

        return $row === null ? array_fill_keys(array_keys($first + $last), null) : (array) $row;
    }

    /** aFina could not end the intent's export as failed although nothing was sent: fakturoid:poll tries again. */
    public function exportUnended(PaymentIntent $intent): void
    {
        if (!$this->exportMarks()) {
            return;
        }

        $this->db()->table(self::TABLE)->where('id', $intent->id)->whereNull('export_unended_at')->update(['export_unended_at' => Carbon::now()]);
    }

    /** Before the intent is sent again: its export opens anew, and no retry may end it meanwhile. */
    public function exportReopened(PaymentIntent $intent): void
    {
        if (!$this->exportMarks()) {
            return;
        }

        $this->db()->table(self::TABLE)->where('id', $intent->id)->whereNotNull('export_unended_at')->update(['export_unended_at' => null]);
    }

    /** A retry that could not end the export: the intent goes behind the other marked ones, so it never holds them back. */
    public function deferExport(PaymentIntent $intent): void
    {
        if (!$this->exportMarks()) {
            return;
        }

        $this->db()->table(self::TABLE)->where('id', $intent->id)->whereNotNull('export_unended_at')->update(['export_unended_at' => Carbon::now()]);
    }

    /** @return list<PaymentIntent> the intents whose export still has to end as failed, oldest first */
    public function unendedExports(int $limit): array
    {
        if (!$this->exportMarks()) {
            return [];
        }

        return $this->db()->table(self::TABLE)->whereNotNull('export_unended_at')->orderBy('export_unended_at')->orderBy('id')->limit($limit)->get()
            ->map(static fn (object $r) => PaymentIntent::fromRow($r))->values()->all();
    }

    /**
     * Runs $end under the lock of the intent's row while its export is still unended, then clears the mark. The lock
     * holds back exportReopened(), so a send that opens the export again always comes after the end, never before.
     *
     * @param \Closure(): void $end
     */
    public function endExport(PaymentIntent $intent, \Closure $end): bool
    {
        if (!$this->exportMarks()) {
            return false;
        }

        return $this->db()->transaction(function (ConnectionInterface $db) use ($intent, $end): bool {
            if (!$db->table(self::TABLE)->where('id', $intent->id)->whereNotNull('export_unended_at')->lockForUpdate()->exists()) {
                return false;
            }

            $end();
            $db->table(self::TABLE)->where('id', $intent->id)->update(['export_unended_at' => null]);

            return true;
        });
    }

    /**
     * Undoes markSent() for an attempt that did not leave.
     *
     * @param array<string, mixed> $previous
     */
    public function restoreSent(PaymentIntent $intent, array $previous): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update($previous + ['updated_at' => Carbon::now()]);
    }

    /**
     * Sorts the payments Fakturoid lists on a document (inbound sync, rule 3) under the lock of the document's intent
     * rows, and binds what is the package's own, by PaymentPoster's rules:
     *
     * - a payment bound to an intent is `own`; `changed` when its amount or `paid_on` is no longer the intent's;
     * - another payment can only be an intent's if that intent is pending, unbound, of the same amount, currency and
     *   `paid_on`, and was sent: its window runs from its first send to `$marginSeconds` after its last send. An
     *   intent never sent binds nothing, and a payment recorded before the first send is not the intent's;
     * - a payment that is the only one in the window of exactly one intent, whose window has passed, is bound (`own`);
     * - one in a window that has not passed yet is `pending`: the write may still land, nothing is decided;
     * - one in a passed window that cannot be told apart (several payments or intents, no `created_at`) is
     *   `ambiguous`, nothing bound; a payment without a readable amount is `ambiguous` too;
     * - every other payment is `foreign`;
     * - `removed`: payments bound to intents that the document no longer lists.
     *
     * @param list<array{id: int, amount_minor: ?int, paid_on: ?string, created_at?: ?string}> $payments
     * @return array{own: list<int>, foreign: list<int>, ambiguous: list<int>, pending: list<int>, changed: list<int>, removed: list<int>}
     */
    public function classify(string $connectionId, int $documentId, string $currency, array $payments, int $marginSeconds = 150, ?\DateTimeInterface $now = null): array
    {
        $now = ($now === null ? Carbon::now() : Carbon::instance($now))->getTimestamp();

        return $this->db()->transaction(function (ConnectionInterface $db) use ($connectionId, $documentId, $currency, $payments, $marginSeconds, $now): array {
            $rows = $db->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->lockForUpdate()->orderBy('id')->get();
            $bound = [];

            foreach ($rows as $row) {
                if ($row->payment_id !== null) {
                    $bound[(int) $row->payment_id] = $row;
                }
            }

            // Bank payments captured into Finance are never the package's own, whatever intent they resemble.
            $captured = Advances::capturedPayments($db, $connectionId, $documentId);
            $out = ['own' => [], 'foreign' => [], 'ambiguous' => [], 'pending' => [], 'changed' => [], 'removed' => []];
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
                } elseif (in_array($payment['id'], $captured, true)) {
                    $out['foreign'][] = $payment['id'];
                } elseif ($payment['amount_minor'] === null || $payment['paid_on'] === null) {
                    $out['ambiguous'][] = $payment['id'];
                } else {
                    $groups[$payment['amount_minor'] . '|' . $payment['paid_on']][] = $payment;
                }
            }

            $time = static fn (mixed $v): ?int => is_string($v) && $v !== '' && strtotime($v) !== false ? strtotime($v) : null;

            foreach ($groups as $key => $group) {
                [$amount, $paidOn] = explode('|', $key, 2);
                $windows = [];

                foreach ($rows as $r) {
                    if ($r->status === self::PENDING && $r->payment_id === null && $r->sent_at !== null && (int) $r->amount_minor === (int) $amount
                        && strtoupper((string) $r->currency) === strtoupper($currency) && substr((string) $r->paid_on, 0, 10) === $paidOn) {
                        // Where a row allows two moments (the hour the clocks repeat) the wider window: own money is never taken for a bank payment.
                        $sent = (int) Times::read($r, 'sent_at', Times::LATER)?->getTimestamp();
                        $from = (int) (Times::read($r, 'first_sent_at', Times::EARLIER) ?? Times::read($r, 'sent_at', Times::EARLIER))?->getTimestamp();
                        $windows[(int) $r->id] = ['from' => $from, 'until' => $sent + $marginSeconds, 'passed' => $now > $sent + $marginSeconds];
                    }
                }

                if ($windows === []) {
                    array_push($out['foreign'], ...array_column($group, 'id'));

                    continue;
                }

                // Which windows each payment falls in; a payment without created_at may be in any of them.
                $in = [];

                foreach ($group as $payment) {
                    $created = $time($payment['created_at'] ?? null);
                    $in[$payment['id']] = array_keys(array_filter($windows, static fn (array $w) => $created === null || ($created >= $w['from'] && $created <= $w['until'])));
                }

                foreach ($group as $payment) {
                    $id = $payment['id'];
                    $intents = $in[$id];

                    if ($intents === []) {
                        $out['foreign'][] = $id;

                        continue;
                    }

                    $sole = count($intents) === 1 && $time($payment['created_at'] ?? null) !== null
                        && count(array_filter($in, static fn (array $ids) => in_array($intents[0], $ids, true))) === 1;

                    if (!array_reduce($intents, static fn (bool $all, int $intent) => $all && $windows[$intent]['passed'], true)) {
                        $out['pending'][] = $id;
                    } elseif ($sole) {
                        $db->table(self::TABLE)->where('id', $intents[0])->update(['payment_id' => $id, 'status' => self::POSTED, 'updated_at' => Carbon::now()]);
                        $out['own'][] = $id;
                    } else {
                        $out['ambiguous'][] = $id;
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

    /**
     * Whether the migration that adds `export_unended_at` has run: until then payments post as before, unmarked. Only
     * a found column is remembered, so a long-running worker sees it once the migration runs.
     */
    private function exportMarks(): bool
    {
        return $this->marks = $this->marks || $this->db()->getSchemaBuilder()->hasColumn(self::TABLE, 'export_unended_at');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
