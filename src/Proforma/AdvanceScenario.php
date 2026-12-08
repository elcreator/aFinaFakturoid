<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The advance scenario of a connection (spec §11.3), which the shop's accountant confirms, and the
 * `proforma_followup_document` it sends on a proforma (A.19):
 *
 * - `final_on_payment` → `final_invoice_paid`: Fakturoid issues the paid final invoice once the proforma is paid;
 * - `tax_document` → `tax_document`: a tax document per received payment, then a final settlement invoice;
 * - `manual` → `none`: the merchant issues the documents.
 *
 * `advance.scenario = null` follows the VAT status: a non-VAT payer gets `final_on_payment`, a VAT payer with a Czech
 * account `tax_document`. The Czech advance rules (§20a, §28 ZDPH) are not assumed for other countries: a VAT payer
 * elsewhere (a Slovak account), or an unknown VAT status, has none until `advance.scenario` is set.
 *
 * The scenario, where it came from, the connection's config revision and a hash of the settings it depends on are
 * stored with each proforma, so a later change never changes the treatment of a proforma already issued.
 */
final readonly class AdvanceScenario
{
    public const FINAL_ON_PAYMENT = 'final_on_payment';
    public const TAX_DOCUMENT = 'tax_document';
    public const MANUAL = 'manual';

    /** Scenario → `proforma_followup_document`. */
    public const FOLLOWUP = [self::FINAL_ON_PAYMENT => 'final_invoice_paid', self::TAX_DOCUMENT => 'tax_document', self::MANUAL => 'none'];

    public const FROM_SETTING = 'setting';
    public const FROM_VAT_STATUS = 'vat_status';

    public function __construct(
        public string $scenario,
        public string $source,
        public int $configRevision,
        public string $settingsHash,
    ) {
    }

    public function followup(): string
    {
        return self::FOLLOWUP[$this->scenario];
    }

    /** @throws OrderRefused ADVANCE_SCENARIO_INVALID, ADVANCE_SCENARIO_UNSET */
    public static function resolve(Connection $connection, Settings $settings): self
    {
        $setting = $settings->get($connection, 'advance.scenario');

        if (self::invalid($setting)) {
            throw new OrderRefused(OrderRefused::ADVANCE_SCENARIO_INVALID, 'advance.scenario is ' . (is_scalar($setting) ? "\"{$setting}\"" : get_debug_type($setting))
                . ', not one of ' . implode(', ', array_keys(self::FOLLOWUP)) . '; no proforma is issued.');
        }

        $scenario = self::effective($connection, $setting)
            ?? throw new OrderRefused(OrderRefused::ADVANCE_SCENARIO_UNSET, 'advance.scenario is not set, and it does not follow from the VAT status of the account ('
                . (self::country($connection) ?? 'country unknown') . ', VAT payer: ' . var_export(AccountSnapshots::vatPayer($connection), true) . '); no proforma is issued.');
        $hash = hash('sha256', (string) json_encode([$settings->get($connection, 'advance'), $connection->config()['vat_payer'] ?? 'auto',
            AccountSnapshots::stored($connection)['vat_mode'] ?? null, self::country($connection)]));

        return new self($scenario, $setting === null || $setting === '' ? self::FROM_VAT_STATUS : self::FROM_SETTING, $connection->configRevision(), 'sha256:' . $hash);
    }

    /** The scenario in effect, null while it is unset or does not follow from the VAT status (§11.3). */
    public static function effective(Connection $connection, mixed $setting): ?string
    {
        if (is_string($setting) && $setting !== '') {
            return isset(self::FOLLOWUP[$setting]) ? $setting : null;
        }

        return match (AccountSnapshots::vatPayer($connection)) {
            false => self::FINAL_ON_PAYMENT,
            true => self::country($connection) === 'CZ' ? self::TAX_DOCUMENT : null,
            null => null,
        };
    }

    public static function invalid(mixed $setting): bool
    {
        return $setting !== null && $setting !== '' && !(is_string($setting) && isset(self::FOLLOWUP[$setting]));
    }

    /** @param array<string, mixed> $terms the terms of a proforma (toArray()); null when they hold no valid scenario */
    public static function fromTerms(array $terms): ?self
    {
        $scenario = $terms['scenario'] ?? null;

        return is_string($scenario) && isset(self::FOLLOWUP[$scenario])
            ? new self($scenario, (string) ($terms['scenario_source'] ?? self::FROM_SETTING), (int) ($terms['config_revision'] ?? 0), (string) ($terms['settings_hash'] ?? ''))
            : null;
    }

    /** @return array{scenario: string, scenario_source: string, followup: string, config_revision: int, settings_hash: string} */
    public function toArray(): array
    {
        return ['scenario' => $this->scenario, 'scenario_source' => $this->source, 'followup' => $this->followup(),
            'config_revision' => $this->configRevision, 'settings_hash' => $this->settingsHash];
    }

    private static function country(Connection $connection): ?string
    {
        $country = strtoupper((string) (AccountSnapshots::stored($connection)['country'] ?? ''));

        return preg_match('~^[A-Z]{2}$~', $country) === 1 ? $country : null;
    }
}
