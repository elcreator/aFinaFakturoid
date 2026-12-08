<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Support\Clock;

/**
 * Installs and rotates the webhook of a connection in Fakturoid (spec §16.1). The token is 32 random bytes kept in
 * the connection's secrets; it is stored before Fakturoid hears of it, so a webhook never sends a token the site
 * does not accept. It is never printed or logged. The webhook's id and URL go to the setting `webhook`.
 *
 * Rotation keeps the old token valid while the new one is offered as `webhook_token_next`; only once Fakturoid
 * confirmed the change does the new one replace it. A refusal drops the new token; an answer lost in transit keeps
 * both, and running the rotation again sends the same new token.
 */
final class Webhooks
{
    public const SETTING = 'webhook';

    /** §16.1, plus `invoice_sent` for the K44 delivery status. */
    public const EVENTS = [
        'invoice_created', 'invoice_updated', 'invoice_paid', 'invoice_payment_added', 'invoice_payment_removed',
        'invoice_cancelled', 'invoice_cancellation_removed', 'invoice_overdue', 'invoice_uncollectible', 'invoice_removed', 'invoice_sent',
    ];

    public function __construct(private readonly ConnectionRepository $connections, private readonly FakturoidClients $clients, private readonly Clock $clock)
    {
    }

    /**
     * The webhook URL of the connection on the site's base URL: the kernel's route `afina/webhooks/<public id>`.
     *
     * @throws \InvalidArgumentException without a usable base, or with plain http on a live connection (the message is
     *                                   a lang key)
     */
    public static function url(Connection $connection, ?string $base): string
    {
        $base = rtrim(trim((string) $base), '/');

        if ($base === '' || filter_var($base, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://~i', $base)) {
            throw new \InvalidArgumentException('console_webhooks_no_url');
        }

        if ($connection->environment() === 'live' && !str_starts_with(strtolower($base), 'https://')) {
            throw new \InvalidArgumentException('console_webhooks_https');
        }

        return $base . '/' . WebhookVerifier::ROUTE . '/' . $connection->publicId();
    }

    /** The site's base URL as the CMS knows it, never from a request's Host. */
    public static function siteUrl(): ?string
    {
        foreach (['EVO_SITE_URL', 'MODX_SITE_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant)) && constant($constant) !== '') {
                return (string) constant($constant);
            }
        }

        return null;
    }

    /**
     * @return array{id: int, url: string, created: bool}
     * @throws FakturoidException PolicyRefused PLAN_UPGRADE_REQUIRED (no webhooks on the plan) or POLICY_REFUSED (the
     *                            app is not approved for webhooks, A.25)
     */
    public function install(Connection $connection, string $url): array
    {
        $token = $this->token($connection, 'webhook_token');
        $client = $this->clients->forConnection($connection);
        $existing = null;

        foreach ($client->get('webhooks.json')->data as $hook) {
            if (is_array($hook) && ($hook['webhook_url'] ?? null) === $url) {
                $existing = $hook;
                break;
            }
        }

        $body = ['webhook_url' => $url, 'auth_header' => 'Bearer ' . $token, 'events' => self::EVENTS, 'active' => true];
        $hook = $existing === null ? $client->post('webhooks.json', $body)->data : $client->patch("webhooks/{$existing['id']}.json", $body)->data;
        $id = (int) ($hook['id'] ?? $existing['id'] ?? 0);
        $this->remember($connection, ['id' => $id, 'url' => $url, 'events' => self::EVENTS, 'installed_at' => $this->clock->now()->format(DATE_ATOM)]);

        return ['id' => $id, 'url' => $url, 'created' => $existing === null];
    }

    /**
     * @return array{id: int}
     * @throws \LogicException when no webhook was installed (the message is a lang key)
     * @throws FakturoidException a refusal (the new token is dropped) or a lost answer (both tokens stay valid)
     */
    public function rotate(Connection $connection): array
    {
        $hook = $connection->config()[self::SETTING] ?? null;

        if (!is_array($hook) || (int) ($hook['id'] ?? 0) <= 0) {
            throw new \LogicException('console_webhooks_not_installed');
        }

        $next = $this->token($connection, 'webhook_token_next');

        try {
            $this->clients->forConnection($connection)->patch("webhooks/{$hook['id']}.json", ['auth_header' => 'Bearer ' . $next]);
        } catch (InDoubt|Transient $e) {
            throw $e;
        } catch (FakturoidException $e) {
            $this->credentials($connection, ['webhook_token_next' => null]);

            throw $e;
        }

        $this->credentials($connection, ['webhook_token' => $next, 'webhook_token_next' => null]);

        return ['id' => (int) $hook['id']];
    }

    /** The stored token under $key, or a new one stored first. */
    private function token(Connection $connection, string $key): string
    {
        $current = $this->connections->credentials($connection->id())[$key] ?? '';

        if (is_string($current) && strlen($current) >= 32) {
            return $current;
        }

        $token = bin2hex(random_bytes(32));
        $this->credentials($connection, [$key => $token]);

        return $token;
    }

    /** @param array<string, ?string> $update */
    private function credentials(Connection $connection, array $update): void
    {
        $this->connections->withLock($connection->id(), fn (Connection $current) => $this->connections->replaceCredentials($current->id(), $current->credentialsRevision(), $update));
    }

    /** @param array<string, mixed> $hook */
    private function remember(Connection $connection, array $hook): void
    {
        $this->connections->withLock($connection->id(), function (Connection $current) use ($hook): void {
            $this->connections->upsert(new ConnectionChange($current->provider(), $current->type(), $current->environment(), $current->accountKey(),
                $current->status(), array_replace($current->config(), [self::SETTING => $hook]), $current->configRevision(), $current->configKey()));
        });
    }
}
