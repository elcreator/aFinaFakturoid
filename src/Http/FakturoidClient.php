<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\PaginationLimit;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Sleeper;
use Elcreator\aFinaFakturoid\Support\SystemSleeper;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The Fakturoid API v3 transport of one connection.
 *
 * - Paths: `invoices.json` is account-relative (`/accounts/{slug}/invoices.json`); a leading slash (`/user.json`)
 *   is relative to the base URL.
 * - Every request carries the User-Agent and the bearer token; on a 401 the token is invalidated once and the
 *   request sent once more, a second 401 is reported to the token provider and is AuthFailed.
 * - The window limit is read from each answer. When few requests are left, the next request first waits for the
 *   reset (up to 10 s) or is refused with RateLimited; a successful answer is never turned into an error.
 * - No other retries: a write whose answer was lost is InDoubt and never sent again here.
 * - An optional RequestGuard (the connection's throttle, monthly quota and status) is asked before each request and
 *   told about each answer.
 * - One log line per request: method, path, status, duration and the window's r/t. Nothing else (no query, body,
 *   token or User-Agent).
 */
final class FakturoidClient
{
    public const PAGE_SIZE = 40;

    /** Seconds between PDF attempts while Fakturoid renders (A.29). */
    public const PDF_DELAYS = [2, 4, 8];

    private readonly Clock $clock;

    private readonly Sleeper $sleeper;

    private readonly LoggerInterface $logger;

    private readonly ErrorMap $errors;

    private ?RateLimitHeaders $lastRate = null;

    private ?\DateTimeImmutable $lastRateAt = null;

    public function __construct(
        private readonly ClientConfig $config,
        private readonly TokenProvider $tokens,
        private readonly Factory $http,
        ?LoggerInterface $logger = null,
        ?Clock $clock = null,
        ?Sleeper $sleeper = null,
        private readonly ?RequestGuard $guard = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? new Clock();
        $this->sleeper = $sleeper ?? new SystemSleeper();
        $this->errors = new ErrorMap();
    }

    public function config(): ClientConfig
    {
        return $this->config;
    }

    /** The limit stated by the last answer, if any. */
    public function lastRateLimit(): ?RateLimitHeaders
    {
        return $this->lastRate;
    }

    /** @param array<string, scalar|null> $query */
    public function get(string $path, array $query = []): FakturoidResponse
    {
        return $this->send('GET', $path, $query);
    }

    /** @param array<string, mixed>|null $body JSON object; null or [] sends no body */
    public function post(string $path, ?array $body = null, array $query = []): FakturoidResponse
    {
        return $this->send('POST', $path, $query, $body === [] ? null : $body);
    }

    /** @param array<string, mixed>|null $body JSON object; null or [] sends no body */
    public function patch(string $path, ?array $body = null, array $query = []): FakturoidResponse
    {
        return $this->send('PATCH', $path, $query, $body === [] ? null : $body);
    }

