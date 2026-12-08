<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;

beforeEach(function () {
    $this->fake = FakeFakturoid::seeded()->freeze('2026-12-08T09:00:00Z');
    $this->base = 'https://app.fakturoid.cz/api/v3';
    $this->call = function (string $method, string $path, array $body = [], ?array $headers = null) {
        $url = str_starts_with($path, 'http') ? $path : $this->base . $path;

        return $this->fake->handle($method, $url, $headers ?? fakturoidFakeHeaders($this->fake), $body === [] ? '' : (string) json_encode($body));
    };
    $this->acct = '/accounts/' . FakeFakturoid::ACCOUNT;
});

it('runs the authorization code flow: authorize, exchange once, refresh, revoke', function () {
    $ua = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Content-Type' => 'application/json'];
    $basic = fn (string $secret) => $ua + ['Authorization' => 'Basic ' . base64_encode(FakeFakturoid::CLIENT_ID . ':' . $secret)];
    $redirect = 'https://shop.example.test/manager/oauth/callback';
    $this->fake->client(FakeFakturoid::CLIENT_ID, FakeFakturoid::CLIENT_SECRET, $redirect);

    $authorize = ($this->call)('GET', '/oauth?' . http_build_query(['client_id' => FakeFakturoid::CLIENT_ID, 'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => 'st-1']), [], $ua);
    parse_str((string) parse_url($authorize->headers['Location'], PHP_URL_QUERY), $back);
    $foreign = ($this->call)('GET', '/oauth?' . http_build_query(['client_id' => FakeFakturoid::CLIENT_ID, 'redirect_uri' => 'https://evil.example.test/cb', 'response_type' => 'code']), [], $ua);
    $exchange = fn (string $code, string $secret = FakeFakturoid::CLIENT_SECRET) => ($this->call)('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect], $basic($secret));
    $ok = $exchange($back['code']);
    $again = $exchange($back['code']);
    $wrongSecret = $exchange($this->fake->authorizationCode($redirect), 'nope');
    $expiredCode = $this->fake->authorizationCode($redirect);
    $this->fake->advance(FakeFakturoid::CODE_TTL);
    $expired = $exchange($expiredCode);
    $refresh = fn () => ($this->call)('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $ok->data()['refresh_token']], $basic(FakeFakturoid::CLIENT_SECRET));
    $refreshed = $refresh();
    $credentials = ($this->call)('POST', '/oauth/token', ['grant_type' => 'client_credentials'], $basic(FakeFakturoid::CLIENT_SECRET));
    $user = ($this->call)('GET', '/user.json', [], $ua + ['Authorization' => 'Bearer ' . $refreshed->data()['access_token']]);
    $revoked = ($this->call)('POST', '/oauth/revoke', ['token' => $ok->data()['refresh_token']], $basic(FakeFakturoid::CLIENT_SECRET));
    $afterRevoke = $refresh();
    $userAfter = ($this->call)('GET', '/user.json', [], $ua + ['Authorization' => 'Bearer ' . $refreshed->data()['access_token']]);

    expect($authorize->status)->toBe(302)
        ->and(str_starts_with($authorize->headers['Location'], $redirect . '?'))->toBeTrue()
        ->and($back['state'])->toBe('st-1')
        ->and($foreign->status)->toBe(400)
        ->and($ok->status)->toBe(200)
        ->and($ok->data())->toMatchArray(['token_type' => 'Bearer', 'expires_in' => 7200])
        ->and($ok->data())->toHaveKey('refresh_token')
        ->and([$again->status, $again->data()['error']])->toBe([400, 'invalid_grant'])
        ->and([$wrongSecret->status, $wrongSecret->data()['error']])->toBe([401, 'invalid_client'])
        ->and($expired->status)->toBe(400)
        ->and($refreshed->status)->toBe(200)
        ->and($refreshed->data())->not->toHaveKey('refresh_token')
        ->and([$credentials->status, $credentials->data()['error']])->toBe([400, 'unsupported_grant_type'])
        ->and($user->status)->toBe(200)
        ->and($revoked->status)->toBe(200)
        ->and([$afterRevoke->status, $afterRevoke->data()['error']])->toBe([400, 'invalid_grant'])
        ->and($userAfter->status)->toBe(401);
});

it('refuses the refresh grant after the owner revoked the access, or once by an injected fault', function () {
    $ua = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Content-Type' => 'application/json',
        'Authorization' => 'Basic ' . base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET)];
    $refresh = fn () => ($this->call)('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::REFRESH_TOKEN], $ua);
    $this->fake->inject(Fault::grantRevoked(), 'POST', 'oauth/token');

    $faulted = $refresh();
    $fine = $refresh();
    $this->fake->revokeGrants();
    $revoked = $refresh();

    expect([$faulted->status, $faulted->data()['error']])->toBe([400, 'invalid_grant'])
        ->and($fine->status)->toBe(200)
        ->and([$revoked->status, $revoked->data()['error']])->toBe([400, 'invalid_grant']);
});

it('refuses a request without a well-formed User-Agent with 400 (A.2)', function (?string $agent) {
    $headers = ['Authorization' => 'Bearer ' . $this->fake->issueToken()] + ($agent === null ? [] : ['User-Agent' => $agent]);

    $response = ($this->call)('GET', '/user.json', [], $headers);

    expect($response->status)->toBe(400)
        ->and($response->data()['error'])->toBe('user_agent_missing');
})->with([
    'missing' => [null],
    'no email' => ['aFinaFakturoid'],
    'not an email' => ['aFinaFakturoid (tech)'],
    'Guzzle default' => ['GuzzleHttp/7'],
]);

it('answers 401 without a valid token, and after the token expired', function () {
    $headers = fakturoidFakeHeaders($this->fake);
    $none = ($this->call)('GET', '/user.json', [], ['Authorization' => ''] + $headers);
    $ok = ($this->call)('GET', '/user.json', [], $headers);
    $this->fake->advance(FakeFakturoid::TOKEN_TTL);
    $expired = ($this->call)('GET', '/user.json', [], $headers);

    expect([$none->status, $ok->status, $expired->status])->toBe([401, 200, 401]);
});

it('lists the accounts of the credentials in user.json and serves account, bank accounts and number formats', function () {
    $user = ($this->call)('GET', '/user.json')->data();
    $account = ($this->call)('GET', $this->acct . '/account.json');
    $banks = ($this->call)('GET', $this->acct . '/bank_accounts.json')->data();
    $formats = ($this->call)('GET', $this->acct . '/number_formats/invoices.json')->data();
    $unknown = ($this->call)('GET', '/accounts/nobody/account.json');

    expect(array_column($user['accounts'], 'slug'))->toBe(['demo-shop', 'free-shop', 'sk-shop'])
        ->and($user['email'])->toEndWith('@example.test')
        ->and($account->data())->toMatchArray(['subdomain' => 'demo-shop', 'vat_mode' => 'vat_payer', 'currency' => 'CZK', 'api_calls_limit' => 3000])
        ->and($account->headers['X-RateLimit-Policy'])->toBe('default;q=400;w=60')
        ->and(array_column($banks, 'pairing'))->toBe([true, false])
        ->and($formats[0]['default'])->toBeTrue()
        ->and($unknown->status)->toBe(404);
});

it('counts the monthly requests of each account and starts again in a new month', function () {
    foreach (range(1, 3) as $i) {
        ($this->call)('GET', $this->acct . '/bank_accounts.json');
    }

    expect(($this->call)('GET', $this->acct . '/account.json')->data()['api_calls_used'])->toBe(4)
        ->and($this->fake->apiCallsUsed(FakeFakturoid::FREE_ACCOUNT))->toBe(0);

    $this->fake->freeze('2027-01-01T00:00:00Z');

    expect(($this->call)('GET', $this->acct . '/account.json')->data()['api_calls_used'])->toBe(1);
});

it('states the window in X-RateLimit headers and answers 429 once it is spent', function () {
    $this->fake->rateLimit(3, 60);

    $first = ($this->call)('GET', '/user.json');
    $this->fake->advance(10);
    ($this->call)('GET', '/user.json');
    $third = ($this->call)('GET', '/user.json');
    $fourth = ($this->call)('GET', '/user.json');
    $this->fake->advance(50);
    $reset = ($this->call)('GET', '/user.json');

    expect($first->headers['X-RateLimit'])->toBe('default;r=2;t=60')
        ->and($first->headers['X-RateLimit-Policy'])->toBe('default;q=3;w=60')
        ->and($third->headers['X-RateLimit'])->toBe('default;r=0;t=50')
        ->and($fourth->status)->toBe(429)
        ->and($fourth->headers['X-RateLimit'])->toBe('default;r=0;t=50')
        ->and($reset->status)->toBe(200)
        ->and($reset->headers['X-RateLimit'])->toBe('default;r=2;t=60');
});

it('finds subjects by custom_id and searches name, email and company ids but not custom_id', function () {
    fakturoidSubject($this->fake, ['custom_id' => 'evo:default:customer:15', 'registration_no' => '12345679']);
    fakturoidSubject($this->fake, ['name' => 'Other Buyer', 'email' => 'other@example.test', 'custom_id' => 'evo:default:customer:16']);

    $byCustomId = ($this->call)('GET', $this->acct . '/subjects.json?custom_id=evo:default:customer:16')->data();
    $byEmail = ($this->call)('GET', $this->acct . '/subjects/search.json?query=JANA@example')->data();
    $byIco = ($this->call)('GET', $this->acct . '/subjects/search.json?query=12345679')->data();
    $notCustom = ($this->call)('GET', $this->acct . '/subjects/search.json?query=customer:15')->data();

    expect(array_column($byCustomId, 'name'))->toBe(['Other Buyer'])
        ->and(array_column($byEmail, 'name'))->toBe(['Jana Example'])
        ->and(array_column($byIco, 'name'))->toBe(['Jana Example'])
        ->and($notCustom)->toBe([]);
});

it('refuses the sixth subject on the free plan with 403', function () {
    foreach (range(1, 5) as $i) {
        expect(fakturoidSubject($this->fake, ['name' => "Buyer {$i}"], FakeFakturoid::FREE_ACCOUNT))->toBeGreaterThan(0);
    }

    $sixth = ($this->call)('POST', '/accounts/' . FakeFakturoid::FREE_ACCOUNT . '/subjects.json', ['name' => 'Buyer 6']);
    $paid = ($this->call)('POST', $this->acct . '/subjects.json', ['name' => 'Buyer 6']);

    expect($sixth->status)->toBe(403)
        ->and($sixth->data()['error'])->toBe('subject_limit_reached')
        ->and(count($this->fake->records('subjects', FakeFakturoid::FREE_ACCOUNT)))->toBe(5)
        ->and($paid->status)->toBe(201);
});

it('serves one subject with the fields it was created with, and 404 once it is removed', function () {
    $id = fakturoidSubject($this->fake, ['name' => 'Príklad s.r.o.', 'phone' => '+421 900 000 000', 'language' => 'sk', 'local_vat_no' => '2022123400'], FakeFakturoid::SK_ACCOUNT);
    $path = '/accounts/' . FakeFakturoid::SK_ACCOUNT . "/subjects/{$id}.json";

    $found = ($this->call)('GET', $path);
    $this->fake->removeSubject($id, FakeFakturoid::SK_ACCOUNT);
    $gone = ($this->call)('GET', $path);

    expect($found->status)->toBe(200)
        ->and($found->data())->toMatchArray(['id' => $id, 'phone' => '+421 900 000 000', 'language' => 'sk', 'local_vat_no' => '2022123400', 'country' => 'SK'])
        ->and($gone->status)->toBe(404);
});

it('serves inventory items by exact SKU on Na maximum, and 403 upgrade_required on a plan without inventory', function () {
    $sk = '/accounts/' . FakeFakturoid::SK_ACCOUNT;

    $bySku = ($this->call)('GET', $sk . '/inventory_items.json?sku=FLT-100');
    $all = ($this->call)('GET', $sk . '/inventory_items.json');
    $one = ($this->call)('GET', $sk . '/inventory_items/702.json');
    $missing = ($this->call)('GET', $sk . '/inventory_items/799.json');
    $noPlan = ($this->call)('GET', $this->acct . '/inventory_items.json?sku=FLT-100');
    $this->fake->setInventory(FakeFakturoid::ACCOUNT, [['id' => 703, 'name' => 'Pump', 'sku' => 'PMP-1']]);
    $later = ($this->call)('GET', $this->acct . '/inventory_items/703.json');

    expect(array_column($bySku->data(), 'id'))->toBe([701])
        ->and($all->data())->toHaveCount(2)
        ->and($one->data()['sku'])->toBe('FLT-100-BLUE')
        ->and($missing->status)->toBe(404)
        ->and($noPlan->status)->toBe(403)
        ->and($noPlan->data()['error'])->toBe('upgrade_required')
        ->and($later->status)->toBe(200);
});

it('seeds a Slovak identified-person account', function () {
    $account = ($this->call)('GET', '/accounts/' . FakeFakturoid::SK_ACCOUNT . '/account.json')->data();

    expect($account)->toMatchArray(['country' => 'SK', 'currency' => 'EUR', 'vat_mode' => 'identified_person', 'registration_no' => '27182819', 'vat_no' => 'SK2020123402']);
});

it('numbers a document as it is created: no drafts', function () {
    $subject = fakturoidSubject($this->fake);

    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject));
    $second = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'evo:default:shop:order:814']));
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1']));
    $detail = ($this->call)('GET', $this->acct . '/invoices/' . $invoice->data()['id'] . '.json');

    expect($invoice->status)->toBe(201)
        ->and($invoice->data())->toMatchArray(['number' => '2026-0001', 'status' => 'open', 'document_type' => 'invoice', 'variable_symbol' => '20260001',
            'subtotal' => 100.0, 'total' => 121.0, 'remaining_amount' => 121.0, 'issued_on' => '2026-12-08', 'currency' => 'CZK'])
        ->and($second->data()['number'])->toBe('2026-0002')
        ->and($proforma->data()['number'])->toBe('P2026-0001')
        ->and($detail->data())->toBe($invoice->data())
        ->and(($this->call)('GET', $this->acct . '/invoices/999.json')->status)->toBe(404);
});

