<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/**
 * Webhooks and events of FakeFakturoid (FK06): webhook CRUD (A.25), `events.json` and `events/paid.json` (A.28), and
 * the deliveries Fakturoid would send (A.26), kept in an outbox. In-process a test pumps them into the kernel's
 * intake; over HTTP `/__fake/webhooks/flush` posts them.
 *
 * - On a plan without webhooks (Zdarma) every webhook endpoint answers 403 `upgrade_required` (verified on a
 *   production account); the switch `webhooks_unapproved` answers 403 `forbidden`, as for an OAuth app Fakturoid has
 *   not approved (the body is the fake's assumption).
 * - A delivery is `{webhook_id, event_name, created_at, body}` with the webhook's `auth_header` as `Authorization`
 *   and an `Idempotency-Key` (a UUID v7). A redelivery keeps the key unless `webhook_retry_new_key` is on.
 * - Events carry `related_objects` (`[{type: Invoice, id}]`) unless `events_omit_related_objects` is on;
 *   `events/paid.json` lists `invoice_paid` only (assumption).
 */
final class FakeWebhooks
{
    /** Invoice events of A.26. */
    public const EVENTS = [
        'invoice_created', 'invoice_updated', 'invoice_removed', 'invoice_restored', 'invoice_overdue', 'invoice_paid',
        'invoice_payment_added', 'invoice_payment_removed', 'invoice_sent', 'invoice_locked', 'invoice_unlocked',
        'invoice_cancelled', 'invoice_cancellation_removed', 'invoice_uncollectible', 'invoice_uncollectible_removed',
    ];

    public const PAID_EVENTS = ['invoice_paid'];

    /** Fakturoid gives up after 5 retries (A.26). */
    public const MAX_ATTEMPTS = 6;

    public function __construct(private readonly FakeFakturoid $fake)
    {
    }

