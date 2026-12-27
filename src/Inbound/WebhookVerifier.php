<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;

/**
 * Authenticates a Fakturoid webhook (spec §16.1). Fakturoid signs nothing: it sends the `auth_header` given when the
 * webhook was created, so the whole `Authorization` header is compared in constant time with `Bearer <token>` of the
 * connection's secret `webhook_token` (and `webhook_token_next` while a rotation is under way). The body is not
 * read before that. A connection without a token accepts nothing.
 *
 * A refusal fires `aFinaFakturoid.WebhookRejected` (no body, no header, no token) and then lets the kernel answer
 * 401. `Idempotency-Key` is the event id the kernel deduplicates by; it is not a natural key (A.26 unverified).
 */
final class WebhookVerifier implements ConnectorWebhookVerifierInterface
{
    public const EVENT_REJECTED = 'aFinaFakturoid.WebhookRejected';

    public const ROUTE = 'afina/webhooks';

    public function __construct(private readonly ConnectionRepository $connections)
    {
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $credentials = $this->connections->credentials($connection->id());
        $tokens = array_values(array_filter([$credentials['webhook_token'] ?? '', $credentials['webhook_token_next'] ?? ''],
            static fn ($t) => is_string($t) && $t !== ''));

        if ($tokens === []) {
            $this->reject($connection, 'no_token');
        }

        $given = (string) $request->header('Authorization');
        $match = false;

        foreach ($tokens as $token) {
            // Every token is compared, so the time does not tell which one matched.
            $match = hash_equals('Bearer ' . $token, $given) || $match;
        }

        if (!$match) {
            $this->reject($connection, 'token');
        }

        $body = json_decode($request->rawBody, true);
        $event = is_array($body) && is_string($body['event_name'] ?? null) ? substr($body['event_name'], 0, 128) : '';

        return new VerifiedWebhook($connection->environment(), $event, self::eventId($request->header('Idempotency-Key')),
            storedBody: self::withoutPublicUrl($body));
    }

    /** The body kept by the kernel without the buyer's secret link; null (keep as received) when it has none. */
    private static function withoutPublicUrl(mixed $body): ?string
    {
        if (!is_array($body) || !isset($body['body']['public_html_url'])) {
            return null;
        }

        unset($body['body']['public_html_url']);
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? null : $json;
    }

    /** The delivery key as the event id: a plain key as is, anything else bounded and told apart by its hash. */
    public static function eventId(?string $key): ?string
    {
        $key = trim((string) $key);

        if ($key === '') {
            return null;
        }

        return preg_match('~^[0-9A-Za-z-]{1,64}$~D', $key) === 1 ? $key : 'k-' . hash('sha256', $key);
    }

    private function reject(Connection $connection, string $reason): never
    {
        SoftEvents::fire(self::EVENT_REJECTED, [
            'route' => self::ROUTE,
            'provider' => $connection->provider(),
            'connection_public_id' => $connection->publicId(),
            'reason' => $reason,
            'ip' => SoftEvents::ip(),
            'at' => SoftEvents::now(),
        ]);

        throw new WebhookRejectedException('The webhook is not authorized.');
    }
}
