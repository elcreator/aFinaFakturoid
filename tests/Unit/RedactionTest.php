<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Http\Redactor;
use Elcreator\aFinaFakturoid\Http\StaticTokenProvider;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Http\Client\Factory;

const FAKTUROID_SECRET = 'client-secret-value-for-redaction-tests';
const FAKTUROID_TOKEN = 'access-token-value-for-redaction-tests';

it('keeps the token, the client secret and the Authorization header out of logs, exception messages and the fake journal', function () {
    $fake = FakeFakturoid::seeded();
    $http = fakturoidHttp($fake);
    $config = fakturoidClientConfig([], [], 'live', [FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET]);
    $c = fakturoidClient($fake, $http, $config);
    $c['client']->get('account.json');
    $token = $c['tokens']->token();
    $fake->inject(Fault::serverError(), 'GET', 'accounts/*/account.json');
    $fake->expireTokens();
    $errors = [fakturoidCatch(fn () => $c['client']->get('account.json'))];
    $errors[] = fakturoidCatch(fn () => $c['client']->post('invoices.json', ['subject_id' => 1, 'note' => FakeFakturoid::CLIENT_SECRET]));

    $haystack = json_encode([
        'logs' => $c['logger']->records,
        'errors' => array_map(fn (Throwable $e) => [get_class($e), $e->getMessage(), $e instanceof ValidationFailed ? $e->fields : null], $errors),
        'journal' => $fake->toArray()['journal'],
    ]);

    expect($haystack)->not->toContain($token)
        ->and($haystack)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($haystack)->not->toContain(base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET))
        ->and(stripos($haystack, 'authorization'))->toBeFalse();
});

it('scrubs credential values Fakturoid echoes back in an error answer', function () {
    $http = new Factory();
    $http->fake(fn () => Factory::response(json_encode([
        'error' => 'invalid_request',
        'error_description' => 'Token ' . FAKTUROID_TOKEN . ' with secret ' . FAKTUROID_SECRET . ' (' . base64_encode('id:' . FAKTUROID_SECRET) . ')',
    ]), 400, ['Content-Type' => 'application/json']));
    $config = fakturoidClientConfig([], [], 'live', ['id:' . FAKTUROID_SECRET, FAKTUROID_SECRET]);
    $c = fakturoidClient(FakeFakturoid::seeded(), $http, $config, new StaticTokenProvider(FAKTUROID_TOKEN));

    $error = fakturoidCatch(fn () => $c['client']->get('account.json'));

    expect($error->getMessage())->toContain('invalid_request')
        ->and($error->getMessage())->not->toContain(FAKTUROID_TOKEN)
        ->and($error->getMessage())->not->toContain(FAKTUROID_SECRET)
        ->and($error->getMessage())->not->toContain(base64_encode('id:' . FAKTUROID_SECRET));
});

it('masks secret keys in nested structures, URLs and headers', function () {
    $tree = Redactor::tree([
        'client_secret' => 'x1', 'nested' => ['access_token' => 'x2', 'auth_header' => 'x3', 'note' => 'contains ' . FAKTUROID_SECRET],
        'name' => 'Jana',
    ], [FAKTUROID_SECRET]);

    expect($tree)->toBe([
        'client_secret' => Redactor::MASK,
        'nested' => ['access_token' => Redactor::MASK, 'auth_header' => Redactor::MASK, 'note' => 'contains ' . Redactor::MASK],
        'name' => 'Jana',
    ])
        ->and(Redactor::url('https://app.fakturoid.cz/api/v3/x.json?access_token=abc&page=2'))->toBe('https://app.fakturoid.cz/api/v3/x.json?access_token=' . Redactor::MASK . '&page=2')
        ->and(Redactor::headers(['Authorization' => 'Bearer abc', 'Accept' => 'application/json']))->toBe(['Authorization' => Redactor::MASK, 'Accept' => 'application/json'])
        ->and(Redactor::text('Basic ' . base64_encode('id:pw')))->not->toContain(base64_encode('id:pw'))
        ->and(Redactor::text('short ab', ['ab']))->toBe('short ab');
});