    public function register(): void
    {
        $this->fake
            ->route('GET', '/accounts/{slug}/webhooks.json', fn (FakeRequest $r) => $this->guarded($r, fn () => FakeResponse::json(200, $this->page($this->hooks($r), $r->query))))
            ->route('POST', '/accounts/{slug}/webhooks.json', fn (FakeRequest $r) => $this->guarded($r, fn () => $this->create($r)))
            ->route('GET', '/accounts/{slug}/webhooks/{id}.json', fn (FakeRequest $r) => $this->guarded($r, fn () => FakeResponse::json(200, $this->hook($r))))
            ->route('PATCH', '/accounts/{slug}/webhooks/{id}.json', fn (FakeRequest $r) => $this->guarded($r, fn () => $this->update($r)))
            ->route('DELETE', '/accounts/{slug}/webhooks/{id}.json', fn (FakeRequest $r) => $this->guarded($r, fn () => $this->delete($r)))
            ->route('GET', '/accounts/{slug}/events.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->events($r, null)))
            ->route('GET', '/accounts/{slug}/events/paid.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->events($r, self::PAID_EVENTS)));
    }

    // ---- Recording ------------------------------------------------------------------------------------------

    /**
     * Records an event of an invoice and queues a delivery to every active webhook of the account that wants it.
     *
     * @param array<string, mixed> $invoice the invoice as it is now
     */
    public function emit(string $slug, string $name, array $invoice): void
    {
        $state = $this->fake->state();

        if (!isset($state->accounts[$slug])) {
            return;
        }

        $now = $this->timestamp();
        $state->accounts[$slug]['events'][] = [
            'name' => $name,
            'created_at' => $now,
            'user_id' => null,
            'text' => $name . ' ' . ($invoice['number'] ?? ''),
            'related_objects' => [['type' => 'Invoice', 'id' => (int) ($invoice['id'] ?? 0)]],
            'params' => [],
        ];

        foreach ($state->accounts[$slug]['webhooks'] ?? [] as $hook) {
            if (($hook['active'] ?? false) !== true || !in_array($name, (array) ($hook['events'] ?? []), true)) {
                continue;
            }

            $state->deliveries[] = [
                'id' => ++$state->sequence,
                'account' => $slug,
                'webhook_id' => (int) $hook['id'],
                'url' => (string) $hook['webhook_url'],
                'event_name' => $name,
                'headers' => array_filter([
                    'Content-Type' => 'application/json',
                    'Authorization' => $hook['auth_header'] ?? null,
                    'Idempotency-Key' => $this->uuid7(),
                ], static fn ($v) => $v !== null && $v !== ''),
                'body' => (string) json_encode(['webhook_id' => (int) $hook['id'], 'event_name' => $name, 'created_at' => $now, 'body' => $invoice],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'attempts' => 0,
            ];
        }
    }

    // ---- Deliveries -----------------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> deliveries not yet sent, oldest first */
    public function deliveries(): array
    {
        return array_values($this->fake->state()->deliveries);
    }

    /** @return list<array<string, mixed>> the pending deliveries, removed from the outbox */
    public function take(): array
    {
        $out = $this->deliveries();
        $this->fake->state()->deliveries = [];

        return $out;
    }

    /**
     * The same delivery sent once more, as a retry after a failed answer: the same body, and the same
     * `Idempotency-Key` unless `webhook_retry_new_key` is on.
     *
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     */
    public function redeliver(array $delivery): array
    {
        if ($this->fake->switchOn('webhook_retry_new_key')) {
            $delivery['headers']['Idempotency-Key'] = $this->uuid7();
        }

        $delivery['attempts'] = (int) ($delivery['attempts'] ?? 0) + 1;

        return $delivery;
    }

    /**
     * Sends each pending delivery with `$send` (url, headers, body → HTTP status). A 2xx removes it; anything else
     * keeps it for a retry until MAX_ATTEMPTS.
     *
     * @param callable(string, array<string, string>, string): int $send
     * @return list<array{id: int, event_name: string, status: int}>
     */
    public function flush(callable $send): array
    {
        $results = [];
        $left = [];

        foreach ($this->deliveries() as $delivery) {
            try {
                $status = (int) $send((string) $delivery['url'], (array) $delivery['headers'], (string) $delivery['body']);
            } catch (\Throwable) {
                $status = 0;
            }

            $results[] = ['id' => (int) $delivery['id'], 'event_name' => (string) $delivery['event_name'], 'status' => $status];

            if ($status < 200 || $status >= 300) {
                $retry = $this->redeliver($delivery);

                if ($retry['attempts'] < self::MAX_ATTEMPTS) {
                    $left[] = $retry;
                }
            }
        }

        $this->fake->state()->deliveries = $left;

        return $results;
    }

    /**
     * A plain-PHP sender for the HTTP mode (no CMS autoloader there).
     *
     * @return callable(string, array<string, string>, string): int
     */
    public static function streamSender(float $timeout = 10.0): callable
    {
        return static function (string $url, array $headers, string $body) use ($timeout): int {
            $lines = [];

            foreach ($headers as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }

            $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body,
                'ignore_errors' => true, 'timeout' => $timeout]]);
            set_error_handler(static fn (): bool => true);

            try {
                file_get_contents($url, false, $context);
                // $http_response_header is deprecated from PHP 8.5.
                $answered = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
            } finally {
                restore_error_handler();
            }

            $status = 0;

            foreach ($answered as $line) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }

            return $status;
        };
    }

    // ---- Endpoints ------------------------------------------------------------------------------------------

    /** @param callable(): FakeResponse $handler */
    private function guarded(FakeRequest $request, callable $handler): FakeResponse
    {
        $account = $this->fake->account($request->params['slug']);

        if (($account['account']['plan'] ?? null) === 'Zdarma') {
            return FakeResponse::error(403, 'upgrade_required', 'API webhooks are available in plans Lite, Everyday and Max.');
        }

        if ($this->fake->switchOn('webhooks_unapproved')) {
            return FakeResponse::error(403, 'forbidden', 'Webhooks of this application are not enabled.');
        }

        return $handler();
    }

    /** @return array<string, array<string, mixed>> */
    private function hooks(FakeRequest $request): array
    {
        return $this->fake->account($request->params['slug'])['webhooks'] ?? [];
    }

    /** @return array<string, mixed> */
    private function hook(FakeRequest $request): array
    {
        return $this->hooks($request)[$request->params['id']] ?? throw new FakeRejection(FakeResponse::error(404, 'not_found', 'Unknown webhook.'));
    }

    private function create(FakeRequest $request): FakeResponse
    {
        $input = $request->input();
        $error = $this->invalid($input, true);

        if ($error !== null) {
            return $error;
        }

        $slug = $request->params['slug'];
        $id = $this->fake->nextId();
        $now = $this->timestamp();
        $hook = [
            'id' => $id,
            'webhook_url' => (string) $input['webhook_url'],
            'auth_header' => isset($input['auth_header']) ? (string) $input['auth_header'] : null,
            'active' => (bool) ($input['active'] ?? true),
            'events' => array_values(array_map('strval', (array) $input['events'])),
            'url' => 'https://' . FakeFakturoid::HOST . FakeFakturoid::API_PREFIX . "/accounts/{$slug}/webhooks/{$id}.json",
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->fake->state()->accounts[$slug]['webhooks'][(string) $id] = $hook;

        return FakeResponse::json(201, $hook);
    }

    private function update(FakeRequest $request): FakeResponse
    {
        $hook = $this->hook($request);
        $input = $request->input();
        $error = $this->invalid($input, false);

        if ($error !== null) {
            return $error;
        }

        foreach (['webhook_url', 'auth_header', 'active', 'events'] as $field) {
            if (array_key_exists($field, $input)) {
                $hook[$field] = match ($field) {
                    'active' => (bool) $input[$field],
                    'events' => array_values(array_map('strval', (array) $input[$field])),
                    default => $input[$field] === null ? null : (string) $input[$field],
                };
            }
        }

        $hook['updated_at'] = $this->timestamp();
        $this->fake->state()->accounts[$request->params['slug']]['webhooks'][$request->params['id']] = $hook;

        return FakeResponse::json(200, $hook);
    }

    private function delete(FakeRequest $request): FakeResponse
    {
        $this->hook($request);
        unset($this->fake->state()->accounts[$request->params['slug']]['webhooks'][$request->params['id']]);

        return new FakeResponse(204, '');
    }

    /** @param array<string, mixed> $input */
    private function invalid(array $input, bool $create): ?FakeResponse
    {
        if (($create || array_key_exists('webhook_url', $input)) && !preg_match('~^https?://\S+$~', (string) ($input['webhook_url'] ?? ''))) {
            return FakeResponse::invalid('webhook_url', 'is invalid');
        }

        if ($create || array_key_exists('events', $input)) {
            $events = $input['events'] ?? null;

            if (!is_array($events) || $events === [] || array_diff(array_map('strval', $events), self::EVENTS) !== []) {
                return FakeResponse::invalid('events', 'is invalid');
            }
        }

        return null;
    }

    /**
     * @param list<string>|null $names only these event names
     * @return list<array<string, mixed>>
     */
    private function events(FakeRequest $request, ?array $names): array
    {
        $since = isset($request->query['since']) ? new \DateTimeImmutable((string) $request->query['since']) : null;
        $omit = $this->fake->switchOn('events_omit_related_objects');
        $rows = [];

        foreach ($this->fake->account($request->params['slug'])['events'] ?? [] as $event) {
            if (($names !== null && !in_array($event['name'], $names, true)) || ($since !== null && new \DateTimeImmutable((string) $event['created_at']) < $since)) {
                continue;
            }

            if ($omit) {
                unset($event['related_objects']);
            }

            $rows[] = $event;
        }

        return $this->page($rows, $request->query);
    }

    /** @return list<array<string, mixed>> */
    private function page(array $rows, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));

        return array_slice(array_values($rows), ($page - 1) * FakeFakturoid::PAGE_SIZE, FakeFakturoid::PAGE_SIZE);
    }

    /** A UUID v7 from the fake clock and its sequence: time-ordered and reproducible. */
    private function uuid7(): string
    {
        $ms = (int) floor((float) $this->fake->now()->format('U.u') * 1000);
        $hex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT) . substr(hash('sha256', 'idem-' . ++$this->fake->state()->sequence), 0, 20);

        return sprintf('%s-%s-7%s-%x%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3),
            8 + (hexdec($hex[16]) & 3), substr($hex, 17, 3), substr($hex, 20, 12));
    }

    private function timestamp(): string
    {
        return $this->fake->now()->setTimezone(new \DateTimeZone('Europe/Prague'))->format('Y-m-d\TH:i:s.vP');
    }
}
