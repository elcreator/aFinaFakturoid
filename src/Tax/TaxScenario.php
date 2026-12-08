<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Tax;

/**
 * The document-level treatment the merchant mapped for the buyer's country (`fakturoid.tax_scenario`, spec §9.3):
 * OSS (`disabled`, `service`, `goods`), reverse charge (`transferred_tax_liability`) and its supply code.
 */
final readonly class TaxScenario
{
    public const OSS_DISABLED = 'disabled';

    /**
     * @param string|null $country the buyer's billing country (ISO-2), the OSS destination
     * @param string|null $mappedBy the mapping key it came from (`country:SK`, `*`), null when nothing is mapped
     */
    public function __construct(
        public string $oss = self::OSS_DISABLED,
        public bool $reverseCharge = false,
        public ?string $supplyCode = null,
        public ?string $country = null,
        public ?string $mappedBy = null,
    ) {
    }

    public function oss(): bool
    {
        return $this->oss !== self::OSS_DISABLED;
    }

    /** The mapping key prefix of VAT rates for this document: the destination's under OSS, else none. */
    public function ratePrefix(): string
    {
        return $this->oss() && $this->country !== null ? "country:{$this->country}:" : '';
    }
}
