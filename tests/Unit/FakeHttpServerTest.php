<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Testing\FakeRefreshTokens;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\FakeHttpServer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    $this->stateFile = FAKTUROID_TEST_ROOT . '/fake-fakturoid-' . bin2hex(random_bytes(4)) . '.json';
    $this->server = fn () => new FakeHttpServer($this->stateFile);
});

/**
 * The basic scenario through one transport: token, user, subject, invoice, lookup, payment, PDF.
 *
 * @param callable(string $method, string $path, array $headers, string $body): \Elcreator\aFinaFakturoid\Testing\FakeResponse $send
 * @return list<array{0: int, 1: string}> status and body of every answer
 */
function fakturoidScenario(callable $send): array
{
    $ua = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Content-Type' => 'application/json'];
    $answers = [];
    $call = function (string $method, string $path, array $body = [], array $headers = []) use ($send, $ua, &$answers) {
        $response = $send($method, '/api/v3' . $path, $headers + $ua, $body === [] ? '' : (string) json_encode($body));
        $answers[] = [$response->status, $response->body];

        return $response->data();
    };

    $token = $call('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::REFRESH_TOKEN], ['Authorization' => 'Basic ' . base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET)])['access_token'];
    $auth = ['Authorization' => 'Bearer ' . $token];
    $call('GET', '/user.json', [], $auth);
    $subject = $call('POST', '/accounts/demo-shop/subjects.json', ['name' => 'Jana Example', 'custom_id' => 'evo:default:customer:15'], $auth)['id'];
    $invoice = $call('POST', '/accounts/demo-shop/invoices.json', fakturoidInvoiceBody($subject), $auth)['id'];
    $call('GET', '/accounts/demo-shop/invoices.json?custom_id=evo:default:shop:order:813', [], $auth);
    $call('POST', "/accounts/demo-shop/invoices/{$invoice}/payments.json", ['paid_on' => '2026-12-08'], $auth);
    $call('POST', "/accounts/demo-shop/invoices/{$invoice}/payments.json", ['amount' => 1], $auth);
    $call('GET', "/accounts/demo-shop/invoices/{$invoice}/download.pdf", [], $auth);
    $call('GET', '/accounts/demo-shop/account.json', [], $auth);

    return $answers;
}

it('answers the basic scenario the same in-process and over its HTTP mode', function () {
    $fake = FakeFakturoid::seeded()->freeze('2026-12-08T09:00:00Z');
    $server = ($this->server)();
    $server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T09:00:00Z']));

    $inProcess = fakturoidScenario(fn ($m, $p, $h, $b) => $fake->handle($m, 'https://app.fakturoid.cz' . $p, $h, $b));
    $overHttp = fakturoidScenario(fn ($m, $p, $h, $b) => ($this->server)()->respond($m, $p, $h, $b, 'fake-fakturoid.test:8098'));

    expect(array_column($inProcess, 0))->toBe([200, 200, 201, 201, 200, 201, 403, 200, 200])
        ->and($overHttp)->toBe($inProcess);
});

it('keeps state in its file, drives faults, clock, rate, switches and the journal through /__fake, and does not journal them', function () {
    $server = ($this->server)();
    $json = fn ($response) => json_decode($response->body, true);
    $token = fn () => $json($server->respond('POST', '/api/v3/oauth/token', ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')',
        'Authorization' => 'Basic ' . base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET), 'Content-Type' => 'application/json'],
        (string) json_encode(['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::REFRESH_TOKEN])))['access_token'];
    $clock = $json($server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T10:00:00Z', 'advance' => 30])));
    $headers = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Authorization' => 'Bearer ' . $token()];

    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'server_error', 'status' => 503, 'method' => 'GET', 'path' => 'user.json']));
    $server->respond('POST', '/__fake/rate', [], json_encode(['q' => 10, 'w' => 30]));
    $server->respond('POST', '/__fake/switches', [], json_encode(['custom_id_unique' => true]));
    $down = ($this->server)()->respond('GET', '/api/v3/user.json', $headers, '');
    $up = ($this->server)()->respond('GET', '/api/v3/user.json', $headers, '');
    $journal = $json($server->respond('GET', '/__fake/journal', [], ''))['calls'];
    $state = json_decode((string) file_get_contents($this->stateFile), true);

    expect($clock['now'])->toBe('2026-12-08T10:00:30+00:00')
        ->and([$down->status, $up->status])->toBe([503, 200])
        ->and($up->headers['X-RateLimit-Policy'])->toBe('default;q=10;w=30')
        ->and($state['switches']['custom_id_unique'])->toBeTrue()
        ->and(array_column($journal, 'path'))->toBe(['/api/v3/oauth/token', '/api/v3/user.json', '/api/v3/user.json']);

    $server->respond('DELETE', '/__fake/journal', [], '');
    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'account_blocked', 'times' => 5]));
    $server->respond('DELETE', '/__fake/faults', [], '');

    expect($json($server->respond('GET', '/__fake/journal', [], ''))['calls'])->toBe([])
        ->and($server->respond('GET', '/api/v3/user.json', $headers, '')->status)->toBe(200)
        ->and($server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'gremlins']))->status)->toBe(400)
        ->and($server->respond('POST', '/__fake/switches', [], json_encode(['gremlins' => true]))->status)->toBe(400)
        ->and($server->respond('GET', '/__fake/nothing', [], '')->status)->toBe(404)
        ->and($server->respond('POST', '/__fake/reset', [], '')->status)->toBe(200)
        ->and(json_decode((string) file_get_contents($this->stateFile), true)['tokens'])->toBe([])
        ->and($json($server->respond('GET', '/__fake/health', [], '')))->toBe(['ok' => true]);
});

