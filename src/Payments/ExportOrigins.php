<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Export\Capture;
use Elcreator\aFinaFakturoid\Inbound\InboundTargets;
use Illuminate\Support\Facades\DB;

/**
 * Tells aFina's ExternalOrigins (ACC-07) about the shop's payments PaymentPoster sends to Fakturoid, so that the
 * external money ledger never adopts them back and holds a bank payment that may be one whose answer was lost.
 * Only captures with a Finance payment are recorded: local kind `payment` and the payment's uuid, organization = the
 * Fakturoid account, remote kind `payment` and Fakturoid's payment id.
 *
 * The kernel keeps one origin per connection and Finance payment, but one Finance payment may become several
 * Fakturoid payments (an allocation per order, or several captures): the first intent of the payment in the
 * connection exports under the bare uuid (so ExternalOrigins::crossed() sees it), each later one under
 * `<uuid>/intent-<id>`, so that no capture confirms over or fails another's export. A first intent posted before
 * origins were recorded has no row under the bare uuid, so a later intent writes one from what that intent proves.
 *
 * Nothing happens on an aFina without ExternalOrigins or before its migrations made the table.
 */
final class ExportOrigins
{
    /**
     * @param \Closure(): ?object $origins aFina's ExternalOrigins, null on a kernel without it
     */
    public function __construct(
        private readonly \Closure $origins,
        private readonly PaymentIntents $intents,
        private readonly ?InboundTargets $targets = null,
    ) {
    }

    /** Before the payment is sent: an open attempt the ledger waits on instead of adopting an equal bank payment. */
    public function exporting(Connection $connection, Capture $capture, PaymentIntent $intent, Money $money): void
    {
        if (($origins = $this->origins()) === null || ($ref = $this->localRef($connection, $capture, $intent)) === null) {
            return;
        }

        // Under the payment's lock: a later intent's backfill and the first one's own send see each other's attempt.
        $this->intents->underLock((string) $capture->financePaymentId, function () use ($origins, $connection, $capture, $ref, $money): void {
            $this->backfillFirst($origins, $connection, $capture, $ref);
            $origins->exporting($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT,
                new OrderIdentity($connection->environment(), $capture->commerceSource, $capture->orderLocalId), $money);
        });
    }

    /**
     * The payment stands in Fakturoid under this id, sent by this capture or taken as its own (bound by the inbound
     * side, adopted on a paid invoice or after a lost answer). An attempt never opened (bound before any send) is
     * opened first, so the origin names the order and amount too.
     */
    public function exported(Connection $connection, Capture $capture, PaymentIntent $intent, int $paymentId): void
    {
        if (($origins = $this->origins()) === null || ($ref = $this->localRef($connection, $capture, $intent)) === null) {
            return;
        }

        $this->intents->underLock((string) $capture->financePaymentId, function () use ($origins, $connection, $capture, $intent, $ref, $paymentId): void {
            $this->backfillFirst($origins, $connection, $capture, $ref);
            $origins->exporting($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT,
                new OrderIdentity($connection->environment(), $capture->commerceSource, $capture->orderLocalId), new Money($intent->amountMinor, $intent->currency));
            $origins->exported($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT, (string) $paymentId);
        });
    }

    /** Nothing was sent, or a read proved nothing landed: the open attempt ends; a later send opens it again. */
    public function failed(Connection $connection, Capture $capture, PaymentIntent $intent): void
    {
        if (($origins = $this->origins()) === null || ($ref = $this->localRef($connection, $capture, $intent)) === null) {
            return;
        }

        // Under the lock too: a backfill that read the intent before its outcome never opens the attempt after its end.
        $this->intents->underLock((string) $capture->financePaymentId,
            static fn () => $origins->failed($connection->environment(), $connection->id(), 'payment', $ref));
    }

    /** aFina's id of the export; null for a capture without a Finance payment. */
    public function localRef(Connection $connection, Capture $capture, PaymentIntent $intent): ?string
    {
        return $capture->financePaymentId === null ? null : $this->ref($connection->id(), $capture->financePaymentId, $intent->id);
    }

