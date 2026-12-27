<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * A stateful fake of the Fakturoid API v3, for tests and the demo (`fakturoid:demo --fake`). No request ever leaves
 * the process (or the HTTP stub): there are no real Fakturoid calls.
 *
 * - In-process: `install($http)` answers every request to app.fakturoid.cz made through a Laravel HTTP client
 *   factory; requests to other hosts fall through to the factory's other fakes.
 * - HTTP: FakeHttpServer serves the same engine behind `php -S`, keeping its state in a file.
 *
 * The engine checks the User-Agent (400 without one, A.2), the bearer token (oauth/token issues them), counts the
 * per-window limit (`X-RateLimit*` headers with configurable q/w) and the monthly requests of each account. Every
 * request is journaled (method, path, query, body with secrets masked, status, fake-clock time); faults can be
 * injected per method and path. Routes are a table (see route()), so later steps add endpoints the same way.
 *
 * The engine depends on plain PHP only, so the HTTP stub runs without the CMS autoloader. Anything not verified in
 * the spec's Appendix A is a named switch or listed in docs/fakturoid-api-notes.md.
 */
final class FakeFakturoid
{
    public const HOST = 'app.fakturoid.cz';
    public const API_PREFIX = '/api/v3';

    /** The seeded OAuth app and a refresh grant it already holds (invented values). */
    public const CLIENT_ID = 'fake-fakturoid-client-id-0001';
    public const CLIENT_SECRET = 'fake-fakturoid-client-secret-for-tests-only';
    public const REFRESH_TOKEN = 'fake-fakturoid-refresh-grant-for-tests-only';

    /** Authorization codes expire after 5 minutes (A.4). */
    public const CODE_TTL = 300;

    /** Paths below /api/v3 that take no bearer token. */
    public const OAUTH_PATHS = ['/oauth', '/oauth/token', '/oauth/revoke'];

    /** Seeded accounts: a paid plan, the free plan with its subject limit, and a Slovak account with inventory. */
    public const ACCOUNT = 'demo-shop';
    public const FREE_ACCOUNT = 'free-shop';
    public const SK_ACCOUNT = 'sk-shop';

    public const TOKEN_TTL = 7200;
    public const PAGE_SIZE = 40;
    public const MASK = '********';

    /** Unverified behaviour (Appendix A, U): off means the stricter or simpler reading. */
    public const SWITCHES = [
        // A.11: custom_id uniqueness is not documented. On: a second subject or invoice with the same custom_id is 422.
        'custom_id_unique' => false,
        // A.17: whether the API fills exchange_rate itself. On: a missing rate is filled from FX_RATES; off: 422.
        'exchange_rate_autofill' => false,
        // Whether an empty client_* field on an invoice clears the subject's value. On: "" prints nothing; off: the
        // subject's value is used, as for a field not sent.
        'client_empty_overrides' => true,
        // Whether VAT is rounded per line or per rate summary. On: per rate (the sum of a rate's lines, rounded once),
        // so Fakturoid's total can differ from the shop's by a minor unit; off: per line.
        'vat_per_rate_summary' => false,
        // Whether the PDF of a paid invoice shows the payment. On: its bytes differ once the invoice is paid; off: the
        // PDF stays as issued.
        'pdf_marks_paid' => false,
        // A.26: whether a retried webhook delivery keeps its Idempotency-Key. On: each retry carries a new key.
        'webhook_retry_new_key' => false,
        // A.28: whether events name their invoice. On: events carry no `related_objects`.
        'events_omit_related_objects' => false,
        // Whether the invoice index carries `payments`. On: list rows have no `payments`; only the detail does.
        'index_omits_payments' => false,
        // Whether a payment moves the invoice's `updated_at`. On: it does not, so `updated_since` misses payments.
        'payments_keep_updated_at' => false,
        // A.25: webhooks of an OAuth app need Fakturoid's approval. On: the app is not approved (403 `forbidden`, an
        // assumed body).
        'webhooks_unapproved' => false,
        // A.14: Fakturoid documents no rule for variable_symbol. On: one that is not 1 to 10 digits is 422.
        'variable_symbol_strict' => false,
        // A.14: whether a sent variable_symbol is kept. On: Fakturoid derives it from the number anyway.
        'variable_symbol_rewritten' => false,
        // Whether invoices/search.json searches the variable symbol. On: it does not, so only the package's own
        // intents reveal a collision.
        'search_omits_variable_symbol' => false,
        // A.36: whether Fakturoid issues a tax document for a partial payment of a `tax_document` proforma. On: one per
        // payment; off: only for the payment that pays the proforma in full.
        'tax_document_on_partial_payment' => false,
        // A.20: create_tax_document.json for a payment that has a tax document already is not described. Off: 422
        // `document` (the documented refusal); on: 201 with the payment as it is.
        'tax_document_create_existing' => false,
        // Whether bank pairing records a payment of another amount than the document's remaining amount. Off: only the
        // exact remaining amount pairs; on: any amount up to it pairs as a partial payment.
        'pairing_partial_amounts' => false,
        // A.18: one correction per invoice is a rule of the UI. Off: a second correction of an invoice is 422
        // `correction_id`; on: the API takes it.
        'correction_multiple' => false,
        // A.18: the sign of a payment on a correction is not documented. Off: the amount is negative like the
        // correction (a positive one is 422 `amount`); on: a positive amount is taken as the refund.
        'correction_payment_positive' => false,
        // A.22: whether a paid invoice of a non-VAT payer can be cancelled. Off: it can; on: 422 `event`.
        'cancel_paid_refused' => false,
        // A.18: whether a non-VAT payer may issue a correction. Off: 422 `document_type` (a rule of the UI); on: taken.
        'correction_non_vat_payer' => false,
        // A.18: whether a correction honours `vat_price_mode`. Off: it does; on: its prices count without VAT.
        'correction_ignores_price_mode' => false,
        // Whether fire.json answers the document. Off: 204 without a body; on: 200 with the document.
        'fire_returns_document' => false,
        // Whether emailing a document sets its `sent_at`. Off: it does not, so a lost answer stays unproven; on: it does.
        'message_sets_sent_at' => false,
    ];

