<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\PaginationLimit;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\ClientConfig;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Http\Pdf;
use Elcreator\aFinaFakturoid\Http\PdfNotReady;
use Elcreator\aFinaFakturoid\Http\RateLimitHeaders;
use Elcreator\aFinaFakturoid\Http\StaticTokenProvider;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    $this->fake = FakeFakturoid::seeded()->freeze('2026-12-08T09:00:00Z');
    $this->http = fakturoidHttp($this->fake);
    $this->make = fn (?ClientConfig $config = null, $tokens = null) => fakturoidClient($this->fake, $this->http, $config, $tokens);
    $this->c = ($this->make)();
});

/** Creates `$count` invoices on the fake's paid account. */
function fakturoidInvoices(FakeFakturoid $fake, int $count): void
{
    $subject = fakturoidSubject($fake);

    for ($i = 1; $i <= $count; $i++) {
        $fake->handle('POST', 'https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices.json', fakturoidFakeHeaders($fake), (string) json_encode(fakturoidInvoiceBody($subject, ['custom_id' => "c-{$i}"])));
    }

    $fake->clearJournal();
}

it('sends the User-Agent "app (contact)" from config on every request, the token request included', function () {
    $this->c['client']->get('/user.json');
    $this->c['client']->get('account.json');

    $agents = $this->http->recorded()->map(fn ($pair) => $pair[0]->header('User-Agent')[0] ?? null)->all();

    expect($agents)->toHaveCount(3)
        ->and(array_unique($agents))->toBe(['aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')'])
        ->and(fakturoidClientConfig([], ['http' => ['app_name' => 'MyShop']])->userAgent)->toBe('MyShop (' . FAKTUROID_TEST_CONTACT . ')');
});

it('refuses to configure a client without a valid contact email or app name, so nothing is sent', function (array $connection, array $package, string $code) {
    $error = fakturoidCatch(fn () => fakturoidClientConfig($connection, $package));

    expect($error)->toBeInstanceOf(ConfigurationError::class)
        ->and($error->errorCode)->toBe($code)
        ->and($error->remedy())->toBe('aFinaFakturoid::global.remedy_' . strtolower($code))
        ->and($this->http->recorded())->toHaveCount(0);
})->with([
    'no email' => [['contact_email' => null], [], ConfigurationError::CONTACT_EMAIL],
    'empty email' => [['contact_email' => ''], [], ConfigurationError::CONTACT_EMAIL],
    'not an email' => [['contact_email' => 'tech at example'], [], ConfigurationError::CONTACT_EMAIL],
    'header injection' => [['contact_email' => "tech@example.test\r\nX: y"], [], ConfigurationError::CONTACT_EMAIL],
    'no app name' => [[], ['http' => ['app_name' => '']], ConfigurationError::APP_NAME],
    'app name with parentheses' => [[], ['http' => ['app_name' => 'Shop (x)']], ConfigurationError::APP_NAME],
    'bad slug' => [['account_slug' => 'demo/../x'], [], ConfigurationError::ACCOUNT_SLUG],
]);

it('sends a JSON object as the body of a write, and no body when there is none', function () {
    $http = new Factory();
    $http->fake(fn () => Factory::response('{}', 200, ['Content-Type' => 'application/json']));
    $client = fakturoidClient($this->fake, $http, null, new StaticTokenProvider('fake-token-0001'))['client'];

    $client->post('invoices/1/fire.json');
    $client->post('invoices/1/fire.json', []);
    $client->post('subjects.json', ['name' => 'Jana Example']);

    expect($http->recorded()->map(fn ($pair) => $pair[0]->body())->all())->toBe(['', '', '{"name":"Jana Example"}']);
});

it('puts account paths under /accounts/{slug} and leaves /user.json without a slug', function () {
    $this->c['client']->get('/user.json');
    $this->c['client']->get('bank_accounts.json');
    $this->c['client']->get('number_formats/invoices.json');

    $noSlug = ($this->make)(fakturoidClientConfig(['account_slug' => null]))['client'];
    $users = $noSlug->get('/user.json')->data;
    $error = fakturoidCatch(fn () => $noSlug->get('account.json'));

    expect(array_column(array_map(fn ($c) => $c->toArray(), $this->fake->calls('GET')), 'path'))->toBe([
        '/api/v3/user.json', '/api/v3/accounts/demo-shop/bank_accounts.json', '/api/v3/accounts/demo-shop/number_formats/invoices.json', '/api/v3/user.json',
    ])
        ->and(array_column($users['accounts'], 'slug'))->toBe(['demo-shop', 'free-shop', 'sk-shop'])
        ->and($error)->toBeInstanceOf(ConfigurationError::class)
        ->and($error->errorCode)->toBe(ConfigurationError::ACCOUNT_SLUG)
        ->and($this->c['client']->url('invoices/7.json'))->toBe('https://app.fakturoid.cz/api/v3/accounts/demo-shop/invoices/7.json');
});

it('pages through an index by 40 until a page is short or empty', function (int $records, int $requests) {
    fakturoidInvoices($this->fake, $records);

    $all = $this->c['client']->paginate('invoices.json', ['document_type' => 'invoice']);
    $calls = $this->fake->calls('GET', 'accounts/*/invoices.json');

    expect(count($all))->toBe($records)
        ->and(count(array_unique(array_column($all, 'id'))))->toBe($records)
        ->and(count($calls))->toBe($requests)
        ->and(array_column(array_map(fn ($c) => $c->query, $calls), 'page'))->toBe(array_map('strval', range(1, $requests)))
        ->and($calls[0]->query['document_type'])->toBe('invoice');
})->with([
    'none' => [0, 1],
    'one' => [1, 1],
    'exactly one page' => [40, 2],
    'one more than a page' => [41, 2],
    'two pages and a bit' => [85, 3],
]);

it('stops paging at http.max_pages', function () {
    fakturoidInvoices($this->fake, 85);
    $client = ($this->make)(fakturoidClientConfig([], ['http' => ['max_pages' => 2]]))['client'];

    $error = fakturoidCatch(fn () => $client->paginate('invoices.json'));

    expect($error)->toBeInstanceOf(PaginationLimit::class)
        ->and(count($this->fake->calls('GET', 'accounts/*/invoices.json')))->toBe(2);
});

it('reads the X-RateLimit headers in both orders and with several policies', function () {
    expect(RateLimitHeaders::parse('default;q=400;w=60', 'default;r=398;t=55'))->toEqual(new RateLimitHeaders(400, 60, 398, 55))
        ->and(RateLimitHeaders::parse('burst;q=10;w=1, default;w=60;q=400', 'burst;r=1;t=1, default;t=5;r=7'))->toEqual(new RateLimitHeaders(400, 60, 7, 5))
        ->and(RateLimitHeaders::parse('custom;q=9;w=9', null))->toEqual(new RateLimitHeaders(9, 9, null, null))
        ->and(RateLimitHeaders::parse(null, 'default;r=x;t=1')->known())->toBeFalse();
});

it('waits for the window reset when few requests are left and the reset is near', function () {
    $this->fake->rateLimit(7, 8);

    $this->c['client']->get('bank_accounts.json'); // r=6
    $this->c['client']->get('bank_accounts.json'); // r=5: at the reserve
    $this->c['client']->get('bank_accounts.json');

    expect($this->c['sleeper']->slept)->toBe([8])
        ->and(array_column(array_map(fn ($c) => $c->toArray(), $this->fake->calls('GET')), 'status'))->toBe([200, 200, 200])
        ->and($this->c['client']->lastRateLimit()->remaining)->toBe(6);
});

it('defers with RateLimited, sending nothing, when few requests are left and the reset is far', function () {
    $this->fake->rateLimit(7, 60);
    $this->c['client']->get('bank_accounts.json');
    $this->c['client']->get('bank_accounts.json');
    $this->fake->advance(15);

    $error = fakturoidCatch(fn () => $this->c['client']->post('subjects.json', ['name' => 'Jana Example']));

    expect($error)->toBeInstanceOf(RateLimited::class)
        ->and($error->retryAfterSeconds)->toBe(45)
        ->and($error->httpStatus)->toBeNull()
        ->and($this->c['sleeper']->slept)->toBe([])
        ->and($this->fake->calls('POST', 'accounts/**'))->toBe([]);
});

it('turns a 429 into RateLimited with the reset time from the headers', function () {
    $this->fake->inject(Fault::rateLimited(42), 'GET', 'accounts/*/account.json');

    $error = fakturoidCatch(fn () => $this->c['client']->get('account.json'));

    expect($error)->toBeInstanceOf(RateLimited::class)
        ->and($error->retryAfterSeconds)->toBe(42)
        ->and($error->httpStatus)->toBe(429)
        ->and($error->retryable())->toBeTrue();
});

it('renews the token once on a 401 and repeats the request once', function () {
    $this->c['client']->get('account.json');
    $this->fake->expireTokens();

    $account = $this->c['client']->get('account.json')->data;

    expect($account['subdomain'])->toBe('demo-shop')
        ->and($this->c['tokens']->fetched)->toBe(2)
        ->and(array_column(array_map(fn ($c) => $c->toArray(), $this->fake->calls('GET')), 'status'))->toBe([200, 401, 200]);
});

it('fails with AuthFailed when the renewed token is refused too, after exactly two requests', function () {
    $tokens = new StaticTokenProvider('fake-bad-token-0001', 'fake-bad-token-0002');
    $client = ($this->make)(null, $tokens)['client'];

    $error = fakturoidCatch(fn () => $client->get('account.json'));

    expect($error)->toBeInstanceOf(AuthFailed::class)
        ->and($error->httpStatus)->toBe(401)
        ->and($tokens->invalidations)->toBe(1)
        ->and($this->fake->calls())->toHaveCount(2)
        ->and($error->getMessage())->not->toContain('fake-bad-token');
});

it('never repeats a write whose answer was lost: InDoubt, one POST applied', function () {
    $subject = $this->c['client']->post('subjects.json', ['name' => 'Jana Example'])->data['id'];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');

    $error = fakturoidCatch(fn () => $this->c['client']->post('invoices.json', fakturoidInvoiceBody($subject)));

    expect($error)->toBeInstanceOf(InDoubt::class)
        ->and($error->retryable())->toBeFalse()
        ->and($this->fake->calls('POST', 'accounts/*/invoices.json'))->toHaveCount(1)
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('tells a failure before sending from a read timeout', function () {
    $this->fake->inject(Fault::timeout(), 'POST', 'accounts/*/subjects.json');
    $notSent = fakturoidCatch(fn () => $this->c['client']->post('subjects.json', ['name' => 'Jana Example']));

    $http = new Factory();
    $http->fake(fn () => Factory::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received'));
    $read = fakturoidCatch(fn () => fakturoidClient($this->fake, $http, null, new StaticTokenProvider('fake-token-0001'))['client']->get('account.json'));

    expect($notSent)->toBeInstanceOf(Transient::class)
        ->and($notSent->kind)->toBe(Transient::NETWORK)
        ->and($notSent->sent)->toBeFalse()
        ->and($this->fake->records('subjects'))->toBe([])
        ->and($read)->toBeInstanceOf(Transient::class)
        ->and($read->kind)->toBe(Transient::TIMEOUT)
        ->and($read->sent)->toBeTrue();
});

it('treats an unreadable 2xx answer as transient for a read and in doubt for a write', function () {
    $http = new Factory();
    $http->fake(fn () => Factory::response('<html>proxy</html>', 200, ['Content-Type' => 'text/html']));
    $client = fakturoidClient($this->fake, $http, null, new StaticTokenProvider('fake-token-0001'))['client'];

    expect(fakturoidCatch(fn () => $client->get('account.json')))->toBeInstanceOf(Transient::class)
        ->and(fakturoidCatch(fn () => $client->post('subjects.json', ['name' => 'x'])))->toBeInstanceOf(InDoubt::class);
});

it('downloads a PDF after 204 answers, retrying after 2 and 4 seconds', function () {
    $invoice = $this->c['client']->post('invoices.json', fakturoidInvoiceBody($this->c['client']->post('subjects.json', ['name' => 'Jana Example'])->data['id']))->data;
    $this->fake->inject(Fault::pdfNotReady(), 'GET', '**/download.pdf', 2);

    $pdf = $this->c['client']->download("invoices/{$invoice['id']}/download.pdf");

    expect($pdf)->toBeInstanceOf(Pdf::class)
        ->and($pdf->bytes)->toStartWith('%PDF-')
        ->and($pdf->contentType)->toBe('application/pdf')
        ->and($pdf->sha256())->toBe(hash('sha256', $pdf->bytes))
        ->and($this->c['sleeper']->slept)->toBe([2, 4]);
});

it('answers NotReady after 2, 4 and 8 seconds of 204s and leaves the next try to the caller', function () {
    $invoice = $this->c['client']->post('invoices.json', fakturoidInvoiceBody($this->c['client']->post('subjects.json', ['name' => 'Jana Example'])->data['id']))->data;
    $this->fake->inject(Fault::pdfNotReady(), 'GET', '**/download.pdf', 10);

    $result = $this->c['client']->download("invoices/{$invoice['id']}/download.pdf");

    expect($result)->toBeInstanceOf(PdfNotReady::class)
        ->and($result->attempts)->toBe(4)
        ->and($this->c['sleeper']->slept)->toBe(FakturoidClient::PDF_DELAYS)
        ->and($this->fake->calls('GET', '**/download.pdf'))->toHaveCount(4);
});

it('refuses a custom base URL on live unless allowed, and takes it on test', function () {
    $live = fakturoidCatch(fn () => fakturoidClientConfig([], ['http' => ['base_url' => 'http://127.0.0.1:8098/api/v3']]));
    $allowed = fakturoidClientConfig([], ['http' => ['base_url' => 'http://127.0.0.1:8098/api/v3/', 'allow_custom_base_url' => true]]);
    $test = fakturoidClientConfig([], ['http' => ['base_url' => 'http://fake-fakturoid:8098/api/v3']], 'test');
    $notUrl = fakturoidCatch(fn () => fakturoidClientConfig([], ['http' => ['base_url' => 'ftp://x']], 'test'));

    expect($live)->toBeInstanceOf(ConfigurationError::class)
        ->and($live->errorCode)->toBe(ConfigurationError::BASE_URL)
        ->and($allowed->baseUrl)->toBe('http://127.0.0.1:8098/api/v3')
        ->and($test->baseUrl)->toBe('http://fake-fakturoid:8098/api/v3')
        ->and(fakturoidClientConfig()->baseUrl)->toBe(ClientConfig::DEFAULT_BASE_URL)
        ->and(fakturoidClientConfig([], ['http' => ['base_url' => ClientConfig::DEFAULT_BASE_URL]])->baseUrl)->toBe(ClientConfig::DEFAULT_BASE_URL)
        ->and($notUrl->errorCode)->toBe(ConfigurationError::BASE_URL);
});

it('logs method, path, status, duration and the window per request, and nothing else', function () {
    $this->c['client']->get('account.json', ['custom_id' => 'evo:default:shop:order:813']);
    $this->fake->inject(Fault::serverError(503), 'GET', 'accounts/*/account.json');
    fakturoidCatch(fn () => $this->c['client']->get('account.json'));

    $records = $this->c['logger']->records;
    $dump = json_encode($records);

    expect($records)->toHaveCount(2)
        ->and(array_column($records, 'level'))->toBe(['info', 'warning'])
        ->and(array_keys($records[0]['context']))->toBe(['method', 'path', 'status', 'duration_ms', 'rate_remaining', 'rate_reset'])
        ->and($records[0]['context'])->toMatchArray(['method' => 'GET', 'path' => '/accounts/demo-shop/account.json', 'status' => 200, 'rate_remaining' => 399, 'rate_reset' => 60])
        ->and($records[1]['context']['status'])->toBe(503)
        ->and($dump)->not->toContain('custom_id')
        ->and($dump)->not->toContain(FAKTUROID_TEST_CONTACT)
        ->and($dump)->not->toContain('fake-access')
        ->and($dump)->not->toContain('aFinaFakturoid (');
});

it('pings user.json: up on any answer, down only when Fakturoid fails or is unreachable', function () {
    expect($this->c['client']->ping())->toBeTrue();

    $this->fake->inject(Fault::rateLimited(5), 'GET', 'user.json');
    expect($this->c['client']->ping())->toBeTrue();

    $this->fake->inject(Fault::serverError(503), 'GET', 'user.json');
    expect($this->c['client']->ping())->toBeFalse();

    $this->fake->inject(Fault::timeout(), 'GET', 'user.json');
    expect($this->c['client']->ping())->toBeFalse();
});
