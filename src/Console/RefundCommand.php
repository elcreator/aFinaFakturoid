<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Events\Money;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Refunds\Refunds;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Console\Command;

/**
 * Records in Fakturoid a bank transfer the merchant sent back (spec §13.1, until KR-17): the order's invoice is
 * corrected (a VAT payer) or cancelled (a non-payer's whole invoice) as for a refund through aFina, and the review
 * REFUND_NOT_IN_SHOP is always raised, since the shop does not learn of it. Only for an order with a bank transfer
 * captured from Fakturoid; a gateway payment is refunded through aFina. Safe to run again with the same values; two
 * refunds of the same amount and day are told apart by `--ref` (e.g. the bank transfer's number).
 */
class RefundCommand extends Command
{
    protected $signature = 'fakturoid:refund {order : Local id of the order} {--amount= : The amount sent back, e.g. 121.00, in the order\'s currency}'
        . ' {--refunded-on= : The day the money was sent back, YYYY-MM-DD} {--reason= : Why the money was sent back (kept, and stated on the correction)}'
        . ' {--ref= : The refund\'s own id, e.g. the bank transfer\'s number (another ref is another refund)}';

    protected $description = 'Correct the Fakturoid invoice of an order whose bank transfer was sent back (until aFina records internal refunds).';

    public function handle(OrderReader $orders, FakturoidConnections $connections, OrderReferences $references, FakturoidClients $clients, Refunds $refunds,
        ReviewQueue $reviews, Settings $settings): int
    {
        $amount = trim((string) $this->option('amount'));
        $day = trim((string) $this->option('refunded-on'));
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        $ref = trim((string) $this->option('ref'));

        if (trim((string) $this->option('reason')) === '' || $amount === '' || $date === false || $date->format('Y-m-d') !== $day || mb_strlen($ref) > 64) {
            $this->error(Lang::get('console_refund_options'));

            return self::FAILURE;
        }

        $connection = null;

        try {
            $order = $orders->snapshot((string) $this->argument('order'));

            foreach ($connections->all() as $candidate) {
                if ($candidate->status() !== 'disabled' && $references->hasDocuments($candidate, $order->source, $order->localId)) {
                    $connection = $candidate;

                    break;
                }
            }

            if ($connection === null) {
                $this->error(Lang::get('console_refund_skipped', ['reason' => 'no_invoice']));

                return self::FAILURE;
            }

            try {
                $money = Money::fromDecimalString($amount, $order->currency);
            } catch (\Throwable) {
                $money = null;
            }

            if ($money === null || $money->amount_minor <= 0) {
                $this->error(Lang::get('console_refund_options'));

                return self::FAILURE;
            }

            // Noon of the day in Fakturoid's time zone, so the day stays the same in any zone it is read in.
            $refundedAt = new \DateTimeImmutable($day . ' 12:00:00', $settings->timeZone($connection));
            // The reason is kept with the refund's row, the review and the correction's reference, and stated on the correction.
            $receipt = $refunds->bankRefund($connection, $order, $money, $refundedAt, $clients->forConnection($connection), trim((string) $this->option('reason')),
                $ref);
        } catch (ReviewRequired $e) {
            if ($connection !== null) {
                $reviews->raise($connection->id(), $connection->environment(), $e->errorCode, $e->subjectKey, $e->details);
            }

            $this->error(Lang::get('console_refund_review', ['code' => $e->errorCode, 'message' => $e->getMessage()]));

            return self::FAILURE;
        } catch (WaitingFor $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        if (isset($receipt['cancelled'])) {
            $this->info(Lang::get('console_refund_cancelled', ['id' => $receipt['cancelled']]));
        } elseif (isset($receipt['correction_id'])) {
            $this->info(Lang::get('console_refund_corrected', ['number' => $receipt['number'] ?? '-', 'id' => $receipt['correction_id'], 'document' => $receipt['document_id'] ?? '-']));
        } else {
            $this->warn(Lang::get('console_refund_skipped', ['reason' => (string) ($receipt['skipped'] ?? '-')]));
        }

        if (($receipt['refund_payment'] ?? null) === 'review') {
            $this->warn(Lang::get('console_refund_payment_review', ['id' => $receipt['payment_review_id'] ?? '-']));
        }

        if (isset($receipt['review']) && $receipt['review'] === ReviewRequired::REFUND_NOT_IN_SHOP) {
            $this->warn(Lang::get('console_refund_not_in_shop'));
        }

        return self::SUCCESS;
    }
}
