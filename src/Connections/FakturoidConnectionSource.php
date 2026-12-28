<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Connections;

use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Proforma\ProformaTrigger;
use Elcreator\aFinaFakturoid\Proforma\VariableSymbol;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\ValidatingConnectionSource;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Account\Plans;
use Elcreator\aFinaFakturoid\Documents\BuyerMailGate;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\ClientConfig;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * The Fakturoid connection kind in the aFina kernel (spec §5): its form in aFina's Connections tab, console and
 * agent tools, the validation of its settings before they are stored, its OAuth profile and its check.
 *
 * A package ConnectionSource rather than a connector manifest: only a source gets `pending_auth`, `validate()` and
 * fields bound after connect. No manifest of the same id is registered, as the kernel's own source answers first
 * and would shadow this one.
 *
 * Connecting is the kernel's (`OAuthConnectionSource`): Connect on the connection's card in aFina, aFina's one
 * callback and state, the code exchange, and the grant kept and refreshed by the kernel. The profile says how
 * Fakturoid speaks OAuth (A.4): authorization code without PKCE or scopes, HTTP Basic, the User-Agent with the
 * connection's contact on every token call, and a refresh token that is never rotated.
 *
 * `check()` is read-only at Fakturoid and runs the steps of §5.5 in order: the OAuth app's client id and secret,
 * then the authorization the manager gave with Connect (`pending_auth` until then), then the rest. It never reports
 * `active` for a connection outside active and degraded without refreshing its authorization at Fakturoid now.
 */
final class FakturoidConnectionSource implements ValidatingConnectionSource, OAuthConnectionSource
{
    public const VAT_PAYER = ['auto', 'yes', 'no', 'identified'];

    public const SECRETS = ['client_id', 'client_secret'];

    /** Degraded codes (spec §5.5). */
    public const NO_BANK_ACCOUNT = 'no_bank_account';
    public const NO_WEBHOOKS = 'no_webhooks';
    public const NO_PAIRING = 'no_pairing';
    public const NO_INVENTORY = 'no_inventory';
    public const QUOTA_LOW = 'quota_low';
    public const QUOTA_EXHAUSTED = 'quota_exhausted';
    public const ADVANCE_SCENARIO_UNSET = 'advance_scenario_unset';
    public const ADVANCE_SCENARIO_INVALID = 'advance_scenario_invalid';
    public const PAYMENT_METHOD_UNKNOWN = 'payment_method_unknown';
    public const VS_CHECK_UNAVAILABLE = 'vs_check_unavailable';
    public const ACCOUNT_BLOCKED = 'account_blocked';
    public const NO_MESSAGES = 'no_messages';
    /** A setting of the package about e-mails is on, but aFina decides about them now. */
    public const OLD_EMAIL_SETTINGS = 'old_email_settings';

    /** What the plan or the bank account leaves out while everything the package does still works: no fault of the connection. */
    private const LIMITS = [self::NO_WEBHOOKS, self::NO_PAIRING, self::NO_MESSAGES, self::OLD_EMAIL_SETTINGS];

    /** @var \Closure(): FakturoidClients */
    private \Closure $clients;

    /**
     * @param callable(): FakturoidClients $clients resolved when a check needs Fakturoid
     * @param (\Closure(): BuyerMailGate)|null $mails
     */
    public function __construct(callable $clients, private ?\Closure $mails = null)
    {
        $this->clients = \Closure::fromCallable($clients);
    }

