<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Payments;

use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Documents\BuyerMailGate;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Documents\EmailJob;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Export\Capture;

/**
 * Whether Fakturoid is to thank for a payment (`send_thank_you_email`), asked of aFina right before the payment is written
 * and claimed for that one write. Nothing here stops the payment: without a clear answer there is no thanks.
 */
final class PaymentThanks
{
    /** The payment was not written, so its flag thanked nobody. */
    public const NOT_WRITTEN = 'EMAIL_PAYMENT_NOT_WRITTEN';
    public const NO_ANSWER = 'EMAIL_PAYMENT_NO_ANSWER';

    public function __construct(private readonly BuyerMailGate $gate, private readonly EmailPolicy $policy)
    {
    }

    public function active(): bool
    {
        return $this->gate->active();
    }

    /** @param \Closure(): bool $shared whether the invoice is issued to the contact many buyers share, which Fakturoid would thank instead */
    public function claim(Connection $connection, OrderSnapshot $order, Capture $capture, \Closure $shared): ?MailClaim
    {
        // A payment of several orders is thanked for once, with its first order.
        if (!$capture->first) {
            return null;
        }

        try {
            $mails = $this->gate->mails();
            $mail = $mails?->paymentCaptured($capture->paymentId, $order, DocumentRecorder::PROVIDER, $connection->id(), $capture->paidAt, backfill: $this->policy->history());

            if ($mail?->isFor(DocumentRecorder::PROVIDER) !== true) {
                return null;
            }

            // Before the claim: when it cannot be read there is no thanks, and no claim without an end.
            $refused = $shared();
            $claim = $mails->claim($mail->id, DocumentRecorder::PROVIDER, $order);

            if ($claim !== null && $refused) {
                $mails->refused($claim->id, $claim->token, EmailJob::SHARED_CONTACT);

                return null;
            }

            return $claim;
        } catch (\Throwable) {
            return null;
        }
    }

    public function sent(?MailClaim $claim): void
    {
        $this->report($claim, static fn ($mails) => $mails->sent($claim->id, $claim->token));
    }

    /** @param bool $again whether the payment is written again later, which may claim the thanks then */
    public function notSent(?MailClaim $claim, bool $again): void
    {
        $this->report($claim, static fn ($mails) => $mails->refused($claim->id, $claim->token, self::NOT_WRITTEN, $again ? \Carbon\Carbon::now() : null));
    }

    public function unknown(?MailClaim $claim): void
    {
        $this->report($claim, static fn ($mails) => $mails->unknown($claim->id, $claim->token, self::NO_ANSWER));
    }

    /** A claim that could not be reported becomes unconfirmed in aFina, never a second thanks. */
    private function report(?MailClaim $claim, \Closure $end): void
    {
        try {
            $claim === null || $end($this->gate->mails());
        } catch (\Throwable) {
        }
    }
}