    /** Rates the fake fills in when `exchange_rate_autofill` is on, per account currency. */
    public const FX_RATES = ['CZK' => ['EUR' => '25.0', 'USD' => '23.0'], 'EUR' => ['CZK' => '0.04', 'USD' => '0.92']];

    /** Request keys the journal masks at any depth. */
    private const SECRET_KEYS = ['access_token', 'refresh_token', 'client_secret', 'client_id', 'token', 'auth_header', 'webhook_token', 'webhook_token_next', 'password', 'code'];

    private FakeState $state;

    private ?FakeWebhooks $webhooks = null;

    private FakeApi $api;

    /** @var list<array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    /** HTTP mode: serve any host. */
    private bool $anyHost = false;

    public function __construct(?FakeState $state = null)
    {
        $this->state = $state ?? self::seededState();
        $this->api = new FakeApi($this);
        $this->api->register();
        $this->webhooks()->register();
    }

    /** Webhook CRUD, events and the outbox of deliveries (FK06). */
    public function webhooks(): FakeWebhooks
    {
        return $this->webhooks ??= new FakeWebhooks($this);
    }

    /** The API engine: shared by the merchant's actions, which change documents as Fakturoid does (FK08). */
    public function api(): FakeApi
    {
        return $this->api;
    }

    /** What the merchant does in Fakturoid's UI: payments by hand, sending, cancelling, editing. */
    public function merchant(): FakeMerchant
    {
        return new FakeMerchant($this);
    }

    public static function seeded(): self
    {
        return new self();
    }

    public static function fromArray(array $data): self
    {
        return new self(FakeState::fromArray($data));
    }

    public function toArray(): array
    {
        return $this->state->toArray();
    }

