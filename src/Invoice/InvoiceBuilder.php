<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Subjects\Buyer;
use Elcreator\aFinaFakturoid\Subjects\SubjectIds;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\CustomIds;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Tax\AccountFacts;
use Elcreator\aFinaFakturoid\Tax\TaxResolver;
use Elcreator\aFinaFakturoid\Tax\TaxScenario;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * The body of `POST invoices.json` for an order (spec §8.1, §9, §10.2), built without sending anything: no clock,
 * no request and no write, only settings and mappings read. Fakturoid issues and numbers an invoice as it is
 * created (A.12), so everything is checked here, before FK05 sends it.
 *
 * - VAT payer: every line carries an explicit `vat_rate` (TaxResolver); one `vat_price_mode` for the document.
 *   Under reverse charge prices go without VAT and no VAT is added to the total.
 * - No VAT payer (`non_vat_payer`, `identified_person`): no `vat_rate`, no `vat_price_mode`, gross prices. An
 *   identified person's reverse charge to another country goes without VAT as a payer's does, still without `vat_rate`.
 * - The lines add up to the order total exactly: a difference within the tolerance becomes a visible rounding line,
 *   a larger one is the review TOTAL_MISMATCH, never a silent adjustment.
 * - Never `number`; `variable_symbol` only on a proforma whose symbol the package chose (spec §11.6), added after
 *   the payload hook together with `proforma_followup_document`.
 * - A proforma (spec §11.7) has no date of taxable supply, `due` from `proforma.due_days`, `payment_method=bank`
 *   and the number format mapped under `proforma`.
 */
final class InvoiceBuilder
{
    public const WITHOUT_VAT = 'without_vat';
    public const WITH_VAT = 'from_total_with_vat';

    private const MAX = 255;

    /** Fields the payload hook may not change. */
    private const PROTECTED = ['custom_id', 'subject_id', 'currency', 'document_type', 'round_total'];

    /** The resolved tax treatment and exchange rate, which the payload hook may not change, add or remove. */
    private const TAX_FIELDS = ['vat_price_mode', 'oss', 'transferred_tax_liability', 'supply_code', 'exchange_rate'];

    /** The payment method the package resolved (a proforma's is `bank`), which the payload hook may not change, add or remove. */
    private const PAYMENT_FIELDS = ['payment_method', 'custom_payment_method'];

    /** The buyer fields of an invoice; Fakturoid fills a missing one from the subject. */
    private const CLIENT_FIELDS = ['client_name', 'client_street', 'client_city', 'client_zip', 'client_country', 'client_registration_no', 'client_vat_no', 'client_local_vat_no'];

    /** Fields the package never sends on an invoice. */
    private const FORBIDDEN = ['number', 'variable_symbol'];

    public function __construct(
        private readonly TaxResolver $tax,
        private readonly FakturoidMappings $mappings,
        private readonly Settings $settings,
        private readonly ?Dispatcher $events = null,
    ) {
    }

