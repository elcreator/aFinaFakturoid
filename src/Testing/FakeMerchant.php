<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/**
 * What the merchant (or bank pairing) does in Fakturoid's own UI: changes that reach the package only through
 * webhooks, events and polling. Nothing here is journaled or counted as an API request. Each change bumps the
 * invoice's `updated_at` (a payment does not with `payments_keep_updated_at`) and emits its events (FakeWebhooks).
 * Field names (`sent_at`, `cancelled_at`, `uncollectible_at`) are the fake's assumption.
 */
final class FakeMerchant
{
    public function __construct(private readonly FakeFakturoid $fake)
    {
    }

    /**
     * A payment marked by hand; the whole remaining amount by default. A proforma issues its follow-up document as for
     * a payment of the API (FakeApi::applyPayment()). Returns its id.
     */
    public function pay(int $invoiceId, ?float $amount = null, ?string $paidOn = null, string $slug = FakeFakturoid::ACCOUNT): int
    {
        $invoice = $this->invoice($invoiceId, $slug);

        return (int) $this->fake->api()->applyPayment($slug, (int) $invoice['id'], array_filter(['amount' => $amount, 'paid_on' => $paidOn], static fn ($v) => $v !== null))['id'];
    }

    /**
     * A bank transfer the account's bank pairing matches (Na každý den and up, A.24): only to a bank account with
     * `pairing`, by the variable symbol, to the one unpaid, uncancelled proforma or invoice carrying it, for its exact
     * remaining amount (any amount up to it with `pairing_partial_amounts`). Answers the payment's id, or null when
     * nothing pairs (no pairing account, no document, several, another amount): the line stays in the bank.
     */
    public function bankTransfer(string $variableSymbol, float $amount, ?string $paidOn = null, string $slug = FakeFakturoid::ACCOUNT): ?int
    {
        $account = $this->fake->account($slug);
        $banks = array_values(array_filter($account['bank_accounts'], static fn (array $b) => ($b['pairing'] ?? false) === true));
        $amount = round($amount, 2);
        $matches = array_values(array_filter($account['invoices'], static fn (array $i) => in_array($i['document_type'], ['proforma', 'invoice'], true)
            && (string) ($i['variable_symbol'] ?? '') === $variableSymbol && !in_array($i['status'], ['paid', 'cancelled'], true)));

        if ($banks === [] || count($matches) !== 1 || $amount <= 0) {
            return null;
        }

        $remaining = round((float) $matches[0]['remaining_amount'], 2);

        if ($amount > $remaining || ($amount < $remaining && !$this->fake->switchOn('pairing_partial_amounts'))) {
            return null;
        }

        $bank = array_values(array_filter($banks, static fn (array $b) => $b['currency'] === $matches[0]['currency']))[0] ?? $banks[0];

        return (int) $this->fake->api()->applyPayment($slug, (int) $matches[0]['id'],
            array_filter(['amount' => $amount, 'paid_on' => $paidOn, 'variable_symbol' => $variableSymbol, 'bank_account_id' => $bank['id']], static fn ($v) => $v !== null))['id'];
    }

    public function removePayment(int $invoiceId, int $paymentId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        $kept = [];
        $removed = 0.0;

        foreach ($invoice['payments'] as $payment) {
            if ((int) $payment['id'] === $paymentId) {
                $removed += (float) $payment['amount'];
            } else {
                $kept[] = $payment;
            }
        }

        $invoice['payments'] = $kept;
        $invoice['remaining_amount'] = round((float) $invoice['remaining_amount'] + $removed, 2);

        if ($invoice['status'] === 'paid' && $invoice['remaining_amount'] > 0) {
            $invoice['status'] = 'open';
            $invoice['paid_on'] = null;
        }

        $this->save($invoice, $slug, !$this->fake->switchOn('payments_keep_updated_at'), ['invoice_payment_removed']);
    }

    /** Changes a payment's amount or date by hand. */
    public function changePayment(int $invoiceId, int $paymentId, array $fields, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);

        foreach ($invoice['payments'] as $i => $payment) {
            if ((int) $payment['id'] === $paymentId) {
                $invoice['payments'][$i] = array_intersect_key($fields, ['amount' => 1, 'paid_on' => 1]) + $payment;
            }
        }

        $this->save($invoice, $slug, true, ['invoice_updated']);
    }

    /** `mark_as_sent`, or an email sent from Fakturoid. */
    public function send(int $invoiceId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        $invoice['sent_at'] = $this->timestamp();

        if ($invoice['status'] === 'open') {
            $invoice['status'] = 'sent';
        }

        $this->save($invoice, $slug, true, ['invoice_sent']);
    }

    public function cancel(int $invoiceId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        $invoice['status'] = 'cancelled';
        $invoice['cancelled_at'] = $this->timestamp();
        $this->save($invoice, $slug, true, ['invoice_cancelled']);
    }

    public function undoCancel(int $invoiceId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        $invoice['status'] = (float) $invoice['remaining_amount'] <= 0 ? 'paid' : (($invoice['sent_at'] ?? null) !== null ? 'sent' : 'open');
        $invoice['cancelled_at'] = null;
        $this->save($invoice, $slug, true, ['invoice_cancellation_removed']);
    }

    public function markUncollectible(int $invoiceId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        $invoice['status'] = 'uncollectible';
        $invoice['uncollectible_at'] = $this->timestamp();
        $this->save($invoice, $slug, true, ['invoice_uncollectible']);
    }

    /** Edits fields of an issued invoice (allowed in Fakturoid until it is locked), such as `number` or `total`. */
    public function edit(int $invoiceId, array $fields, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $this->save($fields + $this->invoice($invoiceId, $slug), $slug, true, ['invoice_updated']);
    }

    /** Deletes the invoice (its number is released, A.23). */
    public function remove(int $invoiceId, string $slug = FakeFakturoid::ACCOUNT): void
    {
        $invoice = $this->invoice($invoiceId, $slug);
        unset($this->fake->state()->accounts[$slug]['invoices'][(string) $invoiceId]);
        $this->fake->webhooks()->emit($slug, 'invoice_removed', $invoice);
    }

    /** @return array<string, mixed> */
    private function invoice(int $id, string $slug): array
    {
        return $this->fake->record('invoices', $id, $slug) ?? throw new \InvalidArgumentException("The fake has no invoice {$id} in {$slug}.");
    }

    /** @param list<string> $events */
    private function save(array $invoice, string $slug, bool $touch, array $events): void
    {
        if ($touch) {
            $invoice['updated_at'] = $this->timestamp();
        }

        $this->fake->state()->accounts[$slug]['invoices'][(string) $invoice['id']] = $invoice;

        foreach ($events as $event) {
            $this->fake->webhooks()->emit($slug, $event, $invoice);
        }
    }

    private function today(): string
    {
        return $this->fake->now()->setTimezone(new \DateTimeZone('Europe/Prague'))->format('Y-m-d');
    }

    private function timestamp(): string
    {
        return $this->fake->now()->setTimezone(new \DateTimeZone('Europe/Prague'))->format('Y-m-d\TH:i:s.vP');
    }
}