    /**
     * Ends as failed the exports aFina could not end when nothing was sent (PaymentPoster marks them on the intent);
     * run by fakturoid:poll. Answers how many ended.
     */
    public function retryUnended(FakturoidConnections $connections, int $limit = 100): int
    {
        if (($origins = $this->origins()) === null) {
            return 0;
        }

        $ended = 0;

        foreach ($this->intents->unendedExports($limit) as $intent) {
            $connection = $connections->get($intent->connectionId);

            try {
                if ($intent->financePaymentId === null) {
                    // No export to end.
                    $this->intents->endExport($intent, static fn () => null);

                    continue;
                }

                // A removed connection's export stays open (the safe side) and the mark is kept for a restored one.
                if ($connection === null) {
                    $this->intents->deferExport($intent);

                    continue;
                }

                $ref = $this->ref($connection->id(), $intent->financePaymentId, $intent->id);
                $ended += $this->intents->endExport($intent, static fn () => $origins->failed($connection->environment(), $connection->id(), 'payment', $ref)) ? 1 : 0;
            } catch (\Throwable) {
                // Still marked, behind the others: the next tick tries again and reaches later ones meanwhile.
                try {
                    $this->intents->deferExport($intent);
                } catch (\Throwable) {
                }
            }
        }

        return $ended;
    }

    private function ref(string $connectionId, string $financePaymentId, int $intentId): string
    {
        $first = $this->intents->firstOf($connectionId, $financePaymentId);

        return $first === null || $first->id === $intentId ? $financePaymentId : $financePaymentId . '/intent-' . $intentId;
    }

    /**
     * aFina looks for the payment's bare uuid only. A later intent exports under a suffixed ref, so when the first intent
     * has no row that counts (it was posted before origins were recorded, or 0.1.29/0.1.30 wrote it as failed) one is
     * written from what the first intent proves:
     *
     * - posted: the export is confirmed with its Fakturoid payment, also over an attempt nobody ended;
     * - in doubt (PaymentIntents::inDoubt()): an open attempt, so the ledger holds an equal bank payment for a person. The
     *   first intent's delivery ends it as any other: its recovery read finds the payment (exported()) or proves it absent
     *   (failed(), or marked for retryUnended()). Until then that delivery or its IN_DOUBT_AMBIGUOUS review stays in aFina;
     * - known to have sent nothing, or refused: a failed export, which holds nothing and which its own next send opens.
     *
     * Asked by exportedTo() where aFina has it (0.1.84), not crossed(): before aFina 0.1.96 crossed() is true for a failed row as well. Run under the
     * payment's lock, which the first intent's own calls hold too: its attempt is either seen here or opened after it.
     */
    private function backfillFirst(object $origins, Connection $connection, Capture $capture, string $ref): void
    {
        $uuid = (string) $capture->financePaymentId;

        if ($ref === $uuid || !method_exists($origins, 'crossed')
            || ($first = $this->intents->firstOf($connection->id(), $uuid)) === null) {
            return;
        }

        [$environment, $id, $account] = [$connection->environment(), $connection->id(), $connection->accountKey()];

        if ($first->paymentId !== null) {
            if (!$origins->isOwnExport($environment, $id, $account, ExternalMovement::PAYMENT, (string) $first->paymentId)) {
                $origins->exported($environment, $id, $account, 'payment', $uuid, ExternalMovement::PAYMENT, (string) $first->paymentId);
            }

            return;
        }

        if (method_exists($origins, 'exportedTo') ? $origins->exportedTo($id, $uuid) : $origins->crossed($id, $uuid)) {
            return;
        }

        // A payment split over several orders: the first intent is of its own invoice's order, not always of this capture's.
        $target = $this->targets?->find($connection, $first->documentId);
        $order = new OrderIdentity($environment, $target->orderSource ?? $capture->commerceSource, $target->orderLocalId ?? $capture->orderLocalId);
        $open = static fn () => $origins->exporting($environment, $id, $account, 'payment', $uuid, ExternalMovement::PAYMENT, $order, new Money($first->amountMinor, $first->currency));

        if ($this->intents->inDoubt($first)) {
            $open();
        } elseif (!$origins->crossed($id, $uuid)) {
            // One transaction: no attempt is left open without its failure.
            DB::transaction(static function () use ($origins, $open, $environment, $id, $uuid): void {
                $open();
                $origins->failed($environment, $id, 'payment', $uuid);
            });
        }
    }

    private function origins(): ?object
    {
        $origins = ($this->origins)();

        return $origins !== null && DB::connection()->getSchemaBuilder()->hasTable(ExternalOrigins::TABLE) ? $origins : null;
    }
}