    /**
     * @throws OrderRefused a permanent refusal with a remedy
     * @throws ReviewRequired TOTAL_MISMATCH
     */
    public function build(Connection $connection, OrderSnapshot $order, InvoiceContext $context): InvoiceDraft
    {
        $facts = AccountFacts::of($connection, $this->settings);
        $scenario = $this->tax->scenario($connection, $facts, $order);
        $currency = $order->currency;

        if ($order->total->currency !== $currency) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "The order total is in {$order->total->currency}, not in the order currency {$currency}.");
        }

        // The document's price mode: null for an account that charges no VAT.
        $mode = match (true) {
            $scenario->reverseCharge => self::WITHOUT_VAT,
            !$facts->vatPayer => null,
            default => $this->tax->pricesIncludeTax($connection, $order) ? self::WITH_VAT : self::WITHOUT_VAT,
        };
        $addVat = $mode === self::WITHOUT_VAT && !$scenario->reverseCharge;

        [$exchange, $rate] = $this->exchangeRate($connection, $facts, $currency);
        $header = $this->header($connection, $order, $context, $facts, $scenario, $mode);
        $lines = $this->lines($connection, $order, $context, $facts, $scenario, $mode);
        // Last: every refusal of the order or its settings comes before a review of its total.
        [$lines, $rounding] = $this->reconcile($connection, $order, $lines, $facts, $addVat);

        $payload = $header + ['exchange_rate' => $rate, 'lines' => $lines];
        $payload = array_filter($payload, static fn ($v) => $v !== null && $v !== '');

        // A shared contact's address and ids belong to nobody in particular: send every buyer field, empty when the
        // order has none, so none is taken from the contact (unverified, docs/fakturoid-api-notes.md).
        if ($this->sharedSubject($connection, $context)) {
            $payload += array_fill_keys(self::CLIENT_FIELDS, '');
        }

        $payload = $this->hook($connection, $order, $facts, $payload);

        // A proforma's payment terms come after the hook and replace whatever it set: the resolved scenario wins.
        if ($context->documentType === 'proforma') {
            unset($payload['proforma_followup_document']);
            $payload = array_merge($payload, array_filter(['variable_symbol' => $context->variableSymbol, 'proforma_followup_document' => $context->followupDocument],
                static fn ($v) => $v !== null));
        }

        return new InvoiceDraft($payload, $order->total, $rounding, $exchange);
    }

    /**
     * Goods, line discounts, the order discount and shipping, in that order.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(Connection $connection, OrderSnapshot $order, InvoiceContext $context, AccountFacts $facts, TaxScenario $scenario, ?string $mode): array
    {
        $lines = [];
        $rates = [];
        $unitName = trim((string) $this->settings->get($connection, 'items.unit_name', 'ks'));
        $discount = $this->label($connection, 'items.discount_line_name', $order->lang, 'line_discount');

        foreach ($order->lines as $line) {
            $rate = $facts->vatPayer ? $this->tax->lineRate($connection, $facts, $scenario, $line, $order->source) : null;
            $rates[$rate ?? ''] = true;
            $link = array_intersect_key($context->links[$line->lineKey] ?? [], ['sku' => 1, 'inventory_item_id' => 1]);

            $lines[] = self::line($line->name, $line->quantity, $this->unitPrice($connection, $order, $line, $mode, $scenario), $rate, $unitName) + $link;

            if ($line->discountAmount !== null && $line->discountAmount->amount_minor !== 0) {
                $lines[] = self::line($discount . ': ' . $line->name, '1', self::money($line->discountAmount, $order->currency, "the discount of line {$line->lineKey}", true), $rate);
            }
        }

        $orderDiscount = $order->totals?->discountGross;

        if ($orderDiscount !== null && $orderDiscount->amount_minor !== 0) {
            $gross = abs(self::money($orderDiscount, $order->currency, 'the order discount')->amount_minor);
            $rate = $facts->vatPayer ? self::singleRate($rates) : null;
            // Only where VAT is added on top of net prices; under reverse charge the discount is taken as charged.
            $amount = $mode === self::WITHOUT_VAT && !$scenario->reverseCharge ? Amounts::netOf($gross, (string) $rate) : $gross;
            $lines[] = self::line($discount, '1', new Money(-$amount, $order->currency), $rate);
        }

        $shipping = $this->shippingLine($connection, $order, $facts, $scenario, $mode);

        return $shipping === null ? $lines : [...$lines, $shipping];
    }

    /** The unit price for the document's mode (spec §9.2). */
    private function unitPrice(Connection $connection, OrderSnapshot $order, OrderLine $line, ?string $mode, TaxScenario $scenario): Money
    {
        $what = "the unit price of line {$line->lineKey}";

        if ($mode === self::WITH_VAT) {
            return self::money($line->unitPriceGross ?? $line->unitPrice, $order->currency, $what);
        }

        // No VAT charged: the buyer paid the gross price. unitPrice counts only when it is known to be gross (or the
        // stored rate is 0, where net and gross are one); a net price is never passed off as gross.
        if ($mode === null) {
            if ($line->unitPriceGross !== null) {
                return self::money($line->unitPriceGross, $order->currency, $what);
            }

            if ($this->tax->lineIncludesTax($connection, $order, $line) === true || MappingDomains::rate($line->taxRate) === '0') {
                return self::money($line->unitPrice, $order->currency, $what);
            }

            throw new OrderRefused(OrderRefused::PRICE_MISSING, "The account charges no VAT, so the invoice needs the price the buyer paid, but line {$line->lineKey} has no gross unit price and its price is not known to include VAT.");
        }

        if ($line->unitPriceNet !== null) {
            return self::money($line->unitPriceNet, $order->currency, $what);
        }

        if ($scenario->reverseCharge && $this->tax->lineIncludesTax($connection, $order, $line) !== false && MappingDomains::rate($line->taxRate) !== '0') {
            throw new OrderRefused(OrderRefused::PRICE_MISSING, "Reverse charge needs prices without VAT, but line {$line->lineKey} has no net unit price and its price is not known to be without VAT.");
        }

        return self::money($line->unitPrice, $order->currency, $what);
    }

    /** @return array<string, mixed>|null none without delivery or at no cost */
    private function shippingLine(Connection $connection, OrderSnapshot $order, AccountFacts $facts, TaxScenario $scenario, ?string $mode): ?array
    {
        $totals = $order->totals;

        if ($order->deliveryRequired === false || $totals === null) {
            return null;
        }

        $net = $totals->shippingNet;
        $gross = $totals->shippingGross;

        if (($net === null || $net->amount_minor === 0) && ($gross === null || $gross->amount_minor === 0)) {
            return null;
        }

        $price = match ($mode) {
            null => $gross ?? (MappingDomains::rate($totals->shippingTaxRate) === '0' ? $net
                : throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The account charges no VAT, so the invoice needs the shipping cost the buyer paid, but the order stores it only without VAT.')),
            self::WITH_VAT => $gross ?? throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The invoice has prices with VAT, but the order stores the shipping cost only without VAT.'),
            default => $net ?? (MappingDomains::rate($totals->shippingTaxRate) === '0' ? $gross
                : throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The invoice has prices without VAT, but the order stores the shipping cost only with VAT.')),
        };

        $rate = $facts->vatPayer ? $this->tax->shippingRate($connection, $facts, $scenario, $totals, $order->source) : null;
        $method = is_string($order->shipping['method'] ?? null) ? Buyer::text($order->shipping['method']) : null;
        $name = $this->label($connection, 'shipping.line_name', $order->lang, null) ?? $method ?? Lang::get('line_shipping');

        return self::line($name, '1', self::money($price, $order->currency, 'the shipping cost'), $rate);
    }

    /**
     * The lines and the rounding amount, so that the total Fakturoid computes equals the order total exactly.
     *
     * @param list<array<string, mixed>> $lines
     * @return array{0: list<array<string, mixed>>, 1: int}
     * @throws ReviewRequired TOTAL_MISMATCH beyond the tolerance
     */
    private function reconcile(Connection $connection, OrderSnapshot $order, array $lines, AccountFacts $facts, bool $addVat): array
    {
        $computed = Amounts::total($lines, $order->currency, $addVat);
        $expected = $order->total->amount_minor;
        $difference = $expected - $computed;

        if ($difference === 0) {
            return [$lines, 0];
        }

        $perLine = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_minor', 1));
        $max = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
        $tolerance = min($perLine * count($lines), $max);

        if (abs($difference) > $tolerance) {
            $money = static fn (int $minor) => (new Money($minor, $order->currency))->toDecimalString();

            throw new ReviewRequired(ReviewRequired::TOTAL_MISMATCH, "The invoice lines add up to {$money($computed)} {$order->currency}, the order total is {$money($expected)} {$order->currency}; the difference is beyond the rounding tolerance of {$tolerance} minor units.",
                SubjectResolver::orderKey($order), [
                    'expected_minor' => $expected,
                    'computed_minor' => $computed,
                    'difference_minor' => $difference,
                    'tolerance_minor' => $tolerance,
                    'currency' => $order->currency,
                ]);
        }

        // Non-taxable rounding (spec §9.4): an explicit 0 % for a VAT payer, no rate otherwise.
        $name = $this->label($connection, 'rounding.line_name', $order->lang, 'line_rounding');
        $lines[] = self::line((string) $name, '1', new Money($difference, $order->currency), $facts->vatPayer ? '0' : null);

        return [$lines, $difference];
    }

    /**
     * The exchange rate for an invoice in another currency than the account's (A.17).
     *
     * @return array{0: array{rate: string, source: string, date: ?string}|null, 1: ?string}
     * @throws OrderRefused EXCHANGE_RATE_REQUIRED
     */
    private function exchangeRate(Connection $connection, AccountFacts $facts, string $currency): array
    {
        if ($currency === $facts->currency) {
            return [null, null];
        }

        $source = (string) $this->settings->get($connection, 'currency.rate_source', 'none');
        $fixed = $this->settings->get($connection, 'currency.fixed', []);
        $rate = is_array($fixed) ? ($fixed[$currency] ?? null) : null;
        $rate = is_int($rate) ? (string) $rate : $rate;

        if ($source !== 'fixed' || !is_string($rate) || preg_match('~^\d{1,6}(?:\.\d{1,8})?$~', trim($rate)) !== 1 || (float) $rate <= 0) {
            throw new OrderRefused(OrderRefused::EXCHANGE_RATE_REQUIRED, "The invoice is in {$currency} and the Fakturoid account in {$facts->currency}, but no exchange rate is configured (currency.rate_source is {$source}).");
        }

        $rate = trim($rate);

        return [['rate' => $rate, 'source' => 'fixed', 'date' => null], $rate];
    }

    /** @return array<string, mixed> */
    private function header(Connection $connection, OrderSnapshot $order, InvoiceContext $context, AccountFacts $facts, TaxScenario $scenario, ?string $mode): array
    {
        $zone = $this->settings->timeZone($connection);
        $trigger = $context->trigger ?? (string) $this->settings->get($connection, 'invoice.trigger', 'on_payment');
        $reference = Buyer::text($order->reference) ?? $order->localId;
        $method = $context->documentType === 'proforma' ? [] : $this->mappings->paymentMethod($connection, $order, $context->paymentMethodCode);
        $currencyKey = 'currency:' . $order->currency;
        $countryMap = (array) $this->settings->get($connection, 'subjects.country_map', []);
        $country = Buyer::country($order, $countryMap);
        $ids = SubjectIds::of($order->customer, $country, $facts->country);
        $note = $this->label($connection, 'invoice.note', $order->lang, null);
        $address = $order->billingAddress;

        $site = (string) $this->settings->get(null, 'site', 'default');
        $proforma = $context->documentType === 'proforma';

        $header = [
            'custom_id' => $context->customId ?? ($proforma ? CustomIds::proforma($site, $order) : CustomIds::order($site, $order)),
            'subject_id' => $context->subjectId,
            'document_type' => $context->documentType,
            'order_number' => self::cut($reference),
            'issued_on' => $context->now->setTimezone($zone)->format('Y-m-d'),
            // A proforma is a payment request, not a tax document: no date of taxable supply.
            'taxable_fulfillment_due' => $proforma ? null : $this->taxableDate($connection, $order, $context)->setTimezone($zone)->format('Y-m-d'),
            'due' => match (true) {
                $proforma => max(0, (int) $this->settings->get($connection, 'proforma.due_days', 7)),
                $trigger === 'on_payment' => 0,
                default => max(0, (int) $this->settings->get($connection, 'invoice.due_days', 14)),
            },
            'round_total' => false,
            'currency' => $order->currency,
            'payment_method' => $proforma ? 'bank' : ($method['payment_method'] ?? null),
            'custom_payment_method' => $proforma ? null : ($method['custom_payment_method'] ?? null),
            'language' => $this->mappings->language($connection, $order->lang, $order->source),
            'number_format_id' => $this->mappings->value($connection, MappingDomains::NUMBER_FORMAT, $proforma ? ['proforma'] : [$currencyKey, 'invoice'], $order->source, false)['number_format_id'] ?? null,
            'bank_account_id' => $this->mappings->value($connection, MappingDomains::BANK_ACCOUNT, [$currencyKey], $order->source)['bank_account_id'] ?? null,
            'client_name' => self::cut(Buyer::name($order)),
            'client_street' => self::cut(Buyer::street($order)),
            'client_city' => self::cut(Buyer::text($address?->city)),
            'client_zip' => self::cut(Buyer::text($address?->postcode)),
            'client_country' => $country,
            'client_registration_no' => $ids->registrationNo,
            'client_vat_no' => $ids->vatNo,
            'client_local_vat_no' => $ids->localVatNo,
            'note' => $note === null ? null : str_replace('{reference}', $reference, $note),
        ];

        if ($facts->vatPayer) {
            $header += [
                'vat_price_mode' => $mode,
                'oss' => $scenario->oss,
                'transferred_tax_liability' => $scenario->reverseCharge,
                'supply_code' => $scenario->supplyCode,
            ];
        } elseif ($scenario->reverseCharge) {
            $header += ['transferred_tax_liability' => true, 'supply_code' => $scenario->supplyCode];
        }

        return $header;
    }

    /** Whether the invoice's subject is shared by many buyers: as the context says, or the configured catch-all contact. */
    private function sharedSubject(Connection $connection, InvoiceContext $context): bool
    {
        $catchAll = $this->settings->get($connection, 'subjects.catch_all_subject_id');

        return $context->sharedSubject || (is_numeric($catchAll) && (int) $catchAll === $context->subjectId
            && in_array($this->settings->get($connection, 'subjects.mode', 'per_customer'), ['catch_all', 'single'], true));
    }

    /** The date of taxable supply named by `invoice.taxable_date` (spec §10.1). */
    private function taxableDate(Connection $connection, OrderSnapshot $order, InvoiceContext $context): \DateTimeImmutable
    {
        $setting = (string) $this->settings->get($connection, 'invoice.taxable_date', 'payment_date');

        try {
            $date = match ($setting) {
                'payment_date' => $context->paymentDate,
                'trigger_date' => $context->triggerDate,
                'issue_date' => $context->now,
                'order_date' => new \DateTimeImmutable($order->createdAt),
                default => null,
            };
        } catch (\Exception) {
            $date = null;
        }

        return $date ?? throw new OrderRefused(OrderRefused::TAXABLE_DATE_UNKNOWN, "invoice.taxable_date is {$setting}, but that date is not known for this invoice.");
    }

    /**
     * Runs the payload hook and checks its result again.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function hook(Connection $connection, OrderSnapshot $order, AccountFacts $facts, array $payload): array
    {
        if ($this->events === null) {
            return $payload;
        }

        $event = new InvoicePayloadEvent($payload, $order, $connection);

        try {
            $this->events->dispatch(InvoicePayloadEvent::NAME, [$event]);
        } catch (\Throwable $e) {
            // Only the class: the message of a listener may carry personal data.
            throw new OrderRefused(OrderRefused::PAYLOAD_HOOK_INVALID, 'A listener of ' . InvoicePayloadEvent::NAME . ' failed (' . $e::class . ').');
        }

        $after = $event->payload;
        $fail = static fn (string $why) => new OrderRefused(OrderRefused::PAYLOAD_HOOK_INVALID, 'A listener of ' . InvoicePayloadEvent::NAME . " {$why}.");

        foreach (self::PROTECTED as $field) {
            if (($after[$field] ?? null) !== $payload[$field]) {
                throw $fail("changed {$field}");
            }
        }

        foreach (self::FORBIDDEN as $field) {
            if (array_key_exists($field, $after)) {
                throw $fail("set {$field}, which Fakturoid owns");
            }
        }

        $lines = $after['lines'] ?? null;

        if (!is_array($lines) || $lines === [] || !array_is_list($lines)) {
            throw $fail('left no lines');
        }

        foreach ([...self::TAX_FIELDS, ...self::PAYMENT_FIELDS] as $field) {
            if (array_key_exists($field, $after) !== array_key_exists($field, $payload) || ($after[$field] ?? null) !== ($payload[$field] ?? null)) {
                throw $fail("changed {$field}");
            }
        }

        $before = $payload['lines'];

        if (count($lines) < count($before)) {
            throw $fail('removed lines');
        }

        // A line the hook adds may only use a rate the document already has; 0 also under reverse charge.
        $resolved = array_values(array_unique(array_filter(array_map(static fn (array $l) => $l['vat_rate'] ?? null, $before), 'is_string')));

        if (($payload['transferred_tax_liability'] ?? false) === true) {
            $resolved[] = '0';
        }

        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                throw $fail('left a line that is not an object');
            }

            $has = array_key_exists('vat_rate', $line);

            if (isset($before[$i])) {
                if ($has !== array_key_exists('vat_rate', $before[$i]) || ($line['vat_rate'] ?? null) !== ($before[$i]['vat_rate'] ?? null)) {
                    throw $fail('changed the VAT rate of a line');
                }

                continue;
            }

            if (!$facts->vatPayer && $has) {
                throw $fail('added a line with a VAT rate to an invoice without VAT');
            }

            if ($facts->vatPayer && (!$has || !in_array(MappingDomains::rate($line['vat_rate']), $resolved, true))) {
                throw $fail('added a line without a VAT rate of the invoice');
            }
        }

        $addVat = $facts->vatPayer && ($after['vat_price_mode'] ?? null) === self::WITHOUT_VAT && ($after['transferred_tax_liability'] ?? false) !== true;

        try {
            $total = Amounts::total($lines, $order->currency, $addVat);
        } catch (OrderRefused $e) {
            throw $fail('left a line with an invalid amount: ' . $e->getMessage());
        }

        if ($total !== $order->total->amount_minor) {
            throw $fail('changed the lines so they no longer add up to the order total');
        }

        return $after;
    }

    /**
     * @param array<string, true> $rates the goods lines' rates as keys
     * @throws OrderRefused DISCOUNT_MIXED_RATES
     */
    private static function singleRate(array $rates): string
    {
        if (count($rates) !== 1 || array_key_first($rates) === '') {
            throw new OrderRefused(OrderRefused::DISCOUNT_MIXED_RATES, 'The order has a discount on the whole order, but its lines have ' . count($rates) . ' VAT rates (' . implode(', ', array_keys($rates)) . '), so the discount has no single rate.');
        }

        return (string) array_key_first($rates);
    }

    /** @return array<string, mixed> */
    private static function line(string $name, string $quantity, Money $price, ?string $rate, string $unitName = ''): array
    {
        $line = ['name' => (string) self::cut(trim($name) === '' ? '-' : $name), 'quantity' => Amounts::quantity($quantity)];

        if ($unitName !== '') {
            $line['unit_name'] = (string) self::cut($unitName);
        }

        $line['unit_price'] = $price->toDecimalString();

        return $rate === null ? $line : $line + ['vat_rate' => $rate];
    }

    /** A money amount of the order in its currency; `$negate` gives the negative of its size (discounts). */
    private static function money(Money $money, string $currency, string $what, bool $negate = false): Money
    {
        if ($money->currency !== $currency) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "{$what} is in {$money->currency}, not in the order currency {$currency}.");
        }

        return $negate ? new Money(-abs($money->amount_minor), $currency) : $money;
    }

    /**
     * A localized setting (`['en' => '…', 'cs' => '…']`): the order's language, then English, then the first text;
     * else the package's English string `$fallback`, or null without one.
     */
    private function label(Connection $connection, string $key, ?string $lang, ?string $fallback): ?string
    {
        $texts = $this->settings->get($connection, $key, []);
        $texts = is_array($texts) ? array_filter($texts, static fn ($t) => is_string($t) && trim($t) !== '') : [];
        $lang = $lang === null ? '' : strtolower(trim($lang));
        $text = $texts[$lang] ?? $texts['en'] ?? ($texts === [] ? null : reset($texts));

        return $text ?? ($fallback === null ? null : Lang::get($fallback));
    }

    private static function cut(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, self::MAX);
    }
}