it('refuses invalid invoices with 422 in the errors format', function (array $override, string $field) {
    $subject = fakturoidSubject($this->fake);

    $response = ($this->call)('POST', $this->acct . '/invoices.json', array_merge(fakturoidInvoiceBody($subject), $override));

    expect($response->status)->toBe(422)
        ->and(array_keys($response->data()['errors']))->toBe([$field])
        ->and($this->fake->records('invoices'))->toBe([]);
})->with([
    'unknown subject' => [['subject_id' => 4242], 'subject_id'],
    'no lines' => [['lines' => []], 'lines'],
    'line without price' => [['lines' => [['name' => 'x']]], 'lines'],
    'unsupported type' => [['document_type' => 'credit_note'], 'document_type'],
    'correction of nothing' => [['document_type' => 'correction'], 'correction_id'],
    'foreign currency without rate' => [['currency' => 'EUR'], 'exchange_rate'],
]);

it('lists invoices by custom_id, document_type and updated_since, 40 to a page', function () {
    $subject = fakturoidSubject($this->fake);

    foreach (range(1, 45) as $i) {
        ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => "c-{$i}", 'document_type' => $i === 45 ? 'proforma' : 'invoice']));
        $this->fake->advance(60);
    }

    $page1 = ($this->call)('GET', $this->acct . '/invoices.json')->data();
    $page2 = ($this->call)('GET', $this->acct . '/invoices.json?page=2')->data();

    expect(count($page1))->toBe(40)
        ->and(count($page2))->toBe(5)
        ->and(($this->call)('GET', $this->acct . '/invoices.json?page=3')->data())->toBe([])
        ->and(array_column(($this->call)('GET', $this->acct . '/invoices.json?custom_id=c-7')->data(), 'custom_id'))->toBe(['c-7'])
        ->and(array_column(($this->call)('GET', $this->acct . '/invoices.json?document_type=proforma')->data(), 'custom_id'))->toBe(['c-45'])
        ->and(count(($this->call)('GET', $this->acct . '/invoices.json?updated_since=2026-12-08T09:40:00Z')->data()))->toBe(5);
});

