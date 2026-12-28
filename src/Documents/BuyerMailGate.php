<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;

/**
 * aFina's ledger of e-mails to buyers (aFina 0.1.91+). With it aFina decides who e-mails the buyer, and the package's own
 * settings (EmailPolicy, `payments.thank_you_email`) have no effect, also while aFina's migrations have not run: falling back
 * to them would send what aFina decides about later.
 */
final class BuyerMailGate
{
    /**
     * @param (\Closure(): ?BuyerMails)|null $mails null, or answering null, on an aFina without the ledger
     * @param (\Closure(): BuyerMailSetting)|null $settings
     */
    public function __construct(private readonly ?\Closure $mails = null, private readonly ?\Closure $settings = null)
    {
    }

    public function mails(): ?BuyerMails
    {
        return $this->mails === null ? null : ($this->mails)();
    }

    public function active(): bool
    {
        return $this->mails() !== null;
    }

    /** Whether the shop chose the service to e-mail any kind of document. */
    public function serviceSends(string $environment): bool
    {
        if ($this->settings === null || $this->mails()?->installed() !== true) {
            return false;
        }

        foreach ([BuyerMail::INVOICE, BuyerMail::PROFORMA, BuyerMail::CORRECTION] as $purpose) {
            $set = ($this->settings)()->of($environment, $purpose);

            if ($set['on'] && $set['sender'] === BuyerMail::SERVICE) {
                return true;
            }
        }

        return false;
    }
}