    /** Forgets everything (tokens, documents, journal, faults) and starts from `$state`. */
    public function resetTo(FakeState $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** @internal for the engine's own handlers */
    public function state(): FakeState
    {
        return $this->state;
    }

    /** HTTP mode: answer whatever host the request names. */
    public function serveAnyHost(): self
    {
        $this->anyHost = true;

        return $this;
    }

    /**
     * Adds an endpoint. `$pattern` is a path below /api/v3 with `{slug}` (an account) and `{id}` (digits)
     * placeholders, e.g. `/accounts/{slug}/invoices/{id}.json`. The handler gets a FakeRequest whose params hold
     * the placeholders; `{slug}` is checked to be a known account first.
     *
     * @param callable(FakeRequest): FakeResponse $handler
     */
    public function route(string $method, string $pattern, callable $handler): self
    {
        $regex = strtr(preg_quote($pattern, '~'), ['\{slug\}' => '(?P<slug>[A-Za-z0-9_-]+)', '\{id\}' => '(?P<id>\d+)', '\{payment\}' => '(?P<payment>\d+)']);
        $route = ['method' => strtoupper($method), 'regex' => '~^' . $regex . '$~', 'handler' => $handler];

        // The same method and pattern again replaces the handler, so a test can override a served endpoint.
        foreach ($this->routes as $i => $existing) {
            if ($existing['method'] === $route['method'] && $existing['regex'] === $route['regex']) {
                $this->routes[$i] = $route;

                return $this;
            }
        }

        $this->routes[] = $route;

        return $this;
    }

    // ---- In-process adapter ---------------------------------------------------------------------------------

    /** Answers app.fakturoid.cz on `$http`; other hosts fall through to its other fakes. */
    public function install(Factory $http): Factory
    {
        return $http->fake(function (Request $request) {
            if (!$this->recognises($request->url())) {
                return null;
            }

            $headers = [];

            foreach ($request->headers() as $name => $values) {
                $headers[$name] = implode(', ', (array) $values);
            }

            $response = $this->handle($request->method(), $request->url(), $headers, $request->body());

            if ($response->timeout !== null) {
                return Factory::failedConnection($response->timeout->kind === Fault::TIMEOUT
                    ? 'cURL error 28: Connection timed out after 10001 milliseconds (FakeFakturoid timeout)'
                    : 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received (FakeFakturoid timeout_after_write)');
            }

            return Factory::response($response->body, $response->status, $response->headers);
        });
    }

    public function recognises(string $url): bool
    {
        return $this->anyHost || strtolower((string) parse_url($url, PHP_URL_HOST)) === self::HOST;
    }

    // ---- Engine ---------------------------------------------------------------------------------------------

    /** @param array<string, string|list<string>> $headers */
    public function handle(string $method, string $url, array $headers = [], string $body = ''): FakeResponse
    {
        $method = strtoupper($method);
        $parts = parse_url($url) ?: [];
        $fullPath = '/' . ltrim(rawurldecode((string) ($parts['path'] ?? '/')), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);
        $headers = self::normalizeHeaders($headers);
        $params = self::parseBody($headers, $body);
        $fault = null;

        if (!str_starts_with($fullPath, self::API_PREFIX . '/')) {
            $response = FakeResponse::error(404, 'not_found', 'FakeFakturoid serves only /api/v3.');
        } elseif ($fullPath !== self::API_PREFIX . '/oauth' && !self::validUserAgent($headers['user-agent'] ?? '')) {
            // A.2: a missing User-Agent is refused before anything else (not on the authorize page, which the owner's
            // browser opens).
            $response = FakeResponse::error(400, 'user_agent_missing', 'User-Agent "AppName (contact@email)" is required.');
        } else {
            $fault = $this->takeFault($method, $fullPath);
            $request = new FakeRequest($method, substr($fullPath, strlen(self::API_PREFIX)), $query, $params, $headers);
            $response = $fault !== null && !$fault->appliesRequest()
                ? $this->faultResponse($fault)
                : $this->dispatch($request, $fault);

            if ($fault !== null && $fault->isTimeout()) {
                $response = $response->withTimeout($fault);
            }
        }

        $this->state->journal[] = (new FakeCall(
            $method,
            $fullPath,
            $this->journalSafe(array_map(static fn ($v) => is_array($v) ? (string) json_encode($v) : (string) $v, $query)),
            is_array($params) ? $this->journalSafe($params) : self::MASK,
            $response->status,
            $this->now()->format('Y-m-d\TH:i:s.vP'),
            self::authScheme($headers['authorization'] ?? ''),
            $fault?->kind,
        ))->toArray();

        return $response;
    }

    private function dispatch(FakeRequest $request, ?Fault $fault): FakeResponse
    {
        try {
            if (in_array($request->path, self::OAUTH_PATHS, true)) {
                return $this->routeTo($request);
            }

            $this->authenticate($request);
            $limited = $this->countRequest();

            if ($limited !== null) {
                return $limited;
            }

            $response = $this->routeTo($request);

            if ($fault?->kind === Fault::DUPLICATE_CUSTOM_ID && $response->status >= 200 && $response->status < 300) {
                $this->routeTo($request);
            }

            return $response->withHeaders($this->rateHeaders());
        } catch (FakeRejection $e) {
            return $e->response->withHeaders(in_array($request->path, self::OAUTH_PATHS, true) ? [] : $this->rateHeaders());
        }
    }

    private function routeTo(FakeRequest $request): FakeResponse
    {
        $pathKnown = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $m) !== 1) {
                continue;
            }

            $pathKnown = true;

            if ($route['method'] !== $request->method) {
                continue;
            }

            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);