it('switches the unverified behaviours: custom_id uniqueness and exchange rate auto-fill', function () {
    $subject = fakturoidSubject($this->fake);
    $twiceOff = [($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject))->status,
        ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject))->status];

    $this->fake->switch('custom_id_unique')->switch('exchange_rate_autofill');
    $duplicate = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject));
    $eur = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'eur-1', 'currency' => 'EUR']));

    expect($twiceOff)->toBe([201, 201])
        ->and($duplicate->status)->toBe(422)
        ->and($duplicate->data()['errors'])->toHaveKey('custom_id')
        ->and($eur->status)->toBe(201)
        ->and($eur->data()['exchange_rate'])->toBe('25.0')
        ->and(fn () => $this->fake->switch('gremlins'))->toThrow(InvalidArgumentException::class);
});

it('searches invoices by number, variable symbol, client name, order number and note, unless the symbol is switched off', function () {
    $subject = fakturoidSubject($this->fake);
    ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'p-1', 'document_type' => 'proforma', 'variable_symbol' => '4242']));
    ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'i-1', 'order_number' => 'ORD-77']));

    $bySymbol = array_column(($this->call)('GET', $this->acct . '/invoices/search.json?query=4242')->data(), 'custom_id');
    $byOrder = array_column(($this->call)('GET', $this->acct . '/invoices/search.json?query=ord-77')->data(), 'custom_id');
    $this->fake->switch('search_omits_variable_symbol');

    expect($bySymbol)->toBe(['p-1'])
        ->and($byOrder)->toBe(['i-1'])
        ->and(($this->call)('GET', $this->acct . '/invoices/search.json?query=4242')->data())->toBe([])
        ->and(($this->call)('GET', $this->acct . '/invoices/search.json?query=')->data())->toBe([]);
});