it('answers 500 instead of success when it cannot save its state', function () {
    $headers = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')'];
    // A directory where the state file should be: the write fails.
    $dir = fakturoidTempDir('state-dir');
    $unwritable = (new FakeHttpServer($dir))->respond('POST', '/__fake/reset', [], '');

    // Bytes that are not UTF-8 in the journaled query: the state cannot be encoded.
    $server = ($this->server)();
    $server->respond('POST', '/__fake/reset', [], '');
    $saved = (string) file_get_contents($this->stateFile);
    $unencodable = $server->respond('GET', '/api/v3/user.json?q=%FF', $headers, '');

    expect($unwritable->status)->toBe(500)
        ->and($unwritable->data()['error'])->toBe('internal_error')
        ->and($unencodable->status)->toBe(500)
        ->and((string) file_get_contents($this->stateFile))->toBe($saved);
});

it('serves the client over real HTTP from php -S, including a write whose answer is lost', function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $base = "http://127.0.0.1:{$port}";
    $log = FAKTUROID_TEST_ROOT . "/fake-fakturoid-{$port}.log";

    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", fakturoidPath('src/Testing/fake-fakturoid-router.php')],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        getenv() + ['FAKTUROID_FAKE_STATE' => $this->stateFile],
    );

    try {
        $http = new Factory();
        $ready = false;

        for ($i = 0; $i < 100 && !$ready; $i++) {
            try {
                $ready = $http->timeout(1)->get("{$base}/__fake/health")->json('ok') === true;
            } catch (ConnectionException) {
                usleep(100_000);
            }
        }

        expect($ready)->toBeTrue();

        $config = fakturoidClientConfig([], ['http' => ['base_url' => "{$base}/api/v3", 'timeout' => 1, 'connect_timeout' => 1]], 'test');
        $client = new FakturoidClient($config, new FakeRefreshTokens($http, $config->userAgent, $config->baseUrl), $http, null, new Clock(), fakturoidSleeper());

        $account = $client->get('account.json')->data;
        $subject = $client->post('subjects.json', ['name' => 'Jana Example'])->data['id'];
        $invoice = $client->post('invoices.json', fakturoidInvoiceBody($subject))->data;
        $listed = $client->paginate('invoices.json', ['custom_id' => 'evo:default:shop:order:813']);

        $http->post("{$base}/__fake/faults", ['kind' => 'timeout_after_write', 'delay' => 2.5, 'method' => 'POST', 'path' => 'accounts/*/invoices.json']);
        $lost = fakturoidCatch(fn () => $client->post('invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'lost-1'])));
        $records = $http->get("{$base}/__fake/records", ['collection' => 'invoices'])->json('records');

        expect($account['subdomain'])->toBe('demo-shop')
            ->and($invoice['number'])->toEndWith('-0001')
            ->and(array_column($listed, 'id'))->toBe([$invoice['id']])
            ->and($client->lastRateLimit()?->quota)->toBe(400)
            ->and($lost)->toBeInstanceOf(InDoubt::class)
            ->and(array_column($records, 'custom_id'))->toBe(['evo:default:shop:order:813', 'lost-1']);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});
