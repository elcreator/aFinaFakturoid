<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Subjects;

use Elcreator\aFina\Commerce\OrderCustomer;

/**
 * The buyer's company ids as Fakturoid's subject fields (Fakturoid's subjects page, read 2026-12-08):
 *
 * - `registration_no` is the IČO (`companyId`);
 * - `vat_no` is the VAT id with its country prefix: a CZ DIČ, or the IČ DPH of a Slovak subject (`vatId`);
 * - `local_vat_no` is the Slovak DIČ, ten digits without a prefix (`taxId`), for Slovak subjects only.
 *
 * A Slovak subject is one whose billing country is SK; without a billing country, one whose VAT id starts with SK,
 * else the account's country decides. Outside Slovakia `vat_no` takes the VAT id, else the tax id as given.
 *
 * No id is ever derived from another: no IČ DPH from `SK` + DIČ, no DIČ cut out of an IČ DPH, no CZ DIČ from
 * `CZ` + IČO. Spec §7.2 had `vat_no` and `local_vat_no` the other way round; Fakturoid's page wins.
 */
final readonly class SubjectIds
{
    public const FIELDS = ['registration_no', 'vat_no', 'local_vat_no'];

    public function __construct(public ?string $registrationNo = null, public ?string $vatNo = null, public ?string $localVatNo = null)
    {
    }

    public static function of(?OrderCustomer $customer, ?string $billingCountry, ?string $accountCountry): self
    {
        if ($customer === null) {
            return new self();
        }

        // K44 added companyId and taxId; an older kernel has only vatId.
        $companyId = property_exists($customer, 'companyId') ? OrderCustomer::identifier($customer->companyId) : null;
        $taxId = property_exists($customer, 'taxId') ? OrderCustomer::identifier($customer->taxId) : null;
        $vatId = OrderCustomer::vatIdentifier($customer->vatId);
        $country = $billingCountry ?? ($vatId !== null && str_starts_with($vatId, 'SK') ? 'SK' : $accountCountry);

        if (strtoupper((string) $country) === 'SK') {
            $prefixed = $taxId !== null && preg_match('~^[A-Za-z]{2}~', $taxId) === 1;

            return new self($companyId, $vatId ?? ($prefixed ? $taxId : null), $prefixed ? null : $taxId);
        }

        return new self($companyId, $vatId ?? $taxId, null);
    }

    /** @return array<string, string> the non-empty fields */
    public function toPayload(): array
    {
        return array_filter(array_combine(self::FIELDS, [$this->registrationNo, $this->vatNo, $this->localVatNo]), static fn ($v) => $v !== null);
    }

    /**
     * The fields where both the order and the subject carry a value and the values differ (ignoring whitespace and
     * case). A field only one side has is no mismatch.
     *
     * @param array<string, mixed> $subject a Fakturoid subject
     * @return list<string>
     */
    public function mismatches(array $subject): array
    {
        $fields = [];

        foreach ($this->toPayload() as $field => $value) {
            $theirs = self::normalize(is_scalar($subject[$field] ?? null) ? (string) $subject[$field] : null);

            if ($theirs !== null && $theirs !== self::normalize($value)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    public static function normalize(?string $value): ?string
    {
        $value = OrderCustomer::identifier($value);

        return $value === null ? null : strtoupper($value);
    }
}