it('keeps a proforma\'s follow-up document and variable symbol, and switches how Fakturoid treats the symbol', function () {
    $subject = fakturoidSubject($this->fake);
    $proforma = fn (array $o) => ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, $o + ['document_type' => 'proforma', 'custom_id' => 'p-' . count($this->fake->records('invoices'))]));

    $kept = $proforma(['variable_symbol' => '123', 'proforma_followup_document' => 'tax_document'])->data();
    $default = $proforma([])->data();
    $unknown = $proforma(['proforma_followup_document' => 'receipt']);
    $loose = $proforma(['variable_symbol' => 'AB-12'])->status;
    $this->fake->switch('variable_symbol_strict');
    $strict = $proforma(['variable_symbol' => 'AB-12']);
    $this->fake->switch('variable_symbol_strict', false)->switch('variable_symbol_rewritten');
    $rewritten = $proforma(['variable_symbol' => '123'])->data();

    expect([$kept['variable_symbol'], $kept['proforma_followup_document']])->toBe(['123', 'tax_document'])
        ->and($default['proforma_followup_document'])->toBe('final_invoice_paid')
        ->and($default['variable_symbol'])->toBe(preg_replace('~[^0-9]~', '', $default['number']))
        ->and([$unknown->status, array_keys($unknown->data()['errors'])])->toBe([422, ['proforma_followup_document']])
        ->and($loose)->toBe(201)
        ->and([$strict->status, array_keys($strict->data()['errors'])])->toBe([422, ['variable_symbol']])
        ->and($rewritten['variable_symbol'])->toBe(preg_replace('~[^0-9]~', '', $rewritten['number']));
});