    public function schemas(): array
    {
        $t = static fn (string $key) => Lang::key($key);

        return [new ConnectionSchema(FakturoidConnections::PROVIDER, FakturoidConnections::TYPE, FakturoidConnections::ENVIRONMENTS, [
            new ConnectionField('label', label: $t('field_label'), help: $t('field_label_help')),
            new ConnectionField('account_slug', required: true, label: $t('field_account_slug'), help: $t('field_account_slug_help')),
            new ConnectionField('contact_email', required: true, label: $t('field_contact_email'), help: $t('field_contact_email_help')),
            new ConnectionField('client_id', required: true, secret: true, label: $t('field_client_id'), help: $t('field_client_id_help')),
            new ConnectionField('client_secret', required: true, secret: true, label: $t('field_client_secret'), help: $t('field_client_secret_help')),
            // No webhook_token: Webhooks::install() makes it and rotate() replaces it; nobody types it.
            new ConnectionField('vat_payer', 'enum', options: self::VAT_PAYER, label: $t('field_vat_payer'), help: $t('field_vat_payer_help')),
            new ConnectionField('plan', 'enum', options: Plans::OPTIONS, label: $t('field_plan'), help: $t('field_plan_help')),
        ], $t('connection_fakturoid'), ...(property_exists(ConnectionSchema::class, 'accountField') ? ['accountField' => 'account_slug'] : []))];
    }

    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        $errors = [];
        $slug = $fields['account_slug'] ?? null;

        if (!is_string($slug) || preg_match(FakturoidConnections::SLUG, $slug) !== 1) {
            $errors['account_slug'] = Lang::get('validate_account_slug');
        } elseif ($current !== null && $current->accountKey() !== $slug) {
            $errors['account_slug'] = Lang::get('validate_account_slug_fixed', ['slug' => $current->accountKey()]);
        }