            if (isset($params['slug'])) {
                $this->countMonthly($params['slug']);
            }

            return ($route['handler'])($request->withParams($params));
        }

        return $pathKnown
            ? FakeResponse::error(405, 'method_not_allowed', 'FakeFakturoid does not serve this method here.')
            : FakeResponse::error(404, 'not_found', 'FakeFakturoid does not serve this path.');
    }

    private function authenticate(FakeRequest $request): void
    {
        $header = $request->headers['authorization'] ?? '';
        $token = preg_match('~^Bearer\s+(\S+)$~i', $header, $m) === 1 ? $m[1] : null;
        $row = $token !== null ? ($this->state->tokens[$token] ?? null) : null;

        if ($row === null || $row['expires_at'] <= $this->now()->getTimestamp()) {
            throw new FakeRejection(FakeResponse::error(401, 'invalid_token', 'The access token is missing, unknown or expired.'));
        }
    }

    /** The account's monthly request counter (A.6), restarted on the first request of a new month. */
    private function countMonthly(string $slug): void
    {
        $this->account($slug);
        $account = &$this->state->accounts[$slug];
        $month = $this->now()->format('Y-m');

        if (($account['calls_month'] ?? null) !== $month) {
            $account['calls_month'] = $month;
            $account['api_calls_used'] = 0;
        }

        $account['api_calls_used']++;
    }

    /** Counts one request in the current window; answers 429 when the window is spent. */
    private function countRequest(): ?FakeResponse
    {
        $now = $this->now()->getTimestamp();
        $rate = &$this->state->rate;

        if ($rate['started'] === null || $now - (int) $rate['started'] >= (int) $rate['w']) {
            $rate['started'] = $now;
            $rate['count'] = 0;
        }

        $rate['count']++;

        return $rate['count'] > (int) $rate['q']
            ? FakeResponse::error(429, 'too_many_requests', 'Rate limit exceeded.')->withHeaders($this->rateHeaders())
            : null;
    }

    /** @return array<string, string> */
    private function rateHeaders(?int $reset = null): array
    {
        $rate = $this->state->rate;
        $elapsed = $rate['started'] === null ? 0 : $this->now()->getTimestamp() - (int) $rate['started'];

        return [
            'X-RateLimit-Policy' => sprintf('default;q=%d;w=%d', $rate['q'], $rate['w']),
            'X-RateLimit' => sprintf('default;r=%d;t=%d', $reset !== null ? 0 : max(0, (int) $rate['q'] - (int) $rate['count']), $reset ?? max(0, (int) $rate['w'] - $elapsed)),
        ];
    }

    private function faultResponse(Fault $fault): FakeResponse
    {
        return match ($fault->kind) {
            Fault::RATE_LIMITED => FakeResponse::error(429, 'too_many_requests', 'Rate limit exceeded (injected by FakeFakturoid).')
                ->withHeaders($this->rateHeaders($fault->reset)),
            Fault::SERVER_ERROR => FakeResponse::error($fault->status, $fault->status === 503 ? 'maintenance' : 'internal_error', $fault->message ?: 'Injected by FakeFakturoid.'),
            Fault::ACCOUNT_BLOCKED => FakeResponse::error(402, 'account_blocked', 'The account is blocked (injected by FakeFakturoid).'),
            Fault::GRANT_REVOKED => FakeResponse::error(400, 'invalid_grant', 'The authorization was revoked (injected by FakeFakturoid).'),
            Fault::UNAUTHORIZED => FakeResponse::error(401, 'unauthorized', 'The access token is not accepted (injected by FakeFakturoid).'),
            Fault::PDF_NOT_READY => new FakeResponse(204, '', $this->rateHeaders()),
            Fault::FORBIDDEN => FakeResponse::error(403, $fault->message, 'Injected by FakeFakturoid.'),
            Fault::REFUSED => FakeResponse::invalid($fault->field, $fault->message),
            default => new FakeResponse(0, '', [], $fault),
        };
    }

    // ---- Faults ---------------------------------------------------------------------------------------------

    /**
     * Answers the next `$times` matching requests with `$fault`. `$path` is a glob over the request path: `*` is
     * one segment, `**` anything. A pattern without a leading slash is relative to `/api/v3/`, e.g.
     * `accounts/*\/invoices.json` or `**\/download.pdf`.
     */
    public function inject(Fault $fault, string $method = '*', string $path = '**', int $times = 1): self
    {
        $this->state->faults[] = ['fault' => $fault->toArray(), 'method' => strtoupper($method), 'path' => $path, 'remaining' => max(1, $times)];

        return $this;
    }

    public function clearFaults(): self
    {
        $this->state->faults = [];

        return $this;
    }

    private function takeFault(string $method, string $path): ?Fault
    {
        foreach ($this->state->faults as $i => $entry) {
            if (($entry['method'] === '*' || $entry['method'] === $method) && self::pathMatches($entry['path'], $path)) {
                if (--$this->state->faults[$i]['remaining'] <= 0) {
                    array_splice($this->state->faults, $i, 1);
                }

                return Fault::fromArray($entry['fault']);
            }
        }

        return null;
    }

    public static function pathMatches(string $pattern, string $path): bool
    {
        if (!str_starts_with($pattern, '/')) {
            $pattern = self::API_PREFIX . '/' . $pattern;
        }

        $regex = strtr(preg_quote($pattern, '~'), ['\*\*' => '.*', '\*' => '[^/]*']);

        return preg_match('~^' . $regex . '$~', $path) === 1;
    }

    // ---- Switches and limits --------------------------------------------------------------------------------

    public function switch(string $name, bool $on = true): self
    {
        if (!array_key_exists($name, self::SWITCHES)) {
            throw new \InvalidArgumentException("Unknown switch {$name}.");
        }

        $this->state->switches[$name] = $on;

        return $this;
    }

    public function switchOn(string $name): bool
    {
        return (bool) ($this->state->switches[$name] ?? self::SWITCHES[$name] ?? false);
    }

    /** Sets the per-window limit and starts a new window. */
    public function rateLimit(int $quota, int $window): self
    {
        if ($quota < 1 || $window < 1) {
            throw new \InvalidArgumentException('The rate limit needs a positive quota and window.');
        }

        $this->state->rate = ['q' => $quota, 'w' => $window, 'started' => null, 'count' => 0];

        return $this;
    }

    /** Requests this account served this month (account.json `api_calls_used`, live instead of hourly). */
    public function apiCallsUsed(string $slug = self::ACCOUNT): int
    {
        return (int) ($this->state->accounts[$slug]['api_calls_used'] ?? 0);
    }

    // ---- Journal --------------------------------------------------------------------------------------------

    /** @return list<FakeCall> in order, optionally filtered by method and path glob */
    public function calls(?string $method = null, ?string $path = null): array
    {
        $calls = array_map(static fn (array $row) => FakeCall::fromArray($row), $this->state->journal);

        return array_values(array_filter($calls, static fn (FakeCall $call) => ($method === null || $call->method === strtoupper($method))
            && ($path === null || self::pathMatches($path, $call->path))));
    }

    /** Writes Fakturoid applied, including those whose answer was lost. */
    public function writes(?string $path = null): array
    {
        return array_values(array_filter($this->calls(null, $path), static fn (FakeCall $call) => $call->isWrite() && $call->applied()));
    }

    public function clearJournal(): self
    {
        $this->state->journal = [];

        return $this;
    }

    /**
     * Secret keys masked at any depth; the fake's own client secrets and issued tokens masked wherever they appear.
     *
     * @param array<array-key, mixed> $values
     */
    private function journalSafe(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $values[$key] = $value === '' || $value === null ? '' : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = $this->journalSafe($value);
            } elseif (is_string($value) && $value !== '') {
                $values[$key] = str_replace($this->knownSecrets(), self::MASK, $value);
            }
        }

        return $values;
    }

    /** @return list<string> */
    private function knownSecrets(): array
    {
        return [
            ...array_column($this->state->clients, 'secret'),
            ...array_map('strval', array_keys($this->state->tokens)),
            ...array_map('strval', array_keys($this->state->codes)),
            ...array_map('strval', array_keys($this->state->grants)),
            self::REFRESH_TOKEN,
        ];
    }

    private static function authScheme(string $header): ?string
    {
        return preg_match('~^(Bearer|Basic)\s~i', $header, $m) === 1 ? strtolower($m[1]) : null;
    }

    // ---- Clock ----------------------------------------------------------------------------------------------

    public function now(): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        if ($this->state->frozenAt !== null) {
            return (new \DateTimeImmutable($this->state->frozenAt))->setTimezone($utc);
        }

        return (new \DateTimeImmutable('now', $utc))->modify(sprintf('%+d seconds', $this->state->offset));
    }

    public function freeze(\DateTimeInterface|string $at): self
    {
        $at = is_string($at) ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : \DateTimeImmutable::createFromInterface($at);
        $this->state->frozenAt = $at->format('Y-m-d\TH:i:s.uP');

        return $this;
    }

    public function advance(int $seconds): self
    {
        if ($this->state->frozenAt !== null) {
            $this->state->frozenAt = $this->now()->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d\TH:i:s.uP');
        } else {
            $this->state->offset += $seconds;
        }

        return $this;
    }

    // ---- Records and helpers --------------------------------------------------------------------------------

    /** @return array<string, mixed> the account's state; a FakeRejection (404) for an unknown slug */
    public function account(string $slug): array
    {
        return $this->state->accounts[$slug] ?? throw new FakeRejection(FakeResponse::error(404, 'not_found', 'Unknown account.'));
    }

    /** @return list<array<string, mixed>> e.g. records('invoices') */
    public function records(string $collection, string $slug = self::ACCOUNT): array
    {
        return array_values($this->state->accounts[$slug][$collection] ?? []);
    }

    public function record(string $collection, int $id, string $slug = self::ACCOUNT): ?array
    {
        return $this->state->accounts[$slug][$collection][(string) $id] ?? null;
    }

    /** Merges fields into an account's `account.json` (plan, api_calls_limit, vat_mode, ...). */
    public function updateAccount(string $slug, array $fields): self
    {
        $this->account($slug);
        $this->state->accounts[$slug]['account'] = $fields + $this->state->accounts[$slug]['account'];

        return $this;
    }

    /** @param list<array<string, mixed>> $rows replaces the account's bank accounts */
    public function setBankAccounts(string $slug, array $rows): self
    {
        $this->account($slug);
        $this->state->accounts[$slug]['bank_accounts'] = array_values($rows);

        return $this;
    }

    /** @param list<array<string, mixed>>|null $items the account's inventory items; null: a plan without inventory */
    public function setInventory(string $slug, ?array $items): self
    {
        $this->account($slug);
        $this->state->accounts[$slug]['inventory'] = $items === null ? null : array_column($items, null, 'id');

        return $this;
    }

    /** Deletes a subject, as the merchant would in Fakturoid. */
    public function removeSubject(int $id, string $slug = self::ACCOUNT): self
    {
        $this->account($slug);
        unset($this->state->accounts[$slug]['subjects'][(string) $id]);

        return $this;
    }

    /** Sets the account's request count of the current month, as Fakturoid would report it. */
    public function setApiCallsUsed(string $slug, int $used): self
    {
        $this->account($slug);
        $this->state->accounts[$slug]['api_calls_used'] = max(0, $used);
        $this->state->accounts[$slug]['calls_month'] = $this->now()->format('Y-m');

        return $this;
    }

    /**
     * Adds or replaces an OAuth app (`$secret` null removes it): a new secret, a deleted app. `$redirectUri` is the
     * app's registered "URL for redirect"; null accepts any.
     */
    public function client(string $clientId, ?string $secret, ?string $redirectUri = null): self
    {
        if ($secret === null) {
            unset($this->state->clients[$clientId]);
        } else {
            $this->state->clients[$clientId] = ['secret' => $secret, 'redirect_uri' => $redirectUri];
        }

        return $this;
    }

    /** The owner approves the app on Fakturoid's authorize page: a code for the token endpoint, as `/oauth` would. */
    public function authorizationCode(string $redirectUri, string $clientId = self::CLIENT_ID): string
    {
        $code = $this->nextSecret('code');
        $this->state->codes[$code] = ['client_id' => $clientId, 'redirect_uri' => $redirectUri, 'expires_at' => $this->now()->getTimestamp() + self::CODE_TTL];

        return $code;
    }

    /** The owner removes the app's access in Fakturoid: every refresh grant (of `$clientId`) and its access tokens go. */
    public function revokeGrants(?string $clientId = null): self
    {
        foreach ([&$this->state->grants, &$this->state->tokens] as &$rows) {
            $rows = array_filter($rows, static fn (array $row) => $clientId !== null && $row['client_id'] !== $clientId);
        }

        return $this;
    }

    /** Issues an access token for the seeded client, as oauth/token would. */
    public function issueToken(string $clientId = self::CLIENT_ID): string
    {
        $token = $this->nextSecret('access');
        $this->state->tokens[$token] = ['client_id' => $clientId, 'expires_at' => $this->now()->getTimestamp() + self::TOKEN_TTL];

        return $token;
    }

    /** Expires every access token now, so the next API call answers 401. */
    public function expireTokens(): self
    {
        foreach (array_keys($this->state->tokens) as $token) {
            $this->state->tokens[$token]['expires_at'] = $this->now()->getTimestamp() - 1;
        }

        return $this;
    }

    /** @internal */
    public function nextId(): int
    {
        return 100000 + ++$this->state->sequence;
    }

    /** @internal deterministic, obviously fake token material */
    public function nextSecret(string $kind): string
    {
        return 'fake-' . $kind . '-' . substr(hash('sha256', $kind . '-' . ++$this->state->sequence), 0, 40);
    }

    // ---- Seed -----------------------------------------------------------------------------------------------

    public static function fixturePath(string $relative): string
    {
        return __DIR__ . '/fixtures/' . ltrim($relative, '/');
    }

    public static function seededState(): FakeState
    {
        $seed = json_decode((string) file_get_contents(self::fixturePath('seed.json')), true, 512, JSON_THROW_ON_ERROR);
        $state = new FakeState();
        $state->clients[self::CLIENT_ID] = ['secret' => self::CLIENT_SECRET, 'redirect_uri' => null];
        $state->grants[self::REFRESH_TOKEN] = ['client_id' => self::CLIENT_ID];
        $state->user = $seed['user'];
        $state->switches = self::SWITCHES;

        foreach ($seed['accounts'] as $slug => $account) {
            $state->accounts[$slug] = [
                'account' => $account['account'],
                'bank_accounts' => $account['bank_accounts'],
                'number_formats' => $account['number_formats'],
                'subject_limit' => $account['subject_limit'],
                // null: the plan has no inventory (A.21, A.24), and inventory requests answer 403.
                'inventory' => isset($account['inventory']) ? array_column($account['inventory'], null, 'id') : null,
                'subjects' => [],
                'invoices' => [],
                'numbers' => [],
                'api_calls_used' => 0,
                'calls_month' => null,
                'webhooks' => [],
                'events' => [],
            ];
        }

        return $state;
    }

    // ---- Parsing --------------------------------------------------------------------------------------------

    private static function validUserAgent(string $value): bool
    {
        return preg_match('~^[^()]+ \([^()\s]+@[^()\s]+\.[^()\s]+\)$~', trim($value)) === 1;
    }

    /** @return array<string, string> */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return $normalized;
    }

    /** JSON or a form; anything else stays the raw string. */
    private static function parseBody(array $headers, string $body): array|string
    {
        if ($body === '') {
            return [];
        }

        if (str_contains(strtolower($headers['content-type'] ?? ''), 'x-www-form-urlencoded')) {
            parse_str($body, $form);

            return $form;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : $body;
    }
}