it('records payments, marks the invoice paid and refuses paying a paid invoice with 403', function () {
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();
    $path = $this->acct . "/invoices/{$invoice['id']}/payments.json";

    $partial = ($this->call)('POST', $path, ['amount' => 21, 'paid_on' => '2026-12-08']);
    $afterPartial = $this->fake->record('invoices', $invoice['id']);
    $rest = ($this->call)('POST', $path, []);
    $again = ($this->call)('POST', $path, ['amount' => 1]);
    $paid = $this->fake->record('invoices', $invoice['id']);

    expect($partial->status)->toBe(201)
        ->and($afterPartial)->toMatchArray(['status' => 'open', 'remaining_amount' => 100.0])
        ->and($rest->data()['amount'])->toBe(100.0)
        ->and($paid)->toMatchArray(['status' => 'paid', 'paid_on' => '2026-12-08', 'remaining_amount' => 0.0])
        ->and($paid['payments'])->toHaveCount(2)
        ->and($again->status)->toBe(403)
        ->and($again->data()['error'])->toBe('already_paid');
});

it('serves the PDF, after 204 answers while it renders', function () {
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();
    $this->fake->inject(Fault::pdfNotReady(), 'GET', '**/download.pdf', 2);
    $path = $this->acct . "/invoices/{$invoice['id']}/download.pdf";

    $statuses = array_map(fn () => ($this->call)('GET', $path)->status, range(1, 3));
    $pdf = ($this->call)('GET', $path);

    expect($statuses)->toBe([204, 204, 200])
        ->and($pdf->headers['Content-Type'])->toBe('application/pdf')
        ->and($pdf->body)->toStartWith('%PDF-')
        ->and($pdf->body)->toContain('2026-0001');
});

it('injects 429, 5xx, 402 and timeouts on matching requests only, as often as asked', function () {
    $this->fake->inject(Fault::rateLimited(42), 'GET', 'user.json');
    $this->fake->inject(Fault::serverError(503), '*', 'accounts/*/account.json', 2);
    $this->fake->inject(Fault::accountBlocked(), 'GET', 'accounts/*/bank_accounts.json');
    $this->fake->inject(Fault::timeout(), 'GET', 'accounts/*/number_formats/invoices.json');

    $limited = ($this->call)('GET', '/user.json');
    $statuses = [
        ($this->call)('GET', '/user.json')->status,
        ($this->call)('GET', $this->acct . '/account.json')->status,
        ($this->call)('GET', $this->acct . '/account.json')->status,
        ($this->call)('GET', $this->acct . '/account.json')->status,
        ($this->call)('GET', $this->acct . '/bank_accounts.json')->status,
    ];
    $timeout = ($this->call)('GET', $this->acct . '/number_formats/invoices.json');

    expect($limited->status)->toBe(429)
        ->and($limited->headers['X-RateLimit'])->toBe('default;r=0;t=42')
        ->and($statuses)->toBe([200, 503, 503, 200, 402])
        ->and($timeout->timeout?->kind)->toBe(Fault::TIMEOUT)
        ->and(array_column(array_map(fn ($c) => $c->toArray(), $this->fake->calls()), 'fault'))
            ->toBe([Fault::RATE_LIMITED, null, Fault::SERVER_ERROR, Fault::SERVER_ERROR, null, Fault::ACCOUNT_BLOCKED, Fault::TIMEOUT]);
});

