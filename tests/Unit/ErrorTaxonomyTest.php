<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaFakturoid\Exceptions\AccountBlocked;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ClientError;
use Elcreator\aFinaFakturoid\Exceptions\ConfigurationError;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\PaginationLimit;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\RateLimited;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Exceptions\ValidationFailed;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Http\StaticTokenProvider;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Http\Client\Factory;

/** The error a client gets for one canned Fakturoid answer. */
function fakturoidAnswerError(int $status, array|string $body, array $headers = [], string $method = 'GET'): FakturoidException
{
    $http = new Factory();
    $http->fake(fn () => Factory::response(is_array($body) ? json_encode($body) : $body, $status, $headers + ['Content-Type' => 'application/json']));
    $client = fakturoidClient(FakeFakturoid::seeded(), $http, null, new StaticTokenProvider('fake-token-0001'))['client'];

    return fakturoidCatch(fn () => $client->send($method, 'invoices.json', [], $method === 'GET' ? null : ['x' => 1]));
}

it('maps every row of the §20.1 table to its error class and kernel outcome', function (int $status, array|string $body, string $class, string $code, string $kind, ?string $wait) {
    $error = fakturoidAnswerError($status, $body, $status === 429 ? ['X-RateLimit' => 'default;r=0;t=17'] : []);
    $outcome = (new OutcomeMapper())->map($error);

    expect($error)->toBeInstanceOf($class)
        ->and($error->errorCode)->toBe($code)
        ->and($error->httpStatus)->toBe($status)
        ->and($outcome->kind)->toBe($kind)
        ->and($outcome->code)->toBe($wait ?? ($kind === DeliveryOutcome::PERMANENT ? strtolower($code) : ''))
        ->and($outcome->waits)->toBe($wait !== null)
        ->and($outcome->error)->toStartWith($code . ': ');

    if ($kind === DeliveryOutcome::PERMANENT) {
        expect($outcome->remedy)->toStartWith('aFinaFakturoid::global.remedy_')
            ->and(Lang::has($outcome->remedy))->toBeTrue();
    }
})->with([
    '400 User-Agent or filter' => [400, ['error' => 'bad_request', 'error_description' => 'User-Agent is missing'], ClientError::class, 'HTTP_400', DeliveryOutcome::PERMANENT, null],
    '401 (after renewal)' => [401, ['error' => 'invalid_token'], AuthFailed::class, 'ACCESS_REFUSED', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '402 account blocked' => [402, ['error' => 'account_blocked'], AccountBlocked::class, 'ACCOUNT_BLOCKED', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '403 upgrade required' => [403, ['error' => 'upgrade_required', 'error_description' => 'Plan'], PolicyRefused::class, 'PLAN_UPGRADE_REQUIRED', DeliveryOutcome::PERMANENT, null],
    '403 document locked' => [403, ['error' => 'document_locked'], PolicyRefused::class, 'DOCUMENT_LOCKED', DeliveryOutcome::PERMANENT, null],
    '403 already paid' => [403, ['error' => 'already_paid'], PolicyRefused::class, 'ALREADY_PAID', DeliveryOutcome::PERMANENT, null],
    '403 subject limit' => [403, ['error' => 'subject_limit_reached'], PolicyRefused::class, 'PLAN_SUBJECT_LIMIT', DeliveryOutcome::PERMANENT, null],
    '403 no bank account' => [403, ['error' => 'bank_account_missing'], PolicyRefused::class, 'BANK_ACCOUNT_MISSING', DeliveryOutcome::PERMANENT, null],
    '403 unknown, errors format' => [403, ['errors' => ['base' => ['Not allowed']]], PolicyRefused::class, 'POLICY_REFUSED', DeliveryOutcome::PERMANENT, null],
    '404 missing' => [404, ['error' => 'not_found'], NotFound::class, 'NOT_FOUND', DeliveryOutcome::PERMANENT, null],
    '415 media type' => [415, '', ClientError::class, 'HTTP_415', DeliveryOutcome::PERMANENT, null],
    '422 validation' => [422, ['errors' => ['lines' => ["can't be blank"], 'due' => ['must be a number']]], ValidationFailed::class, 'VALIDATION_LINES', DeliveryOutcome::PERMANENT, null],
    '429 rate' => [429, ['error' => 'too_many_requests'], RateLimited::class, 'RATE_LIMITED', DeliveryOutcome::RETRY, DeliveryOutcome::DEFERRED],
    '503 maintenance' => [503, '<html>maintenance</html>', Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '500 server' => [500, ['error' => 'internal_error'], Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '502 gateway' => [502, '', Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '409 unknown is transient' => [409, ['error' => 'conflict'], Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '418 unknown without body' => [418, '', Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
]);

it('keeps the fields and messages of a 422 and the policy and description of a 403', function () {
    $validation = fakturoidAnswerError(422, ['errors' => ['lines[0].unit_price' => ['is not a number'], 'subject_id' => ["can't be blank"]]], [], 'POST');
    $policy = fakturoidAnswerError(403, ['error' => 'upgrade_required', 'error_description' => 'Feature needs Na maximum'], [], 'POST');

    expect($validation->fields)->toBe(['lines[0].unit_price' => ['is not a number'], 'subject_id' => ["can't be blank"]])
        ->and($validation->errorCode)->toBe('VALIDATION_LINES_0_UNIT_PRICE')
        ->and(fakturoidAnswerError(422, ['errors' => ['taxable_fulfillment_due' => ['x']]])->errorCode)->toBe('VALIDATION_TAXABLE_FULFILLMENT')
        ->and($validation->getMessage())->toContain('subject_id: can\'t be blank')
        ->and($policy->policy)->toBe('upgrade_required')
        ->and($policy->getMessage())->toContain('upgrade_required (Feature needs Na maximum)');
});

it('reads the reset of a 429 from X-RateLimit, else the window, else a minute', function () {
    expect(fakturoidAnswerError(429, '', ['X-RateLimit' => 'default;r=0;t=17'])->retryAfterSeconds)->toBe(17)
        ->and(fakturoidAnswerError(429, '', ['X-RateLimit-Policy' => 'default;q=400;w=60'])->retryAfterSeconds)->toBe(60)
        ->and(fakturoidAnswerError(429, '')->retryAfterSeconds)->toBe(60);
});

it('takes the reset of a 429 from that answer, not from the headers of an earlier one', function () {
    $http = new Factory();
    $http->fakeSequence()
        ->push('{}', 200, ['Content-Type' => 'application/json', 'X-RateLimit-Policy' => 'default;q=400;w=60', 'X-RateLimit' => 'default;r=390;t=7'])
        ->push('{"error":"too_many_requests"}', 429, ['Content-Type' => 'application/json']);
    $client = fakturoidClient(FakeFakturoid::seeded(), $http, null, new StaticTokenProvider('fake-token-0001'))['client'];
    $client->get('account.json');

    $error = fakturoidCatch(fn () => $client->get('account.json'));

    expect($error)->toBeInstanceOf(RateLimited::class)
        ->and($error->retryAfterSeconds)->toBe(60);
});

it('maps a 5xx on a write to Transient, as the card says, and marks it as sent', function () {
    $error = fakturoidAnswerError(500, '', [], 'POST');

    expect($error)->toBeInstanceOf(Transient::class)
        ->and($error->sent)->toBeTrue()
        ->and($error->kind)->toBe(Transient::SERVER);
});

it('maps the remaining errors: in doubt and transport failures retry, configuration and paging are permanent', function () {
    $mapper = new OutcomeMapper();

    $inDoubt = $mapper->map(new InDoubt('lost'));
    $network = $mapper->map(new Transient(Transient::NETWORK, 'x', null, false));
    $config = $mapper->map(new ConfigurationError(ConfigurationError::CONTACT_EMAIL, 'x'));
    $paging = $mapper->map(new PaginationLimit('x'));
    $foreign = $mapper->map(new RuntimeException('boom token=abcdefabcdefabcdefabcdefabcdefabcdef'));

    expect([$inDoubt->kind, $inDoubt->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and($inDoubt->error)->toStartWith('IN_DOUBT: ')
        ->and([$network->kind, $network->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and([$config->kind, $config->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaFakturoid::global.remedy_config_contact_email'])
        ->and([$paging->kind, $paging->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaFakturoid::global.remedy_pagination_limit'])
        ->and($foreign->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($foreign->error)->not->toContain('abcdefabcdef');
});

it('parks a delivery waiting for a connection, and fails refused orders and unqueued reviews permanently with a remedy', function () {
    $mapper = new OutcomeMapper();

    $waiting = $mapper->map(new \Elcreator\aFinaFakturoid\Exceptions\WaitingFor('ROUTING_NO_CONNECTION', 'x', [['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '42']]));
    $refused = $mapper->map(new \Elcreator\aFinaFakturoid\Exceptions\OrderRefused('ROUTING_AMBIGUOUS', 'x'));
    $review = $mapper->map(new \Elcreator\aFinaFakturoid\Exceptions\ReviewRequired('PLAN_SUBJECT_LIMIT', 'x', 'order:shop:1'));

    expect([$waiting->kind, $waiting->code, $waiting->wakeOn[0]->key(), $waiting->remedy])
        ->toBe([DeliveryOutcome::PARKED, 'ROUTING_NO_CONNECTION', 'shop/order/42', 'aFinaFakturoid::global.remedy_routing_no_connection'])
        ->and(Lang::has($waiting->remedy))->toBeTrue()
        ->and([$refused->kind, $refused->code, $refused->remedy])->toBe([DeliveryOutcome::PERMANENT, 'routing_ambiguous', 'aFinaFakturoid::global.remedy_routing_ambiguous'])
        ->and([$review->kind, $review->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaFakturoid::global.remedy_plan_subject_limit']);
});

it('waits for the reset of a rate limit and keeps waits at one second or more', function () {
    $outcome = (new OutcomeMapper())->map(new RateLimited(0, 'x'));

    expect($outcome->retryAfterSeconds)->toBe(1)
        ->and((new OutcomeMapper())->map(new RateLimited(45, 'x'))->retryAfterSeconds)->toBe(45);
});

it('treats a transient failure as an outage only when the user.json probe fails too', function () {
    $mapper = new OutcomeMapper();
    $outage = new Transient(Transient::MAINTENANCE, 'down', 503);
    $probed = 0;
    $up = function () use (&$probed) {
        $probed++;

        return true;
    };

    $plain = $mapper->map($outage);
    $alive = $mapper->map($outage, $up);
    $down = $mapper->map($outage, fn () => false);
    $throwing = $mapper->map($outage, fn () => throw new RuntimeException('no network'));
    $notOutage = $mapper->map(new Transient(Transient::UNKNOWN, 'odd', 409), fn () => false);

    expect([$plain->kind, $plain->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and([$alive->kind, $alive->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and($probed)->toBe(1)
        ->and([$down->kind, $down->waits, $down->code])->toBe([DeliveryOutcome::RETRY, true, DeliveryOutcome::INACTIVE])
        ->and($down->error)->toStartWith('SERVICE_UNAVAILABLE: ')
        ->and($throwing->code)->toBe(DeliveryOutcome::INACTIVE)
        ->and([$notOutage->kind, $notOutage->waits])->toBe([DeliveryOutcome::RETRY, false]);
});

it('probes with the client: a failing user.json makes an outage of a failing write', function () {
    $fake = FakeFakturoid::seeded();
    $c = fakturoidClient($fake);
    $fake->inject(Fault::serverError(503), 'POST', 'accounts/**');
    $fake->inject(Fault::serverError(503), 'GET', 'user.json');

    $error = fakturoidCatch(fn () => $c['client']->post('subjects.json', ['name' => 'Jana Example']));
    $outcome = (new OutcomeMapper())->map($error, $c['client']->ping(...));

    expect($error)->toBeInstanceOf(Transient::class)
        ->and($outcome->code)->toBe(DeliveryOutcome::INACTIVE)
        ->and($fake->calls('GET', 'user.json'))->toHaveCount(1);
});

it('has an English message for every error code the client raises, and only English', function () {
    $codes = ['HTTP_400', 'HTTP_415', 'ACCESS_REFUSED', 'ACCOUNT_BLOCKED', 'QUOTA_EXHAUSTED', 'RATE_LIMITED', 'NOT_FOUND', 'TRANSIENT', 'IN_DOUBT',
        'SERVICE_UNAVAILABLE', 'PAGINATION_LIMIT', 'POLICY_REFUSED', ...array_values(\Elcreator\aFinaFakturoid\Http\ErrorMap::POLICIES),
        ConfigurationError::CONTACT_EMAIL, ConfigurationError::APP_NAME, ConfigurationError::BASE_URL, ConfigurationError::ACCOUNT_SLUG];
    $missing = array_values(array_filter($codes, static fn (string $c) => !Lang::has('error_' . strtolower($c))));

    expect($missing)->toBe([])
        ->and(Lang::has('error_validation'))->toBeTrue()
        ->and(array_map('basename', glob(fakturoidPath('lang') . '/*', GLOB_ONLYDIR)))->toBe(['en'])
        ->and(Lang::get('account_blocked_unknown_key'))->toBe('aFinaFakturoid::global.account_blocked_unknown_key')
        ->and(Lang::get('error_account_blocked'))->toStartWith('The Fakturoid account is blocked')
        ->and((new AccountBlocked('x'))->messageKey())->toBe('aFinaFakturoid::global.error_account_blocked');
});

it('has an English message and remedy for every code of issuing invoices and payments', function () {
    $codes = ['ORDER_SOURCE_MISSING', 'ORDER_NOT_FOUND', 'ORDER_DELETED', 'ORDER_CANCELLED', 'ORDER_ENVIRONMENT_MISMATCH', 'MINIMISATION_POLICY_MISSING',
        'PAYMENT_ALLOCATION_UNKNOWN', 'CURRENCY_MISMATCH', 'IN_DOUBT_AMBIGUOUS', 'ALREADY_PAID', 'PROFORMA_OPEN', 'PDF_NOT_READY',
        'DOCUMENT_CHANGED_AFTER_ISSUE', 'AWAITING_FULL_PAYMENT', 'AWAITING_INVOICE', 'ROUTE_PIN_CONFLICT', 'AWAITING_PDF',
        'PROFORMA_ORDER_CHANGED', 'LEGAL_DOCUMENT_MISSING', 'AWAITING_REVIEW', 'VS_CHECK_UNAVAILABLE', 'PROFORMA_AMBIGUOUS',
        'AWAITING_PAYMENT_OUTCOME', 'CANCEL_PAYMENT_UNSETTLED', 'CANCEL_UNCONFIRMED', 'EMAIL_UNCONFIRMED'];
    $constants = [
        ...(new ReflectionClass(\Elcreator\aFinaFakturoid\Exceptions\OrderRefused::class))->getConstants(),
        ...(new ReflectionClass(\Elcreator\aFinaFakturoid\Exceptions\ReviewRequired::class))->getConstants(),
        ...(new ReflectionClass(\Elcreator\aFinaFakturoid\Exceptions\WaitingFor::class))->getConstants(),
    ];
    $missing = array_values(array_filter($codes, static fn (string $c) => !Lang::has('error_' . strtolower($c)) || !Lang::has('remedy_' . strtolower($c))));

    expect($missing)->toBe([])
        ->and(array_diff($codes, array_values($constants)))->toBe([]);
});