        $email = $fields['contact_email'] ?? null;

        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['contact_email'] = Lang::get('validate_contact_email');
        }

        if (($fields['plan'] ?? null) === Plans::TEST && $environment === 'live') {
            $errors['plan'] = Lang::get('validate_plan_test_live');
        }

        return $errors;
    }

    /**
     * Built from the package settings and the connection's own settings only: nothing is decrypted or sent. When
     * they make no client (no valid contact email, a custom base URL refused on a live connection), the profile
     * still answers, with Fakturoid's own endpoints and no User-Agent, so the connection's card and form keep
     * working; the check names the setting, and a connect sends its token call without the contact User-Agent
     * Fakturoid requires (the fake refuses it), so nothing is stored.
     */
    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        if ($connection->provider() !== FakturoidConnections::PROVIDER) {
            return null;
        }

        try {
            $config = ClientConfig::fromArray(($this->clients)()->settings()->forConnection($connection), [
                'contact_email' => $connection->config()['contact_email'] ?? null,
            ], $connection->environment());
            [$base, $headers] = [$config->baseUrl, ['User-Agent' => $config->userAgent]];
        } catch (FakturoidException) {
            [$base, $headers] = [ClientConfig::DEFAULT_BASE_URL, []];
        }

        return new OAuthProfile(
            authorizeUrl: $base . '/oauth',
            tokenUrl: $base . '/oauth/token',
            revokeUrl: $base . '/oauth/revoke',
            pkce: OAuthProfile::PKCE_NONE,
            clientAuth: OAuthProfile::CLIENT_BASIC,
            rotatesRefreshToken: false,
            headers: $headers,
        );
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        if ($connection->provider() !== FakturoidConnections::PROVIDER) {
            return null;
        }

        $slug = (string) ($connection->config()['account_slug'] ?? '');

        if ($connection->accountKey() !== $slug) {
            return ConnectionCheck::failed(Lang::get('check_account_key', ['slug' => $slug]), ['settings' => false]);
        }

        if (in_array($connection->status(), ['paused', 'disabled'], true)) {
            // The kernel keeps a paused or disabled status whatever a check says; nothing is sent for it.
            return new ConnectionCheck('degraded', Lang::get('check_not_called', ['status' => $connection->status()]), [], false);
        }

        $clients = ($this->clients)();
        $credentials = $connection->hasCredentials() ? $clients->connections()->credentials($connection->id()) : [];
        $missing = array_values(array_filter(self::SECRETS, static fn (string $key) => trim((string) ($credentials[$key] ?? '')) === ''));

        if ($missing !== []) {
            return new ConnectionCheck('pending_auth', Lang::get('check_missing_client'), ['client' => false, 'authorization' => false, 'missing' => implode(', ', $missing)]);
        }

        $needsReauth = $connection->status() === 'needs_reauth';
        $refused = ['client' => true, 'authorization' => true, 'access' => false];

        try {
            $tokens = $clients->tokens($connection, true);
            // Outside active and degraded a stored token proves nothing (not even the one the connect just got): the
            // authorization is refreshed now.
            in_array($connection->status(), ['active', 'degraded'], true) ? $tokens->token() : $tokens->renew();
        } catch (NotConnected) {
            return new ConnectionCheck('pending_auth', Lang::get('check_not_connected'), ['client' => true, 'authorization' => false, 'missing' => 'authorization']);
        } catch (AuthFailed) {
            return new ConnectionCheck('needs_reauth', Lang::get('check_authorization_refused'), $refused);
        } catch (RateLimited|Transient $e) {
            return $needsReauth
                ? new ConnectionCheck('needs_reauth', Lang::get('check_reauth_unverified', ['error' => $e->getMessage()]), $refused)
                : new ConnectionCheck('degraded', Lang::get('check_unreachable', ['error' => $e->getMessage()]), $refused);
        } catch (FakturoidException $e) {
            return ConnectionCheck::failed($e->getMessage(), $refused);
        }

        $checks = ['client' => true, 'authorization' => true, 'access' => true];

        try {
            $clients->snapshots()->refresh($connection, $clients->forConnection($connection, $tokens, checking: true));
        } catch (NotFound|PolicyRefused) {
            return ConnectionCheck::failed(Lang::get('check_account_slug', ['slug' => $slug, 'id' => $connection->id()]), $checks + ['account' => false]);
        } catch (AuthFailed) {
            return new ConnectionCheck('needs_reauth', Lang::get('check_authorization_refused'), $refused);
        } catch (AccountBlocked) {
            return new ConnectionCheck('degraded', Lang::get('check_degraded', ['slug' => $slug, 'codes' => self::ACCOUNT_BLOCKED]),
                $checks + ['account' => true, 'codes' => self::ACCOUNT_BLOCKED]);
        } catch (RateLimited|Transient $e) {
            return new ConnectionCheck('degraded', Lang::get('check_unreachable', ['error' => $e->getMessage()]), $checks + ['account' => false]);
        } catch (FakturoidException $e) {
            return ConnectionCheck::failed($e->getMessage(), $checks + ['account' => false]);
        }

        $current = $clients->connections()->get($connection->id());
        [$codes, $readiness] = $this->readiness($current, $clients);

        $working = array_diff($codes, self::LIMITS) === [];
        $message = $working
            ? implode(' ', [Lang::get('check_ok', ['slug' => $slug]), ...array_map(static fn (string $code) => Lang::get('limit_' . $code), $codes)])
            : Lang::get('check_degraded', ['slug' => $slug, 'codes' => implode(', ', $codes)]);

        return new ConnectionCheck(
            $working ? 'active' : 'degraded',
            $message,
            $checks + ['account' => true] + $readiness + ['codes' => implode(',', $codes)],
        );
    }

    public function deleteBlockers(Connection $connection): array
    {
        // The kernel refuses itself while references, operations or waiting deliveries remain.
        return [];
    }

    /**
     * Steps 4 to 6 of §5.5 and the proforma readiness, from the stored snapshot and the quota.
     *
     * @return array{0: list<string>, 1: array<string, scalar|null>} codes (those of LIMITS alone do not degrade) and the check values
     */
    public function readiness(Connection $connection, FakturoidClients $clients): array
    {
        $settings = $clients->settings();
        $account = AccountSnapshots::stored($connection) ?? [];
        $banks = is_array($account['bank_accounts'] ?? null) ? $account['bank_accounts'] : [];
        $plan = AccountSnapshots::plan($connection);
        $features = Plans::features($plan);
        $paired = array_filter($banks, static fn ($b) => is_array($b) && ($b['pairing'] ?? false) === true) !== [];
        $usage = $clients->quota()->usage($connection);
        $codes = [];

        if ($banks === []) {
            $codes[] = self::NO_BANK_ACCOUNT;
        }

        if ($features['webhooks'] === false) {
            $codes[] = self::NO_WEBHOOKS;
        }

        if ($features['pairing'] === false || !$paired) {
            $codes[] = self::NO_PAIRING;
        }

        $policy = new EmailPolicy($settings, $clients->quota()->clock());
        $mails = $this->mails === null ? null : ($this->mails)();
        $ledger = $mails?->active() ?? false;

        if ($features['messages'] === false && ($ledger ? $mails->serviceSends($connection->environment()) : $policy->any($connection))) {
            $codes[] = self::NO_MESSAGES;
        }

        if ($ledger && ($policy->any($connection) || filter_var($settings->get($connection, 'payments.thank_you_email', false), FILTER_VALIDATE_BOOLEAN))) {
            $codes[] = self::OLD_EMAIL_SETTINGS;
        }

        $inventory = $settings->get($connection, 'items.mode') === 'sku' || $settings->get($connection, 'items.require_inventory') === true;

        if ($inventory && $features['inventory'] === false) {
            $codes[] = self::NO_INVENTORY;
        }

        if ($usage['share'] !== null && $usage['share'] >= QuotaBudget::LOW_SHARE) {
            $codes[] = self::QUOTA_LOW;
        }

        if ($usage['share'] !== null && $usage['share'] >= 1) {
            $codes[] = self::QUOTA_EXHAUSTED;
        }

        $setting = $settings->get($connection, 'advance.scenario');
        $scenario = self::advanceScenario($connection, $setting);

        if (AdvanceScenario::invalid($setting)) {
            $codes[] = self::ADVANCE_SCENARIO_INVALID;
        } elseif (self::proformasEnabled($settings->forConnection($connection)) && $scenario === null) {
            $codes[] = self::ADVANCE_SCENARIO_UNSET;
        }

        // `on_order` needs the payment method on the order snapshot (K45); without it proformas stay manual.
        if ($settings->get($connection, 'proforma.trigger') === ProformaTrigger::ON_ORDER && !ProformaTrigger::supported()) {
            $codes[] = self::PAYMENT_METHOD_UNKNOWN;
        }

        if ($settings->get($connection, 'proforma.trigger', 'manual') !== ProformaTrigger::OFF && VariableSymbol::mode($connection, $settings) === VariableSymbol::ORDER
            && !VariableSymbol::searchVerified($connection, $settings)) {
            $codes[] = self::VS_CHECK_UNAVAILABLE;
        }

        return [$codes, [
            'bank_account' => $banks !== [],
            'plan' => $plan,
            'webhooks' => $features['webhooks'],
            'pairing' => $features['pairing'] === false ? false : $paired,
            'inventory' => $features['inventory'],
            'peppol' => $features['peppol'],
            'messages' => $features['messages'],
            'quota_used' => $usage['used'],
            'quota_limit' => $usage['limit'],
            'orders_left' => $usage['orders_left'],
            'advance_scenario' => $scenario,
            'advance_scenario_source' => $scenario === null ? null : (is_string($setting) && $setting !== '' ? AdvanceScenario::FROM_SETTING : AdvanceScenario::FROM_VAT_STATUS),
            'proforma_trigger' => ProformaTrigger::effective($settings->get($connection, 'proforma.trigger')),
        ]];
    }

    /**
     * The advance scenario in effect (spec §11.3, AdvanceScenario::effective()): the setting when it is valid, else by
     * the account's VAT status. Null while it is unset, invalid or does not follow from the VAT status. The shop's
     * accountant confirms it.
     */
    public static function advanceScenario(Connection $connection, mixed $setting): ?string
    {
        return AdvanceScenario::effective($connection, $setting);
    }

    /**
     * Proformas count as enabled when they are issued automatically (`proforma.trigger=on_order`) or for some
     * payment methods (`proforma.methods`); the default manual trigger alone does not make the advance scenario a
     * readiness failure, since the manual action refuses without it.
     *
     * @param array<string, mixed> $settings
     */
    public static function proformasEnabled(array $settings): bool
    {
        $proforma = is_array($settings['proforma'] ?? null) ? $settings['proforma'] : [];

        return ($proforma['trigger'] ?? 'manual') !== 'off'
            && (($proforma['trigger'] ?? 'manual') === 'on_order' || !empty($proforma['methods']));
    }
}