it('applies a write whose answer it then loses, and duplicates a create by custom_id on request', function () {
    $subject = fakturoidSubject($this->fake);
    $this->fake->clearJournal();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $lost = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'lost-1']));

    $this->fake->inject(Fault::duplicateCustomId(), 'POST', 'accounts/*/invoices.json');
    ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['custom_id' => 'dup-1']));
    $found = ($this->call)('GET', $this->acct . '/invoices.json?custom_id=dup-1')->data();

    expect($lost->timeout?->kind)->toBe(Fault::TIMEOUT_AFTER_WRITE)
        ->and(array_column($this->fake->records('invoices'), 'custom_id'))->toBe(['lost-1', 'dup-1', 'dup-1'])
        ->and(count($found))->toBe(2)
        ->and(count($this->fake->writes('accounts/*/invoices.json')))->toBe(2);
});

it('journals method, path, masked body, status and time, and never a token or the Authorization header', function () {
    $headers = ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Content-Type' => 'application/json',
        'Authorization' => 'Basic ' . base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET)];
    $token = ($this->call)('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::REFRESH_TOKEN, 'client_secret' => FakeFakturoid::CLIENT_SECRET], $headers)->data()['access_token'];
    ($this->call)('POST', $this->acct . '/subjects.json?access_token=' . $token, ['name' => 'Jana Example', 'webhook_token' => 'wh-secret-value'],
        ['Authorization' => 'Bearer ' . $token] + $headers);

    $journal = json_encode($this->fake->toArray()['journal']);
    $calls = $this->fake->calls();

    expect($calls)->toHaveCount(2)
        ->and($calls[0]->toArray())->toMatchArray(['method' => 'POST', 'path' => '/api/v3/oauth/token', 'status' => 200, 'auth' => 'basic', 'at' => '2026-12-08T09:00:00.000+00:00'])
        ->and($calls[0]->body)->toBe(['grant_type' => 'refresh_token', 'refresh_token' => FakeFakturoid::MASK, 'client_secret' => FakeFakturoid::MASK])
        ->and($calls[1]->auth)->toBe('bearer')
        ->and($calls[1]->query['access_token'])->toBe(FakeFakturoid::MASK)
        ->and($calls[1]->body['webhook_token'])->toBe(FakeFakturoid::MASK)
        ->and($journal)->not->toContain($token)
        ->and($journal)->not->toContain(FakeFakturoid::CLIENT_SECRET)
        ->and($journal)->not->toContain(FakeFakturoid::REFRESH_TOKEN)
        ->and($journal)->not->toContain(base64_encode(FakeFakturoid::CLIENT_ID . ':' . FakeFakturoid::CLIENT_SECRET))
        ->and($journal)->not->toContain('wh-secret-value')
        ->and(stripos($journal, 'authorization'))->toBeFalse();
});

it('keeps its whole state in plain arrays, so it survives a JSON round trip', function () {
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();
    $this->fake->inject(Fault::serverError(), 'GET', '**');

    $copy = FakeFakturoid::fromArray(json_decode(json_encode($this->fake->toArray()), true));

    expect($copy->record('invoices', $invoice['id'])['number'])->toBe('2026-0001')
        ->and($copy->handle('GET', $this->base . '/user.json', fakturoidFakeHeaders($copy))->status)->toBe(500)
        ->and($copy->now()->format(DATE_ATOM))->toBe('2026-12-08T09:00:00+00:00');
});

it('lets later steps add routes to the same table', function () {
    $this->fake->route('GET', '/accounts/{slug}/events/paid.json', fn ($r) => \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, [['slug' => $r->params['slug']]]));

    $response = ($this->call)('GET', $this->acct . '/events/paid.json');

    expect($response->status)->toBe(200)
        ->and($response->data())->toBe([['slug' => 'demo-shop']])
        ->and(($this->call)('DELETE', $this->acct . '/events/paid.json')->status)->toBe(405)
        ->and(($this->call)('GET', $this->acct . '/nothing.json')->status)->toBe(404)
        ->and($this->fake->recognises('https://example.test/api/v3/user.json'))->toBeFalse();

    $this->fake->route('GET', '/accounts/{slug}/events/paid.json', fn () => \Elcreator\aFinaFakturoid\Testing\FakeResponse::json(200, []));

    expect(($this->call)('GET', $this->acct . '/events/paid.json')->data())->toBe([]);
});

// ---- FK08: tax documents, final invoices, bank pairing ----------------------------------------------------------

