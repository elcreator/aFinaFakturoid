<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaFakturoid\Export\Capture;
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
 * `<uuid>/intent-<id>`, so that no capture confirms over or fails another's export.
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
    ) {
    }

    /** Before the payment is sent: an open attempt the ledger waits on instead of adopting an equal bank payment. */
    public function exporting(Connection $connection, Capture $capture, PaymentIntent $intent, Money $money): void
    {
        if (($origins = $this->origins()) === null || ($ref = $this->localRef($connection, $capture, $intent)) === null) {
            return;
        }

        $origins->exporting($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT,
            new OrderIdentity($connection->environment(), $capture->commerceSource, $capture->orderLocalId), $money);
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

        $origins->exporting($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT,
            new OrderIdentity($connection->environment(), $capture->commerceSource, $capture->orderLocalId), new Money($intent->amountMinor, $intent->currency));
        $origins->exported($connection->environment(), $connection->id(), $connection->accountKey(), 'payment', $ref, ExternalMovement::PAYMENT, (string) $paymentId);
    }

    /** Nothing was sent, or a read proved nothing landed: the open attempt ends; a later send opens it again. */
    public function failed(Connection $connection, Capture $capture, PaymentIntent $intent): void
    {
        if (($origins = $this->origins()) === null || ($ref = $this->localRef($connection, $capture, $intent)) === null) {
            return;
        }

        $origins->failed($connection->environment(), $connection->id(), 'payment', $ref);
    }

    /** aFina's id of the export; null for a capture without a Finance payment. */
    public function localRef(Connection $connection, Capture $capture, PaymentIntent $intent): ?string
    {
        if ($capture->financePaymentId === null) {
            return null;
        }

        $first = $this->intents->firstOf($connection->id(), $capture->financePaymentId);

        return $first === null || $first === $intent->id ? $capture->financePaymentId : $capture->financePaymentId . '/intent-' . $intent->id;
    }

    private function origins(): ?object
    {
        $origins = ($this->origins)();

        return $origins !== null && DB::connection()->getSchemaBuilder()->hasTable(ExternalOrigins::TABLE) ? $origins : null;
    }
}
