<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/**
 * HTTP mode of the fake, for the demo stack and black-box tests:
 *
 *     FAKTUROID_FAKE_STATE=/tmp/fake-fakturoid.json php -S 0.0.0.0:8098 src/Testing/fake-fakturoid-router.php
 *
 * and `http.base_url = http://<host>:8098/api/v3` on a test connection. `php -S` runs every request as a fresh
 * script, so the state lives in a JSON file and each request holds an exclusive lock while it reads, handles and
 * writes it. Any host is served.
 *
 * `/__fake/...` drives the fake (journal, faults, clock, rate limit, switches, reset) and is not journaled. Local
 * and demo use only: it has no authentication. Over HTTP both timeout faults look like a lost answer (the stub
 * sleeps past the client's timeout), since a refused connection cannot be simulated from inside the server.
 */
final class FakeHttpServer
{
    public function __construct(private readonly string $stateFile)
    {
    }

    public static function fromEnvironment(): self
    {
        $state = (string) getenv('FAKTUROID_FAKE_STATE');

        return new self($state !== '' ? $state : sys_get_temp_dir() . '/afinafakturoid-fake.json');
    }

    /** Serves the current `php -S` request. */
    public function serve(): void
    {
        $headers = function_exists('getallheaders') ? (array) getallheaders() : [];
        $response = $this->respond(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            $headers,
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        );

        if ($response->timeout !== null) {
            // Outlive the client's timeout; the state is already saved and unlocked.
            usleep((int) ($response->timeout->delaySeconds * 1_000_000));
        }

        http_response_code($response->status > 0 ? $response->status : 504);

        foreach ($response->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        echo $response->status > 0 ? $response->body : '{"error":"timeout","error_description":"Injected by FakeFakturoid."}';
    }

    /** @param array<string, string> $headers */
    public function respond(string $method, string $uri, array $headers, string $body, string $host = 'localhost'): FakeResponse
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);

        return $this->locked(function (FakeFakturoid $fake) use ($method, $uri, $headers, $body, $host, $path): FakeResponse {
            if (str_starts_with($path, '/__fake/')) {
                return $this->control($fake, strtoupper($method), substr($path, strlen('/__fake/')), $uri, $body);
            }

            return $fake->handle($method, 'http://' . $host . $uri, $headers, $body);
        });
    }

    private function control(FakeFakturoid $fake, string $method, string $action, string $uri, string $body): FakeResponse
    {
        $input = json_decode($body, true);
        $input = is_array($input) ? $input : [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        try {
            switch (true) {
                case $method === 'GET' && $action === 'health':
                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'GET' && $action === 'journal':
                    return FakeResponse::json(200, ['calls' => array_map(static fn (FakeCall $c) => $c->toArray(), $fake->calls())]);
                case $method === 'DELETE' && $action === 'journal':
                    $fake->clearJournal();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'reset':
                    $fake->resetTo(FakeFakturoid::seededState());

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'faults':
                    $fake->inject(Fault::fromArray($input), (string) ($input['method'] ?? '*'), (string) ($input['path'] ?? '**'), (int) ($input['times'] ?? 1));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'DELETE' && $action === 'faults':
                    $fake->clearFaults();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'clock':
                    if (isset($input['freeze'])) {
                        $fake->freeze((string) $input['freeze']);
                    }

                    $fake->advance((int) ($input['advance'] ?? 0));

                    return FakeResponse::json(200, ['ok' => true, 'now' => $fake->now()->format(DATE_ATOM)]);
                case $method === 'POST' && $action === 'rate':
                    $fake->rateLimit((int) ($input['q'] ?? 400), (int) ($input['w'] ?? 60));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'switches':
                    foreach ($input as $name => $on) {
                        $fake->switch((string) $name, (bool) $on);
                    }

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'expire-tokens':
                    $fake->expireTokens();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'GET' && $action === 'records':
                    return FakeResponse::json(200, ['records' => $fake->records((string) ($query['collection'] ?? 'invoices'), (string) ($query['account'] ?? FakeFakturoid::ACCOUNT))]);
                case $method === 'GET' && $action === 'webhooks/deliveries':
                    return FakeResponse::json(200, ['deliveries' => array_map(static fn (array $d) => ['headers' => array_diff_key($d['headers'], ['Authorization' => 1])] + $d,
                        $fake->webhooks()->deliveries())]);
                case $method === 'POST' && $action === 'webhooks/flush':
                    return FakeResponse::json(200, ['sent' => $fake->webhooks()->flush(FakeWebhooks::streamSender())]);
                case $method === 'POST' && $action === 'merchant':
                    return FakeResponse::json(200, ['ok' => true, 'result' => self::merchant($fake, $input)]);
            }
        } catch (\InvalidArgumentException $e) {
            return FakeResponse::json(400, ['ok' => false, 'error' => $e->getMessage()]);
        }

        return FakeResponse::json(404, ['ok' => false, 'error' => 'unknown control action']);
    }

    /** `{action, invoice_id, account?, amount?, paid_on?, payment_id?, fields?}`: one FakeMerchant action. */
    private static function merchant(FakeFakturoid $fake, array $input): mixed
    {
        $merchant = $fake->merchant();
        $id = (int) ($input['invoice_id'] ?? 0);
        $slug = (string) ($input['account'] ?? FakeFakturoid::ACCOUNT);

        return match ((string) ($input['action'] ?? '')) {
            'pay' => $merchant->pay($id, isset($input['amount']) ? (float) $input['amount'] : null, isset($input['paid_on']) ? (string) $input['paid_on'] : null, $slug),
            'bank_transfer' => $merchant->bankTransfer((string) ($input['variable_symbol'] ?? ''), (float) ($input['amount'] ?? 0), isset($input['paid_on']) ? (string) $input['paid_on'] : null, $slug),
            'remove_payment' => $merchant->removePayment($id, (int) ($input['payment_id'] ?? 0), $slug),
            'send' => $merchant->send($id, $slug),
            'cancel' => $merchant->cancel($id, $slug),
            'undo_cancel' => $merchant->undoCancel($id, $slug),
            'uncollectible' => $merchant->markUncollectible($id, $slug),
            'edit' => $merchant->edit($id, (array) ($input['fields'] ?? []), $slug),
            'remove' => $merchant->remove($id, $slug),
            default => throw new \InvalidArgumentException('Unknown merchant action.'),
        };
    }

    /** @param callable(FakeFakturoid): FakeResponse $work */
    private function locked(callable $work): FakeResponse
    {
        $lock = fopen($this->stateFile . '.lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX)) {
            return FakeResponse::error(500, 'internal_error', 'FakeFakturoid cannot lock its state file.');
        }

        try {
            $raw = is_file($this->stateFile) ? (string) file_get_contents($this->stateFile) : '';
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $fake = (is_array($data) ? FakeFakturoid::fromArray($data) : FakeFakturoid::seeded())->serveAnyHost();

            $response = $work($fake);
            $encoded = json_encode($fake->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            // A scoped handler, not @: the test harness and php -S would still surface the warning.
            set_error_handler(static fn (): bool => true);

            try {
                $saved = $encoded !== false && file_put_contents($this->stateFile, $encoded) !== false;
            } finally {
                restore_error_handler();
            }

            if (!$saved) {
                return FakeResponse::error(500, 'internal_error', 'FakeFakturoid cannot save its state.');
            }

            return $response;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