it('creates the tax document of one proforma payment, refuses a second one, and answers the payment as it is with the switch', function () {
    $subject = fakturoidSubject($this->fake);
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1',
        'proforma_followup_document' => 'tax_document']))->data();
    $payment = ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/payments.json", ['amount' => 21])->data();
    $path = $this->acct . "/invoices/{$proforma['id']}/payments/{$payment['id']}/create_tax_document.json";

    $created = ($this->call)('POST', $path);
    $again = ($this->call)('POST', $path);
    $this->fake->switch('tax_document_create_existing');
    $existing = ($this->call)('POST', $path);
    $document = $this->fake->record('invoices', $created->data()['tax_document_id']);

    expect($payment['tax_document_id'])->toBeNull()
        ->and($created->status)->toBe(201)
        ->and($created->data()['id'])->toBe($payment['id'])
        ->and($document)->toMatchArray(['document_type' => 'tax_document', 'total' => 21.0, 'related_id' => null])
        ->and([$again->status, array_keys($again->data()['errors'])])->toBe([422, ['document']])
        ->and([$existing->status, $existing->data()['tax_document_id']])->toBe([201, $document['id']])
        ->and(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === 'tax_document'))->toHaveCount(1);
});

it('issues a final invoice for tax documents: paid_advances, related ids, nothing left to pay, and refuses a settled or unknown tax document', function () {
    $subject = fakturoidSubject($this->fake);
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1',
        'proforma_followup_document' => 'tax_document']))->data();
    ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/payments.json", ['paid_on' => '2026-12-08']);
    $taxDocument = $this->fake->record('invoices', $proforma['id'])['payments'][0]['tax_document_id'];
    $final = fn (array $ids) => ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'final_invoice',
        'custom_id' => 'f-' . count($this->fake->records('invoices')), 'related_id' => $proforma['id'], 'tax_document_ids' => $ids]));

    $issued = $final([$taxDocument]);
    $twice = $final([$taxDocument]);
    $unknown = $final([999999]);

    expect($taxDocument)->toBeInt()
        ->and($issued->status)->toBe(201)
        ->and($issued->data())->toMatchArray(['document_type' => 'final_invoice', 'related_id' => $proforma['id'], 'remaining_amount' => 0.0, 'status' => 'paid'])
        ->and($issued->data()['paid_advances'][0])->toMatchArray(['id' => $taxDocument, 'paid_on' => '2026-12-08', 'price' => 100.0, 'vat' => 21.0])
        ->and($this->fake->record('invoices', $taxDocument)['related_id'])->toBe($issued->data()['id'])
        ->and([$twice->status, array_keys($twice->data()['errors'])])->toBe([422, ['tax_document_ids']])
        ->and($unknown->status)->toBe(422);
});

it('pairs a bank transfer by variable symbol for the exact remaining amount only, and partial amounts with the switch', function () {
    $subject = fakturoidSubject($this->fake);
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1',
        'variable_symbol' => '2026001', 'proforma_followup_document' => 'tax_document']))->data();
    $merchant = $this->fake->merchant();

    $unknown = $merchant->bankTransfer('999', 121.0);
    $partial = $merchant->bankTransfer('2026001', 21.0);
    $this->fake->switch('pairing_partial_amounts');
    $paired = $merchant->bankTransfer('2026001', 21.0);
    $over = $merchant->bankTransfer('2026001', 500.0);
    $rest = $merchant->bankTransfer('2026001', 100.0);
    $after = $this->fake->record('invoices', $proforma['id']);
    $other = $merchant->bankTransfer('3234', 10.0, null, 'free-shop');

    expect([$unknown, $partial, $over, $other])->toBe([null, null, null, null])
        ->and([$paired, $rest])->each->toBeInt()
        ->and($after['status'])->toBe('paid')
        ->and($after['payments'][0])->toMatchArray(['variable_symbol' => '2026001', 'bank_account_id' => 501, 'tax_document_id' => null])
        ->and($after['payments'][1]['tax_document_id'])->toBeInt();
});

it('lets a payment by hand issue the proforma\'s follow-up document as the API does', function () {
    $subject = fakturoidSubject($this->fake);
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1']))->data();

    $this->fake->merchant()->pay($proforma['id']);
    $paid = $this->fake->record('invoices', $proforma['id']);

    expect($paid['status'])->toBe('paid')
        ->and($this->fake->record('invoices', $paid['related_id']))->toMatchArray(['document_type' => 'invoice', 'status' => 'paid']);
});

// ---- Corrections, payments and fire events (FK09; A.18, A.22, A.23) ------------------------------------------

