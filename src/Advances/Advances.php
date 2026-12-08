<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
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

    /** The deadline of a Czech account when `advance.document_days` is not set (§28 ZDPH). */
    public const CZ_DOCUMENT_DAYS = 15;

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
     * Whether a document's listed payments hold something its rows do not: a payment without a row, or a tax document
     * the row does not name yet. The poller's index read then queues the job that reads the proforma afresh.
     *
     * @param list<array{id: int, tax_document_id?: ?int}> $payments
     */
    public function needsSync(string $connectionId, int $proformaId, array $payments): bool
    {
        $rows = [];

        foreach ($this->forProforma($connectionId, $proformaId) as $row) {
            $rows[(int) $row->payment_id] = $row;
        }

        foreach ($payments as $payment) {
            $row = $rows[$payment['id']] ?? null;

            if ($row === null || ($payment['tax_document_id'] ?? null) !== ($row->tax_document_id === null ? null : (int) $row->tax_document_id)) {
                return true;
            }
        }

        return false;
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

    /** @return list<object> captures held for a person */
    public function held(int $afterId, int $limit): array
    {
        return $this->db()->table(self::TABLE)->where('capture_status', self::HELD)->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /**
     * The last day for the payment's tax document: `paid_on` plus `advance.document_days` calendar days; 15 for a Czech
     * account when unset, unknown (null) elsewhere: the Czech rule is not assumed for other countries.
     */
    public static function dueOn(Connection $connection, Settings $settings, string $paidOn): ?string
    {
        $days = $settings->get($connection, 'advance.document_days');

        if ($days === null || $days === '') {
            $country = strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''));
            $days = $country === 'CZ' ? self::CZ_DOCUMENT_DAYS : null;
        }

        if (!is_numeric($days) || (int) $days < 0 || preg_match('~^\d{4}-\d{2}-\d{2}$~', $paidOn) !== 1) {
            return null;
        }

        return (new \DateTimeImmutable($paidOn . ' 00:00:00', new \DateTimeZone('UTC')))->modify('+' . (int) $days . ' days')->format('Y-m-d');
    }

    /**
     * The status of a payment's row (§11.5): a non-VAT payer needs no tax document; a tax document documents the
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
