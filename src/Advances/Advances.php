<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The payments of the package's proformas (table `fakturoid_advances`, spec §11.5): one row per Fakturoid payment,
 * the package's own (a gateway capture posted on the proforma, §12.2) or a bank payment captured into Finance
 * (§12.3). Each row keeps the amount, `received_on` (Fakturoid's `paid_on`), the Finance payment, the tax document,
 * the deadline for it and its status; a bank payment also the ledger kind fixed at its capture, or why its capture
 * is held for a person. Written under the proforma's named lock (CaptureRecorder, TaxDocuments).
 */
final class Advances
{
    public const TABLE = 'fakturoid_advances';

    public const AWAITING = 'awaiting_document';
    public const DOCUMENTED = 'documented';
    public const NOT_REQUIRED = 'not_required';
    public const OVERDUE = 'overdue';

    public const OWN = 'own';
    public const BANK = 'bank';

    public const CAPTURED = 'captured';
    public const HELD = 'held';
    /** A person dismissed the held capture: this money is never written to the shop. */
    public const NOT_CAPTURED = 'not_captured';
    /** Captured, then removed in Fakturoid: a review, no reversal (KR-17). */
    public const REMOVED = 'removed';
    /** The hold_reason of a removed row whose withdrawal aFina's ledger refused: asked again on later passes. */
    public const WITHDRAW_PENDING = 'ledger_withdraw';

    /**
     * The deadline of a tax document for a received payment by the account's country, unless
     * `advance.document_deadlines` overrides it: `days` from the day after receipt, or with `or_month_end` the later
     * of that day and the last day of the month of receipt. A country's regimes are dated by the day of receipt
     * (`from`, inclusive; the latest that has begun applies). Other countries have none (docs/legal-basis.md).
     */
    public const DEADLINES = [
        'CZ' => [
            // LB-CZ-VAT-28-8
            ['from' => null, 'days' => 15, 'or_month_end' => false],
        ],
        'SK' => [
            // LB-SK-VAT-73-1B
            ['from' => null, 'days' => 15, 'or_month_end' => true],
            // LB-SK-VAT-85O-6: the transitional regime of 385/2025 Z. z., to 2030-06-30.
            ['from' => '2027-01-01', 'days' => 15, 'or_month_end' => false],
            // LB-SK-VAT-73-2030: 385/2025 Z. z., čl. I body 36–40.
            ['from' => '2030-07-01', 'days' => 10, 'or_month_end' => false],
        ],
    ];

    public function __construct(private readonly ?string $db = null)
    {
    }

    public function find(string $connectionId, int $paymentId, ?ConnectionInterface $db = null): ?object
    {
        return ($db ?? $this->db())->table(self::TABLE)->where('connection_id', $connectionId)->where('payment_id', $paymentId)->first();
    }

    /** @return list<object> the rows of a proforma, oldest payment first */
    public function forProforma(string $connectionId, int $proformaId, ?ConnectionInterface $db = null): array
    {
        return ($db ?? $this->db())->table(self::TABLE)->where('connection_id', $connectionId)->where('proforma_id', $proformaId)->orderBy('payment_id')->get()->all();
    }

    /** @return list<object> the rows of an order, in any connection */
    public function forOrder(string $environment, string $orderSource, string $orderLocalId): array
    {
        return $this->db()->table(self::TABLE)->where('order_local_id', $orderLocalId)->where('commerce_source', $orderSource)
            ->where('environment', $environment)->orderBy('id')->get()->all();
    }

    /** The row of the connection that holds a Finance payment (the capture of a bank payment, or the gateway payment posted on a proforma). */
    public function byCapture(string $connectionId, string $financePaymentId): ?object
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('capture_ref', $financePaymentId)->first();
    }

    /** @param array<string, mixed> $values */
    public function insert(ConnectionInterface $db, array $values): void
    {
        $now = Carbon::now();
        $db->table(self::TABLE)->insertOrIgnore($values + ['created_at' => $now, 'updated_at' => $now]);
    }

    /** @param array<string, mixed> $values */
    public function update(ConnectionInterface $db, int $id, array $values): void
    {
        $db->table(self::TABLE)->where('id', $id)->update($values + ['updated_at' => Carbon::now()]);
    }

    /** @return list<int> payment ids of the document captured into Finance as bank payments (never the package's own) */
    public static function capturedPayments(ConnectionInterface $db, string $connectionId, int $proformaId): array
    {
        return $db->table(self::TABLE)->where('connection_id', $connectionId)->where('proforma_id', $proformaId)->where('origin', self::BANK)
            ->whereIn('capture_status', [self::CAPTURED, self::REMOVED])->pluck('payment_id')->map(static fn ($id) => (int) $id)->all();
    }

    public static function isCaptured(ConnectionInterface $db, string $connectionId, int $paymentId): bool
    {
        return $db->table(self::TABLE)->where('connection_id', $connectionId)->where('payment_id', $paymentId)->where('origin', self::BANK)
            ->whereIn('capture_status', [self::CAPTURED, self::REMOVED])->exists();
    }

    /**
     * Whether a document's listed payments differ from its rows: a payment without a row, a tax document the row does
     * not name yet, another amount or day than the row's, or a captured row whose payment is not listed any more. The
     * poller's index read then queues the job that reads the proforma afresh. A day once told to aFina's ledger is
     * compared with the one told last (dayTold()), as the row keeps the day recorded.
     *
     * @param list<array{id: int, tax_document_id?: ?int, amount_minor?: ?int, paid_on?: ?string}> $payments
     */
    public function needsSync(string $connectionId, int $proformaId, array $payments): bool
    {
        $rows = [];

        foreach ($this->forProforma($connectionId, $proformaId) as $row) {
            $rows[(int) $row->payment_id] = $row;
        }

        foreach ($payments as $payment) {
            $row = $rows[$payment['id']] ?? null;

            if ($row === null || ($payment['tax_document_id'] ?? null) !== ($row->tax_document_id === null ? null : (int) $row->tax_document_id)
                || ($payment['amount_minor'] ?? null) !== (int) $row->amount_minor
                || (!empty($row->day_changed) ? !self::dayTold($row, $payment['paid_on'] ?? null)
                    : ($payment['paid_on'] ?? null) !== ($row->received_on === null ? null : substr((string) $row->received_on, 0, 10)))) {
                return true;
            }

            unset($rows[$payment['id']]);
        }

        foreach ($rows as $row) {
            if ($row->capture_status === self::CAPTURED) {
                return true;
            }
        }

        return false;
    }

    /** What a captured row remembers in `held_fingerprint` of the amount and day last dealt with. */
    public static function shown(?int $amountMinor, ?string $paidOn): string
    {
        return hash('sha256', 'changed|' . $amountMinor . '|' . $paidOn);
    }

    /** Whether aFina asks or asked about this very day of the payment, so the package has no review of it. */
    private static function dayTold(object $row, ?string $paidOn): bool
    {
        return $row->hold_review_id === null && $row->held_fingerprint === self::shown((int) $row->amount_minor, $paidOn);
    }

    /**
     * Rows awaiting their document (or overdue) whose deadline is known, for the deadline check.
     *
     * @return list<object>
     */
    public function awaiting(int $afterId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->whereIn('status', [self::AWAITING, self::OVERDUE])->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /** @return list<object> captures held for a person, and removed ones whose ledger withdrawal is still due */
    public function held(int $afterId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->where(static fn ($q) => $q->where('capture_status', self::HELD)
            ->orWhere(static fn ($q) => $q->where('capture_status', self::REMOVED)->where('hold_reason', self::WITHDRAW_PENDING)))
            ->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /**
     * Captured bank payments removed in Fakturoid whose removal aFina's ledger was never told of nor is due to be
     * (WITHDRAW_PENDING): removed before the import existed. Without what the import needs, a row is left out.
     *
     * @return list<object>
     */
    public function removedUnimported(int $afterId, int $limit): array
    {
        return self::whereRemovedUnimported($this->db()->table(self::TABLE))->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /** The payment's row while it is one of removedUnimported(), read in the caller's transaction. */
    public function findRemovedUnimported(string $connectionId, int $paymentId, ConnectionInterface $db): ?object
    {
        return self::whereRemovedUnimported($db->table(self::TABLE))->where('connection_id', $connectionId)->where('payment_id', $paymentId)->first();
    }

    private static function whereRemovedUnimported(Builder $query): Builder
    {
        return $query->where('origin', self::BANK)->where('capture_status', self::REMOVED)->whereNull('ledger_movement')->whereNull('hold_reason')
            ->whereNotNull('capture_ref')->where('capture_ref', '!=', '')->whereNotNull('received_on')->where('amount_minor', '>', 0);
    }

    /** The last day for the payment's tax document under the rule of the account's country; null when there is none. */
    public static function dueOn(Connection $connection, Settings $settings, string $paidOn): ?string
    {
        $country = strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''));

        return self::deadline(self::rule($country, (array) $settings->get($connection, 'advance.document_deadlines', []), $paidOn), $paidOn);
    }

    /**
     * The deadline rule of a country for a payment received on `$paidOn`: its entry in `advance.document_deadlines`
     * when there is one (null there: no deadline), whatever the day; else the built-in regime of that day.
     *
     * @param array<array-key, mixed> $overrides `advance.document_deadlines`
     * @return array{days: int, or_month_end: bool}|null
     */
    public static function rule(string $country, array $overrides, string $paidOn): ?array
    {
        $overrides = array_change_key_case($overrides, CASE_UPPER);
        $country = strtoupper($country);
        $rule = null;

        if (array_key_exists($country, $overrides)) {
            $rule = $overrides[$country];
        } else {
            foreach (self::DEADLINES[$country] ?? [] as $regime) {
                if ($regime['from'] === null || $paidOn >= $regime['from']) {
                    $rule = $regime;
                }
            }
        }

        if ($country === '' || !is_array($rule) || !is_numeric($rule['days'] ?? null) || (int) $rule['days'] < 0) {
            return null;
        }

        return ['days' => (int) $rule['days'], 'or_month_end' => ($rule['or_month_end'] ?? false) === true];
    }

    /**
     * Whether the row's deadline has passed with alerts on it (Advances::alerts()) and no person allowed the late
     * issue: then the package never issues its tax document by itself (`fakturoid:advances --issue-late`;
     * LB-CZ-VAT-28-8, LB-SK-VAT-73-1B).
     */
    public static function late(Connection $connection, Settings $settings, \DateTimeInterface $now, object $row): bool
    {
        if ($row->due_on === null || $row->late_issue_at !== null || !self::alerts($connection, $settings, $row)) {
            return false;
        }

        $today = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone((string) $settings->get($connection, 'fakturoid.timezone', 'Europe/Prague')))->format('Y-m-d');

        return $today > substr((string) $row->due_on, 0, 10);
    }

    /** @return list<object> the rows of a Fakturoid payment id, of one connection when given */
    public function byPayment(int $paymentId, ?string $connectionId = null): array
    {
        $query = $this->db()->table(self::TABLE)->where('payment_id', $paymentId);

        return ($connectionId === null ? $query : $query->where('connection_id', $connectionId))->orderBy('id')->get()->all();
    }

    /** @param array{days: int, or_month_end: bool}|null $rule */
    public static function deadline(?array $rule, string $paidOn): ?string
    {
        if ($rule === null || !Dates::valid($paidOn)) {
            return null;
        }

        $paid = new \DateTimeImmutable($paidOn . ' 00:00:00', new \DateTimeZone('UTC'));
        $due = $paid->modify('+' . $rule['days'] . ' days');

        return ($rule['or_month_end'] ? max($due, $paid->modify('last day of this month')) : $due)->format('Y-m-d');
    }

    /**
     * Whether deadline alerts (and the overdue status) apply to a row: always under `advance.deadline_alerts = all`;
     * by default (`business`) only for a business buyer, as the duty to document a received payment covers supplies to
     * businesses (LB-CZ-VAT-28-1D, LB-SK-VAT-72). A row whose buyer is unknown is alerted.
     */
    public static function alerts(Connection $connection, Settings $settings, object $row): bool
    {
        return $settings->get($connection, 'advance.deadline_alerts', 'business') === 'all' || $row->business_buyer === null || (bool) $row->business_buyer;
    }

    /**
     * The status of a payment's row (§11.5): a non-VAT payer needs no tax document (LB-CZ-VAT-28-1D); a tax document documents the
     * payment; under `final_on_payment` and `manual` the proforma's final invoice documents every payment once the
     * proforma is paid; otherwise the payment awaits its document (overdue stays overdue).
     */
    public static function statusFor(?bool $vatPayer, ?string $scenario, ?int $taxDocumentId, bool $finalIssued, ?string $current): string
    {
        if ($vatPayer === false) {
            return self::NOT_REQUIRED;
        }

        if ($taxDocumentId !== null || ($finalIssued && $scenario !== AdvanceScenario::TAX_DOCUMENT)) {
            return self::DOCUMENTED;
        }

        return $current === self::OVERDUE ? self::OVERDUE : self::AWAITING;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