it('issues one correction per invoice with negative amounts, and pays it back only with a negative amount', function () {
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();
    $correctionBody = fn () => fakturoidInvoiceBody($invoice['subject_id'], ['document_type' => 'correction', 'correction_id' => $invoice['id'], 'custom_id' => 'c-' . uniqid(),
        'lines' => [['name' => 'Refund', 'quantity' => -1, 'unit_price' => 24.2, 'vat_rate' => 21]], 'vat_price_mode' => 'from_total_with_vat']);

    $correction = ($this->call)('POST', $this->acct . '/invoices.json', $correctionBody());
    $second = ($this->call)('POST', $this->acct . '/invoices.json', $correctionBody());
    $positive = ($this->call)('POST', $this->acct . "/invoices/{$correction->data()['id']}/payments.json", ['amount' => 24.2]);
    $back = ($this->call)('POST', $this->acct . "/invoices/{$correction->data()['id']}/payments.json", ['paid_on' => '2026-12-08']);
    $this->fake->switch('correction_multiple');
    $allowed = ($this->call)('POST', $this->acct . '/invoices.json', $correctionBody());

    expect($correction->status)->toBe(201)
        ->and($correction->data())->toMatchArray(['document_type' => 'correction', 'correction_id' => $invoice['id'], 'total' => -24.2, 'remaining_amount' => -24.2])
        ->and($second->status)->toBe(422)
        ->and(array_keys($second->data()['errors']))->toBe(['correction_id'])
        ->and($positive->status)->toBe(422)
        ->and(array_keys($positive->data()['errors']))->toBe(['amount'])
        ->and($back->status)->toBe(201)
        ->and($back->data()['amount'])->toBe(-24.2)
        ->and($this->fake->record('invoices', $correction->data()['id'])['status'])->toBe('paid')
        ->and($allowed->status)->toBe(201);
});

it('refuses a correction for a non-VAT payer', function () {
    $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['vat_mode' => 'non_vat_payer']);
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();

    $refused = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($invoice['subject_id'], ['document_type' => 'correction', 'correction_id' => $invoice['id'],
        'custom_id' => 'c-1']));

    expect($refused->status)->toBe(422)
        ->and(array_keys($refused->data()['errors']))->toBe(['document_type']);
});

it('deletes a payment without a tax document, and refuses one with it', function () {
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody(fakturoidSubject($this->fake)))->data();
    $payment = ($this->call)('POST', $this->acct . "/invoices/{$invoice['id']}/payments.json", ['amount' => 50])->data();
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($invoice['subject_id'], ['document_type' => 'proforma', 'custom_id' => 'p-1']))->data();
    $advance = ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/payments.json", ['amount' => 121, 'proforma_followup_document' => 'tax_document'])->data();

    $deleted = ($this->call)('DELETE', $this->acct . "/invoices/{$invoice['id']}/payments/{$payment['id']}.json");
    $unknown = ($this->call)('DELETE', $this->acct . "/invoices/{$invoice['id']}/payments/{$payment['id']}.json");
    $withTaxDocument = ($this->call)('DELETE', $this->acct . "/invoices/{$proforma['id']}/payments/{$advance['id']}.json");

    expect($deleted->status)->toBe(204)
        ->and($this->fake->record('invoices', $invoice['id'])['payments'])->toBe([])
        ->and($unknown->status)->toBe(404)
        ->and($advance['tax_document_id'])->not->toBeNull()
        ->and($withTaxDocument->status)->toBe(422);
});

it('fires cancel on a proforma and a non-payer\'s invoice, and refuses it on a VAT payer\'s invoice and on a locked document', function () {
    $subject = fakturoidSubject($this->fake);
    $invoice = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject))->data();
    $proforma = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-1']))->data();
    $locked = ($this->call)('POST', $this->acct . '/invoices.json', fakturoidInvoiceBody($subject, ['document_type' => 'proforma', 'custom_id' => 'p-2']))->data();
    ($this->call)('POST', $this->acct . "/invoices/{$locked['id']}/fire.json?event=lock");

    $vatInvoice = ($this->call)('POST', $this->acct . "/invoices/{$invoice['id']}/fire.json?event=cancel");
    $cancelled = ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/fire.json?event=cancel");
    $twice = ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/fire.json?event=cancel");
    $lockedCancel = ($this->call)('POST', $this->acct . "/invoices/{$locked['id']}/fire.json?event=cancel");
    $undo = ($this->call)('POST', $this->acct . "/invoices/{$proforma['id']}/fire.json?event=undo_cancel");
    $this->fake->updateAccount(FakeFakturoid::ACCOUNT, ['vat_mode' => 'non_vat_payer']);
    $nonPayer = ($this->call)('POST', $this->acct . "/invoices/{$invoice['id']}/fire.json?event=cancel");
    $unknownEvent = ($this->call)('POST', $this->acct . "/invoices/{$invoice['id']}/fire.json?event=delete");

    expect($vatInvoice->status)->toBe(422)
        ->and($cancelled->status)->toBe(204)
        ->and($twice->status)->toBe(422)
        ->and($lockedCancel->status)->toBe(403)
        ->and($undo->status)->toBe(204)
        ->and($this->fake->record('invoices', $proforma['id'])['status'])->not->toBe('cancelled')
        ->and($nonPayer->status)->toBe(204)
        ->and($this->fake->record('invoices', $invoice['id'])['status'])->toBe('cancelled')
        ->and($unknownEvent->status)->toBe(422);
});