    public function delete(string $path, array $query = []): FakturoidResponse
    {
        return $this->send('DELETE', $path, $query);
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $json
     * @throws FakturoidException
     */
    public function send(string $method, string $path, array $query = [], ?array $json = null): FakturoidResponse
    {
        $method = strtoupper($method);
        [$response, $duration] = $this->exchange($method, $path, $query, $json, 'application/json');
        $body = $response->body();
        $data = $body === '' ? [] : json_decode($body, true);

        if (!is_array($data)) {
            throw $method === 'GET'
                ? new Transient(Transient::INVALID_RESPONSE, "Fakturoid answered HTTP {$response->status()} with a body that is not JSON.", $response->status())
                : new InDoubt("Fakturoid accepted the write with HTTP {$response->status()} but the answer is not readable JSON.", $response->status());
        }

        return new FakturoidResponse($response->status(), $data, $this->lastRate ?? new RateLimitHeaders(), $duration);
    }

    /**
     * Every record of an index endpoint: pages 1…n until a page is empty or shorter than 40 (A.8).
     *
     * @param array<string, scalar|null> $query
     * @return list<array<string, mixed>>
     * @throws FakturoidException PaginationLimit beyond `http.max_pages`
     */
    public function paginate(string $path, array $query = []): array
    {
        $records = [];

        for ($page = 1; ; $page++) {
            if ($page > $this->config->maxPages) {
                throw new PaginationLimit("The list has more than {$this->config->maxPages} pages.");
            }

            $data = $this->get($path, ['page' => $page] + $query)->data;

            if (!array_is_list($data)) {
                throw new Transient(Transient::INVALID_RESPONSE, 'Fakturoid answered a list request with something other than a list.', 200);
            }

            array_push($records, ...$data);

            if (count($data) < self::PAGE_SIZE) {
                return $records;
            }
        }
    }

    /**
     * A document PDF. Fakturoid answers 204 while it renders (A.29): the client tries again after 2, 4 and 8
     * seconds, then leaves the next try to the caller.
     */
    public function download(string $path): Pdf|PdfNotReady
    {
        $attempts = 0;

        foreach ([0, ...self::PDF_DELAYS] as $delay) {
            if ($delay > 0) {
                $this->sleeper->sleep($delay);
            }

            $attempts++;
            [$response] = $this->exchange('GET', $path, [], null, 'application/pdf');

            if ($response->status() === 204) {
                continue;
            }

            if ($response->body() === '') {
                throw new Transient(Transient::INVALID_RESPONSE, "Fakturoid answered HTTP {$response->status()} without a PDF.", $response->status());
            }

            return new Pdf($response->body(), (string) ($response->header('Content-Type') ?: 'application/pdf'));
        }

        return new PdfNotReady($attempts);
    }

    /** A cheap read (`GET /user.json`): false only when Fakturoid does not answer at all or fails. */
    public function ping(): bool
    {
        try {
            $this->get('/user.json');
        } catch (Transient) {
            return false;
        } catch (FakturoidException) {
            // Any other answer (401, 429, ...) proves the service is up.
        }

        return true;
    }

    /** The absolute URL of a path (see the class comment). */
    public function url(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $this->config->baseUrl . $path;
        }

        if ($this->config->accountSlug === null) {
            throw new ConfigurationError(ConfigurationError::ACCOUNT_SLUG, 'The connection has no Fakturoid account slug.');
        }

        return $this->config->baseUrl . '/accounts/' . rawurlencode($this->config->accountSlug) . '/' . $path;
    }

    /**
     * Sends one request (with the single 401 renewal) and answers the 2xx response with its duration in ms.
     *
     * @return array{0: Response, 1: int}
     */
    private function exchange(string $method, string $path, array $query, ?array $json, string $accept): array
    {
        $started = hrtime(true);
        $status = null;
        $logPath = $this->logPath($path);

        try {
            $url = $this->url($path);
            $this->gate();
            $this->guard?->before($method, $logPath);
            $token = $this->tokens->token();
            $response = $this->answer($method, $url, $logPath, $query, $json, $accept, $token);

            if ($response->status() === 401) {
                $this->tokens->invalidate();
                $token = $this->tokens->token();
                $response = $this->answer($method, $url, $logPath, $query, $json, $accept, $token);

                if ($response->status() === 401) {
                    $status = 401;
                    $this->tokens->refused($token);

                    throw $this->refused($logPath, new AuthFailed('Fakturoid refused the credentials again after a renewal (HTTP 401).', 401, [...$this->config->secrets, $token]));
                }
            }

            $status = $response->status();
            // Only this answer's headers count for its error: an earlier reset may be stale.
            $rate = $this->remember($response);

            if ($status < 200 || $status >= 300) {
                throw $this->refused($logPath, $this->errors->failure($status, $response->body(), $rate, [...$this->config->secrets, $token]));
            }

            $duration = self::elapsedMs($started);
            $this->log('info', $method, $logPath, $status, $duration);

            return [$response, $duration];
        } catch (FakturoidException $e) {
            $this->log('warning', $method, $logPath, $e->httpStatus ?? $status, self::elapsedMs($started));

            throw $e;
        }
    }

    /** Sends once and tells the guard that Fakturoid answered. */
    private function answer(string $method, string $url, string $logPath, array $query, ?array $json, string $accept, string $token): Response
    {
        $response = $this->transmit($method, $url, $query, $json, $accept, $token);
        $this->guard?->answered($logPath, $response->status());

        return $response;
    }

    /** Hands an error Fakturoid answered with to the guard, then back to be thrown. */
    private function refused(string $logPath, FakturoidException $error): FakturoidException
    {
        $this->guard?->failed($logPath, $error);

        return $error;
    }

    /** Waits for the window reset when the last answer left `reserve` requests or fewer. */
    private function gate(): void
    {
        $rate = $this->lastRate;

        if ($rate === null || !$rate->known() || $rate->remaining > $this->config->reserve) {
            return;
        }

        $elapsed = $this->clock->now()->getTimestamp() - ($this->lastRateAt?->getTimestamp() ?? 0);
        $wait = max(0, $rate->reset - $elapsed);

        if ($wait > ClientConfig::MAX_WAIT_SECONDS) {
            throw new RateLimited($wait, "Only {$rate->remaining} Fakturoid requests are left until the window resets in {$wait} s.", null);
        }

        if ($wait > 0) {
            $this->sleeper->sleep($wait);
        }

        $this->lastRate = null;
    }

    private function remember(Response $response): RateLimitHeaders
    {
        $rate = RateLimitHeaders::parse($response->header('X-RateLimit-Policy') ?: null, $response->header('X-RateLimit') ?: null);

        if ($rate->known() || $rate->quota !== null) {
            $this->lastRate = $rate;
            $this->lastRateAt = $this->clock->now();
        }

        return $rate;
    }

    private function transmit(string $method, string $url, array $query, ?array $json, string $accept, string $token): Response
    {
        try {
            return $this->http
                ->withHeaders(['User-Agent' => $this->config->userAgent, 'Accept' => $accept])
                ->withToken($token)
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->withoutRedirecting()
                ->send($method, $url, array_filter([
                    'query' => $query === [] ? null : $query,
                    'json' => $json,
                ], static fn ($v) => $v !== null));
        } catch (ConnectionException|TransferException $e) {
            throw $this->transportFailure($method, $e->getMessage());
        }
    }

    /**
     * Only a failure that provably happened before the request left (DNS, refused connection, TLS handshake,
     * connect timeout) is "not sent". Anything else on a write is in doubt. The transport message is not kept: it
     * can echo the URL.
     */
    private function transportFailure(string $method, string $message): FakturoidException
    {
        $curl = preg_match('~cURL error (\d+)~', $message, $m) === 1 ? (int) $m[1] : null;
        $connectTimeout = preg_match('~connection time(d )?out after|resolving timed out after~i', $message) === 1;
        $beforeSend = $curl !== null
            ? in_array($curl, [6, 7, 35, 51, 58, 60, 77, 83], true) || ($curl === 28 && $connectTimeout)
            : $connectTimeout || preg_match('~could not resolve|failed to connect|connection refused~i', $message) === 1;
        $timeout = $curl !== null ? $curl === 28 : preg_match('~timed out|timeout~i', $message) === 1;
        $suffix = $curl !== null ? " (cURL error {$curl})" : '';

        if ($beforeSend) {
            return new Transient(Transient::NETWORK, "Fakturoid could not be reached; nothing was sent{$suffix}.", null, false);
        }

        if ($method !== 'GET') {
            return new InDoubt(($timeout
                ? 'Fakturoid did not answer the write in time; it may have been applied'
                : 'The connection to Fakturoid broke during the write; it may have been applied') . "{$suffix}.");
        }

        return new Transient($timeout ? Transient::TIMEOUT : Transient::NETWORK, ($timeout ? 'Fakturoid did not answer in time' : 'The connection to Fakturoid broke') . "{$suffix}.");
    }

    private function log(string $level, string $method, string $path, ?int $status, int $duration): void
    {
        $this->logger->log($level, 'afinafakturoid.http', [
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'duration_ms' => $duration,
            'rate_remaining' => $this->lastRate?->remaining,
            'rate_reset' => $this->lastRate?->reset,
        ]);
    }

    /** The request path below the base URL, without the query string. */
    private function logPath(string $path): string
    {
        $path = (string) parse_url($path, PHP_URL_PATH);

        return str_starts_with($path, '/') ? $path : '/accounts/' . ($this->config->accountSlug ?? '-') . '/' . $path;
    }

    private static function elapsedMs(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
