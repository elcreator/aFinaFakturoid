<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectMatch;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;

/*
 * Invented ids with valid checksums: CZ buyer IČO 45678901 (DIČ CZ45678901); SK buyer IČO 31415920,
 * DIČ 2022123400, IČ DPH SK2022123400.
 */

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], string $slug = FakeFakturoid::ACCOUNT): void {
        $this->s = fakturoidServices($this->fake, $package);
        $this->connection = $this->s['repo']->find('fakturoid', $slug, 'live') ?? fakturoidConnection($this->s, ['account_slug' => $slug]);
        $this->client = $this->s['clients']->forConnection($this->connection);
        $this->resolver = new SubjectResolver(new ExternalReferenceRepository(), new DatabaseOperationRunner(), new FakturoidMappings(new MappingRepository(), $this->s['settings']), $this->s['settings'], $this->s['quota']->clock());
        $this->slug = $slug;
    };
    ($this->setUp)();
    $this->resolve = fn (array $order = []) => $this->resolver->resolve($this->connection, fakturoidOrder($order), $this->client);
    $this->subject = fn (array $body) => fakturoidSubject($this->fake, $body, $this->slug);
    $this->created = fn () => array_values(array_filter($this->fake->records('subjects', $this->slug), fn (array $s) => str_starts_with((string) $s['custom_id'], 'evo:')));
    $this->company = fn (array $o = []) => fakturoidCustomer($o + ['company' => 'Example Trade s.r.o.', 'companyId' => '45678901', 'taxId' => 'CZ45678901', 'vatId' => 'CZ45678901', 'email' => 'buy@example.test']);
});

it('creates the subject of a new private buyer, links it, and uses the link next time without asking Fakturoid', function () {
    $first = ($this->resolve)();
    $calls = count($this->fake->calls());
    $second = ($this->resolve)(['localId' => '1002']);
    $subject = $this->fake->record('subjects', $first->subjectId);

    expect($first->via)->toBe(SubjectMatch::CREATED)
        ->and($first->customId)->toBe('evo:default:shop:customer:42')
        ->and($subject)->toMatchArray(['custom_id' => 'evo:default:shop:customer:42', 'type' => 'customer', 'name' => 'Jana Example', 'email' => 'jana@example.test',
            'street' => 'Ukázková 1', 'city' => 'Praha', 'zip' => '11000', 'country' => 'CZ', 'registration_no' => null, 'vat_no' => null, 'setting_update_from_ares' => 'inherit'])
        ->and($second->subjectId)->toBe($first->subjectId)
        ->and($second->via)->toBe(SubjectMatch::REFERENCE)
        ->and($this->fake->calls())->toHaveCount($calls);
});

it('keeps the same customer id of two order sources apart: own custom_id, own create, own contact', function () {
    $shop = ($this->resolve)(['customerId' => '42']);
    $other = ($this->resolve)(['customerId' => '42', 'source' => 'b2b', 'customer' => fakturoidCustomer(['name' => 'Petr Other', 'email' => 'petr@example.test'])]);
    $keys = \Illuminate\Support\Facades\DB::table('afina_operations')->where('scope', SubjectResolver::SCOPE)->pluck('idempotency_key')->all();

    expect($shop->customId)->toBe('evo:default:shop:customer:42')
        ->and($other->customId)->toBe('evo:default:b2b:customer:42')
        ->and($other->via)->toBe(SubjectMatch::CREATED)
        ->and($other->subjectId)->not->toBe($shop->subjectId)
        ->and(array_unique($keys))->toHaveCount(2)
        ->and(($this->created)())->toHaveCount(2);
});

it('adopts one subject by custom_id and sends a review for several', function () {
    $id = ($this->subject)(['custom_id' => 'evo:default:shop:customer:42', 'name' => 'Jana Example']);
    $adopted = ($this->resolve)();
    ($this->subject)(['custom_id' => 'evo:default:shop:customer:77']);
    ($this->subject)(['custom_id' => 'evo:default:shop:customer:77']);
    $error = fakturoidCatch(fn () => ($this->resolve)(['customerId' => '77']));

    expect($adopted->subjectId)->toBe($id)
        ->and($adopted->via)->toBe(SubjectMatch::CUSTOM_ID)
        ->and($this->fake->writes('accounts/*/subjects.json'))->toHaveCount(3)
        ->and($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->errorCode)->toBe('SUBJECT_AMBIGUOUS')
        ->and($error->subjectKey)->toBe('order:shop:1001')
        ->and($error->details['found_by'])->toBe('custom_id')
        ->and($error->details['subject_ids'])->toHaveCount(2);
});

it('finds a company by its IČO, exactly, across pages of partial matches', function () {
    foreach (range(1, 41) as $i) {
        ($this->subject)(['name' => "Partial {$i}", 'registration_no' => '45678901' . $i]);
    }
    $id = ($this->subject)(['name' => 'Example Trade s.r.o.', 'registration_no' => '456 789 01', 'vat_no' => 'CZ45678901']);

    $match = ($this->resolve)(['customer' => ($this->company)()]);

    expect($match->subjectId)->toBe($id)
        ->and($match->via)->toBe(SubjectMatch::REGISTRATION_NO)
        ->and($this->fake->calls('GET', 'accounts/*/subjects/search.json'))->toHaveCount(2);
});

it('sends a review when two subjects carry the IČO', function () {
    ($this->subject)(['name' => 'Example Trade', 'registration_no' => '45678901']);
    ($this->subject)(['name' => 'Example Trade (old)', 'registration_no' => '45678901']);

    $error = fakturoidCatch(fn () => ($this->resolve)(['customer' => ($this->company)()]));

    expect($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->errorCode)->toBe('SUBJECT_AMBIGUOUS')
        ->and($error->details['found_by'])->toBe('registration_no');
});

it('creates a company with an IČO that has no hit, even when another subject has its email', function () {
    $other = ($this->subject)(['name' => 'Other Company a.s.', 'email' => 'buy@example.test', 'registration_no' => '12345679']);

    $match = ($this->resolve)(['customer' => ($this->company)()]);
    $subject = $this->fake->record('subjects', $match->subjectId);

    expect($match->via)->toBe(SubjectMatch::CREATED)
        ->and($match->subjectId)->not->toBe($other)
        ->and($subject)->toMatchArray(['name' => 'Example Trade s.r.o.', 'full_name' => 'Jana Example', 'registration_no' => '45678901', 'vat_no' => 'CZ45678901', 'local_vat_no' => null]);
});

it('finds a private buyer by email, case-insensitive and exact, and sends a review for two', function () {
    ($this->subject)(['name' => 'Someone Else', 'email' => 'xjana@example.test']);
    $id = ($this->subject)(['name' => 'Jana E.', 'email' => 'JANA@example.test']);
    $found = ($this->resolve)();
    ($this->subject)(['name' => 'Petr', 'email' => 'petr@example.test']);
    ($this->subject)(['name' => 'Petr Example', 'email' => 'Petr@Example.test']);
    $error = fakturoidCatch(fn () => ($this->resolve)(['customerId' => '43', 'customer' => fakturoidCustomer(['name' => 'Petr', 'email' => 'petr@example.test'])]));

    expect($found->subjectId)->toBe($id)
        ->and($found->via)->toBe(SubjectMatch::EMAIL)
        ->and($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->details['found_by'])->toBe('email')
        ->and($error->getMessage())->not->toContain('petr@example.test');
});

it('sends a review when the adopted subject has other company ids, naming the fields but not the values', function () {
    ($this->subject)(['custom_id' => 'evo:default:shop:customer:42', 'name' => 'Example Trade', 'registration_no' => '12345679', 'vat_no' => 'CZ45678901']);

    $error = fakturoidCatch(fn () => ($this->resolve)(['customer' => ($this->company)()]));

    expect($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->errorCode)->toBe('SUBJECT_ID_MISMATCH')
        ->and($error->details)->toBe(['subject_id' => $error->details['subject_id'], 'found_by' => 'custom_id', 'fields' => ['registration_no']])
        ->and($error->getMessage())->not->toContain('12345679')
        ->and((new ExternalReferenceRepository())->find(new ReferenceQuery('fakturoid', 'subject', 'customer', '42', $this->connection->id(), 'live', 'shop')))->toBeNull();
});

it('keeps a guest by a hash of the guest token, which never reaches Fakturoid', function () {
    $match = ($this->resolve)(['customerId' => null, 'guestIdentity' => 'guest_0123456789abcdef0123456789abcdef']);
    $expected = substr(hash('sha256', 'guest_0123456789abcdef0123456789abcdef'), 0, 16);

    expect($match->customId)->toBe("evo:default:shop:guest:{$expected}")
        ->and(json_encode($this->fake->toArray()['journal']))->not->toContain('guest_0123456789abcdef');
});

it('refuses an order without a buyer identity, or without any name or email', function () {
    $noIdentity = fakturoidCatch(fn () => ($this->resolve)(['customerId' => null]));
    $noName = fakturoidCatch(fn () => ($this->resolve)(['customer' => fakturoidCustomer(['name' => null, 'email' => null]), 'billing' => null]));

    expect($noIdentity)->toBeInstanceOf(OrderRefused::class)
        ->and($noIdentity->errorCode)->toBe('SUBJECT_IDENTITY_MISSING')
        ->and($noName->errorCode)->toBe('SUBJECT_DATA_MISSING')
        ->and(($this->created)())->toBe([]);
});

it('maps a free-text billing country with subjects.country_map, and refuses one it does not know', function () {
    ($this->setUp)(['subjects' => ['country_map' => ['Slovensko' => 'sk']]]);

    $mapped = $this->resolver->payload($this->connection, fakturoidOrder(['billing' => fakturoidAddress(['country' => null, 'countryText' => ' slovensko '])]), 'cid');
    $unknown = fakturoidCatch(fn () => $this->resolver->payload($this->connection, fakturoidOrder(['billing' => fakturoidAddress(['country' => null, 'countryText' => 'Atlantis'])]), 'cid'));

    expect($mapped['country'])->toBe('SK')
        ->and($unknown)->toBeInstanceOf(OrderRefused::class)
        ->and($unknown->errorCode)->toBe('COUNTRY_UNKNOWN');
});

it('sends the language of the order through the fakturoid.language mapping', function () {
    fakturoidMapping($this->connection, 'fakturoid.language', 'en', ['language' => 'en']);

    expect($this->resolver->payload($this->connection, fakturoidOrder(['lang' => 'EN']), 'cid')['language'])->toBe('en')
        ->and($this->resolver->payload($this->connection, fakturoidOrder(['lang' => 'de']), 'cid'))->not->toHaveKey('language');
});

it('uses the catch-all subject for private buyers in catch_all mode, and the normal path for companies', function () {
    ($this->setUp)(['subjects' => ['mode' => 'catch_all', 'catch_all_subject_id' => 100777]]);
    $person = ($this->resolve)();
    $company = ($this->resolve)(['customerId' => '50', 'customer' => ($this->company)()]);
    ($this->setUp)(['subjects' => ['mode' => 'catch_all']]);
    $missing = fakturoidCatch(fn () => ($this->resolve)());

    expect($person->subjectId)->toBe(100777)
        ->and($person->via)->toBe(SubjectMatch::CATCH_ALL)
        ->and($company->via)->toBe(SubjectMatch::CREATED)
        ->and($missing->errorCode)->toBe('CONFIG_CATCH_ALL_SUBJECT');
});

it('treats an order whose company is only on the billing address as a company in catch_all mode', function () {
    ($this->setUp)(['subjects' => ['mode' => 'catch_all', 'catch_all_subject_id' => 100777]]);

    $match = ($this->resolve)(['billing' => fakturoidAddress(['company' => 'Billing Trade s.r.o.'])]);
    $subject = $this->fake->record('subjects', $match->subjectId, $this->slug);

    expect($match->via)->toBe(SubjectMatch::CREATED)
        ->and($subject['name'] ?? null)->toBe('Billing Trade s.r.o.')
        ->and($subject['full_name'] ?? null)->toBe('Jana Example');
});

it('bounds a long custom_id once, the same value for create, lookup and recovery, and keeps long ids apart', function () {
    ($this->setUp)(['site' => str_repeat('s', 250)]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/subjects.json');

    $lost = fakturoidCatch(fn () => ($this->resolve)());
    $adopted = ($this->resolve)();
    $other = ($this->resolve)(['customerId' => '43', 'customer' => fakturoidCustomer(['name' => 'Petr Other', 'email' => 'petr@example.test'])]);
    $stored = array_column(($this->created)(), 'custom_id');

    expect($lost)->toBeInstanceOf(InDoubt::class)
        ->and($adopted->via)->toBe(SubjectMatch::CUSTOM_ID)
        ->and(strlen($adopted->customId))->toBeLessThanOrEqual(255)
        ->and($adopted->customId)->toStartWith('evo:sss')
        ->and($other->via)->toBe(SubjectMatch::CREATED)
        ->and($other->customId)->not->toBe($adopted->customId)
        ->and($stored)->toBe([$adopted->customId, $other->customId]);
});

it('keeps a custom_id of 255 characters or less as it is', function () {
    ($this->setUp)(['site' => str_repeat('s', 255 - strlen('evo::shop:customer:42'))]);

    expect(($this->resolve)()->customId)->toBe('evo:' . str_repeat('s', 234) . ':shop:customer:42');
});

it('cuts a long multibyte custom_id on a character boundary', function () {
    ($this->setUp)(['site' => str_repeat('š', 200)]);

    $customId = ($this->resolve)()->customId;

    expect(strlen($customId))->toBeLessThanOrEqual(255)
        ->and(mb_check_encoding($customId, 'UTF-8'))->toBeTrue()
        ->and($customId)->toMatch('~:[0-9a-f]{64}$~');
});

it('builds a stale-reference review for FK05 when Fakturoid lost a linked subject', function () {
    $match = ($this->resolve)();
    $this->fake->removeSubject($match->subjectId);

    $review = $this->resolver->staleReference(fakturoidOrder(), $match->subjectId);

    expect($review->errorCode)->toBe('SUBJECT_REFERENCE_STALE')
        ->and($review->details)->toBe(['subject_id' => $match->subjectId])
        ->and($review->remedy())->toBe('aFinaFakturoid::global.remedy_subject_reference_stale');
});

// ---- Slovak buyers and accounts ------------------------------------------------------------------------------

it('lays out the Slovak IČO, DIČ and IČ DPH as registration_no, local_vat_no and vat_no', function () {
    ($this->setUp)([], FakeFakturoid::SK_ACCOUNT);
    $customer = fakturoidCustomer(['company' => 'Príklad s.r.o.', 'companyId' => '31415920', 'taxId' => '2022123400', 'vatId' => 'sk2022123400', 'email' => 'nakup@example.test']);

    $match = ($this->resolve)(['currency' => 'EUR', 'customer' => $customer, 'billing' => fakturoidAddress(['country' => 'SK', 'city' => 'Košice', 'postcode' => '04001'])]);

    expect($this->fake->record('subjects', $match->subjectId, FakeFakturoid::SK_ACCOUNT))
        ->toMatchArray(['registration_no' => '31415920', 'local_vat_no' => '2022123400', 'vat_no' => 'SK2022123400', 'country' => 'SK']);
});

it('never derives one Slovak id from another', function (array $ids, array $expected) {
    ($this->setUp)([], FakeFakturoid::SK_ACCOUNT);
    $order = fakturoidOrder(['customer' => fakturoidCustomer(['company' => 'Príklad s.r.o.'] + $ids), 'billing' => fakturoidAddress(['country' => 'SK'])]);

    $payload = $this->resolver->payload($this->connection, $order, 'cid');

    expect(array_intersect_key($payload, array_flip(['registration_no', 'vat_no', 'local_vat_no'])))->toBe($expected);
})->with([
    'IČ DPH only' => [['vatId' => 'SK2022123400'], ['vat_no' => 'SK2022123400']],
    'DIČ only' => [['taxId' => '2022123400'], ['local_vat_no' => '2022123400']],
    'IČO only' => [['companyId' => '31415920'], ['registration_no' => '31415920']],
    'an IČ DPH given as tax id' => [['taxId' => 'SK2022123400'], ['vat_no' => 'SK2022123400']],
]);

it('takes the Slovak layout from the VAT id prefix, else the account country, when the order has no billing country', function () {
    ($this->setUp)([], FakeFakturoid::SK_ACCOUNT);
    $byAccount = $this->resolver->payload($this->connection, fakturoidOrder(['customer' => fakturoidCustomer(['company' => 'Príklad s.r.o.', 'taxId' => '2022123400']), 'billing' => null]), 'cid');
    ($this->setUp)();
    $byPrefix = $this->resolver->payload($this->connection, fakturoidOrder(['customer' => fakturoidCustomer(['vatId' => 'SK2022123400', 'taxId' => '2022123400']), 'billing' => null]), 'cid');
    $czech = $this->resolver->payload($this->connection, fakturoidOrder(['customer' => fakturoidCustomer(['companyId' => '45678901'])]), 'cid');

    expect($byAccount)->toMatchArray(['local_vat_no' => '2022123400'])->not->toHaveKey('vat_no')
        ->and($byPrefix)->toMatchArray(['vat_no' => 'SK2022123400', 'local_vat_no' => '2022123400'])
        ->and($czech)->toMatchArray(['registration_no' => '45678901'])->not->toHaveKey('vat_no');
});

it('sends a review when a Slovak subject found by IČO has another DIČ', function () {
    ($this->setUp)([], FakeFakturoid::SK_ACCOUNT);
    ($this->subject)(['name' => 'Príklad s.r.o.', 'registration_no' => '31415920', 'local_vat_no' => '2030111105']);

    $error = fakturoidCatch(fn () => ($this->resolve)(['customer' => fakturoidCustomer(['company' => 'Príklad s.r.o.', 'companyId' => '31415920', 'taxId' => '2022123400']), 'billing' => fakturoidAddress(['country' => 'SK'])]));

    expect($error->errorCode)->toBe('SUBJECT_ID_MISMATCH')->and($error->details['fields'])->toBe(['local_vat_no']);
});

// ---- subject.create through the OperationRunner --------------------------------------------------------------

it('adopts the subject a lost answer created, without a second one', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/subjects.json');

    $lost = fakturoidCatch(fn () => ($this->resolve)());
    $match = ($this->resolve)();

    expect($lost)->toBeInstanceOf(InDoubt::class)
        ->and($match->via)->toBe(SubjectMatch::CUSTOM_ID)
        ->and(($this->created)())->toHaveCount(1);
});

it('sends nothing again while a failed create may still be in flight, then creates once it is proven absent', function () {
    $this->fake->inject(Fault::serverError(500), 'POST', 'accounts/*/subjects.json');

    $first = fakturoidCatch(fn () => ($this->resolve)());
    $early = fakturoidCatch(fn () => ($this->resolve)());
    fakturoidTravel($this->fake, 200);
    $late = ($this->resolve)();

    expect($first)->toBeInstanceOf(InDoubt::class)
        ->and($early)->toBeInstanceOf(InDoubt::class)
        ->and($this->fake->calls('POST', 'accounts/*/subjects.json'))->toHaveCount(2)
        ->and($late->via)->toBe(SubjectMatch::CREATED)
        ->and(($this->created)())->toHaveCount(1);
});

it('turns the free plan subject limit into one review, counts a repeat, and creates with the same key after an upgrade', function () {
    ($this->setUp)([], FakeFakturoid::FREE_ACCOUNT);
    foreach (range(1, 5) as $i) {
        ($this->subject)(['name' => "Existing {$i}", 'email' => "c{$i}@example.test"]);
    }
    $queue = new ReviewQueue();

    $error = fakturoidCatch(fn () => ($this->resolve)());
    $queue->settle($error, $this->connection);
    $queue->settle(fakturoidCatch(fn () => ($this->resolve)()), $this->connection);
    $state = $this->fake->toArray();
    $state['accounts']['free-shop']['subject_limit'] = null;
    $this->fake->resetTo(\Elcreator\aFinaFakturoid\Testing\FakeState::fromArray($state));
    $created = ($this->resolve)();

    expect($error)->toBeInstanceOf(ReviewRequired::class)
        ->and($error->errorCode)->toBe('PLAN_SUBJECT_LIMIT')
        ->and($error->details)->toBe(['plan' => 'zdarma'])
        ->and($error->remedy())->toBe('aFinaFakturoid::global.remedy_plan_subject_limit')
        ->and($queue->findOpen($this->connection->id(), 'PLAN_SUBJECT_LIMIT', 'order:shop:1001')->count)->toBe(2)
        ->and($queue->open())->toHaveCount(1)
        ->and($created->via)->toBe(SubjectMatch::CREATED)
        ->and(\Illuminate\Support\Facades\DB::table('afina_operations')->where('scope', SubjectResolver::SCOPE)->count())->toBe(1);
});

it('reports Fakturoid refusing the contact data as a validation failure, sends no second create, and keeps the operation retryable', function () {
    $this->fake->route('POST', '/accounts/{slug}/subjects.json', fn () => \Elcreator\aFinaFakturoid\Testing\FakeResponse::invalid('email', 'is invalid'));

    $error = fakturoidCatch(fn () => ($this->resolve)());
    $state = \Illuminate\Support\Facades\DB::table('afina_operations')->where('scope', SubjectResolver::SCOPE)->value('state');

    expect($error)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\ValidationFailed::class)
        ->and($error->httpStatus)->toBe(422)
        ->and($state)->toBe('pending')
        ->and($this->fake->calls('POST', 'accounts/*/subjects.json'))->toHaveCount(1)
        ->and((new \Elcreator\aFinaFakturoid\Http\OutcomeMapper())->map($error)->kind)->toBe(\Elcreator\aFina\Delivery\DeliveryOutcome::PERMANENT);
});

it('leaves a refused create pending, reports the refusal, and creates with the same key next time', function () {
    $this->fake->inject(Fault::rateLimited(30), 'POST', 'accounts/*/subjects.json');

    $error = fakturoidCatch(fn () => ($this->resolve)());
    $state = \Illuminate\Support\Facades\DB::table('afina_operations')->where('scope', SubjectResolver::SCOPE)->value('state');
    fakturoidTravel($this->fake, 31);
    $match = ($this->resolve)();

    expect($error)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Exceptions\RateLimited::class)
        ->and($state)->toBe('pending')
        ->and($match->via)->toBe(SubjectMatch::CREATED)
        ->and(($this->created)())->toHaveCount(1);
});

it('leaves the linked contact alone by default', function () {
    $first = ($this->resolve)();
    ($this->resolve)(['localId' => '1002', 'customer' => fakturoidCustomer(['email' => 'new@example.test'])]);

    expect($this->fake->record('subjects', $first->subjectId)['email'])->toBe('jana@example.test')
        ->and($this->fake->calls('PATCH'))->toHaveCount(0);
});

it('patches the linked contact once per changed buyer data when subjects.update is on_change', function () {
    ($this->setUp)(['subjects' => ['update' => 'on_change']]);
    $first = ($this->resolve)();
    ($this->resolve)(['localId' => '1002']);

    expect($this->fake->calls('PATCH'))->toHaveCount(1); // the first order's data, sent once

    $this->fake->clearJournal();
    $changed = ['customer' => fakturoidCustomer(['email' => 'new@example.test'])];
    ($this->resolve)(['localId' => '1003'] + $changed);
    ($this->resolve)(['localId' => '1004'] + $changed);

    expect($this->fake->record('subjects', $first->subjectId)['email'])->toBe('new@example.test')
        ->and($this->fake->calls('PATCH'))->toHaveCount(1);
});

it('sends the buyer data once when a first order adopts an existing contact and subjects.update is on_change', function () {
    ($this->setUp)(['subjects' => ['update' => 'on_change']]);
    $id = ($this->subject)(['custom_id' => 'evo:default:shop:customer:42', 'name' => 'Old Name', 'email' => 'old@example.test']);
    $adopted = ($this->resolve)();

    expect($adopted->via)->toBe(SubjectMatch::CUSTOM_ID)
        ->and($this->fake->record('subjects', $id)['email'])->toBe('jana@example.test')
        ->and($this->fake->calls('PATCH'))->toHaveCount(1);

    ($this->resolve)(['localId' => '1002']);

    expect($this->fake->calls('PATCH'))->toHaveCount(1); // the same data is not sent again
});

it('leaves an adopted contact alone by default', function () {
    $id = ($this->subject)(['custom_id' => 'evo:default:shop:customer:42', 'name' => 'Old Name', 'email' => 'old@example.test']);
    ($this->resolve)();

    expect($this->fake->record('subjects', $id)['email'])->toBe('old@example.test')
        ->and($this->fake->calls('PATCH'))->toHaveCount(0);
});

it('clears a contact field the buyer removed when subjects.update is on_change', function () {
    ($this->setUp)(['subjects' => ['update' => 'on_change']]);
    $first = ($this->resolve)(['customer' => fakturoidCustomer(['phone' => '+420123456789'])]);
    ($this->resolve)(['localId' => '1002', 'customer' => fakturoidCustomer(['phone' => '+420123456789'])]);

    expect($this->fake->record('subjects', $first->subjectId)['phone'])->toBe('+420123456789');

    ($this->resolve)(['localId' => '1003', 'customer' => fakturoidCustomer(['phone' => null])]);

    expect($this->fake->record('subjects', $first->subjectId)['phone'])->toBeNull();
});

it('does not stop the order when the contact update is refused', function () {
    ($this->setUp)(['subjects' => ['update' => 'on_change']]);
    $first = ($this->resolve)();
    $this->fake->inject(Fault::rateLimited(40), 'PATCH', "accounts/demo-shop/subjects/{$first->subjectId}.json");
    $second = ($this->resolve)(['localId' => '1002', 'customer' => fakturoidCustomer(['email' => 'new@example.test'])]);

    expect($second->subjectId)->toBe($first->subjectId)
        ->and($this->fake->record('subjects', $first->subjectId)['email'])->toBe('jana@example.test');
});

describe('subjects.update = on_change with data that goes back to an earlier version', function () {
    beforeEach(function () {
        ($this->setUp)(['subjects' => ['update' => 'on_change']]);
        $this->email = fn (string $email, int $n) => ($this->resolve)(['localId' => (string) (2000 + $n), 'customer' => fakturoidCustomer(['email' => $email])]);
        $this->updateKeys = fn () => \Illuminate\Support\Facades\DB::table('afina_operations')->where('idempotency_key', 'like', '%/subject.update/%')->pluck('idempotency_key')->all();
        $this->sentRows = fn () => \Illuminate\Support\Facades\DB::table('fakturoid_subject_updates');
        // The first order creates the contact (no update); every later order may update it.
        $this->subjectId = ($this->email)('a@example.test', 0)->subjectId;
        $this->contactEmail = fn () => $this->fake->record('subjects', $this->subjectId)['email'];
    });

    it('sends A, B and A again, and the contact ends with A', function () {
        foreach (['a', 'b', 'a'] as $i => $name) {
            ($this->email)("{$name}@example.test", $i + 1);
        }

        expect($this->fake->calls('PATCH'))->toHaveCount(3)
            ->and(($this->contactEmail)())->toBe('a@example.test')
            ->and(array_unique(($this->updateKeys)()))->toHaveCount(3);
    });

    it('sends A, B, A, B and A again: every return is sent, each under its own key', function () {
        foreach (['a', 'b', 'a', 'b'] as $i => $name) {
            ($this->email)("{$name}@example.test", $i + 1);
        }

        expect($this->fake->calls('PATCH'))->toHaveCount(4)
            ->and(($this->contactEmail)())->toBe('b@example.test');

        ($this->email)('a@example.test', 5);

        expect($this->fake->calls('PATCH'))->toHaveCount(5)
            ->and(($this->contactEmail)())->toBe('a@example.test')
            ->and(array_unique(($this->updateKeys)()))->toHaveCount(5);
    });

    it('sends the same data twice in a row once', function () {
        ($this->email)('a@example.test', 1);
        ($this->email)('a@example.test', 2);

        expect($this->fake->calls('PATCH'))->toHaveCount(1);
    });

    it('reuses the key of a send whose answer was lost, and sends later data under new keys', function () {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'PATCH', 'accounts/*/subjects/*.json');
        ($this->email)('a@example.test', 1);

        expect($this->fake->calls('PATCH'))->toHaveCount(1)
            ->and(($this->sentRows)()->value('data_hash'))->toBe(''); // not known applied: the contact's data is unknown

        ($this->email)('a@example.test', 2);

        expect($this->fake->calls('PATCH'))->toHaveCount(2)
            ->and(array_unique(($this->updateKeys)()))->toHaveCount(1) // one key for the retried send
            ->and(($this->sentRows)()->value('sequence'))->toBe(1);

        ($this->email)('b@example.test', 3);
        ($this->email)('a@example.test', 4);

        expect(array_unique(($this->updateKeys)()))->toHaveCount(3)
            ->and(($this->contactEmail)())->toBe('a@example.test');
    });

    it('sends A again after a send of B whose answer was lost, so the contact does not keep B', function () {
        ($this->email)('a@example.test', 1);
        $this->fake->inject(Fault::timeoutAfterWrite(), 'PATCH', 'accounts/*/subjects/*.json');
        ($this->email)('b@example.test', 2);

        expect(($this->contactEmail)())->toBe('b@example.test'); // applied, but the answer was lost

        ($this->email)('a@example.test', 3);

        expect($this->fake->calls('PATCH'))->toHaveCount(3)
            ->and(($this->contactEmail)())->toBe('a@example.test');
    });

    it('serialises two orders updating one contact at once, so the recorded data is what the contact holds', function (bool $before) {
        // A runner that runs another order of the same buyer while this order's update is under way.
        $inner = new DatabaseOperationRunner();
        $nested = null;
        $runner = new class ($inner, $nested, $before) implements \Elcreator\aFina\Operations\OperationRunner {
            public function __construct(private DatabaseOperationRunner $inner, private ?\Closure &$nested, private bool $before)
            {
            }

            public function run(\Elcreator\aFina\Operations\OperationRequest $request, callable $effect, ?callable $recover = null): \Elcreator\aFina\Operations\OperationResult
            {
                $other = $this->nested;
                $this->nested = null;

                if ($other !== null && $this->before) {
                    $other();
                }

                $result = $this->inner->run($request, $effect, $recover);

                if ($other !== null && !$this->before) {
                    $other();
                }

                return $result;
            }
        };
        $this->resolver = new SubjectResolver(new ExternalReferenceRepository(), $runner, new FakturoidMappings(new MappingRepository(), $this->s['settings']), $this->s['settings'], $this->s['quota']->clock());
        ($this->email)('a@example.test', 1);

        $nested = fn () => ($this->email)('q@example.test', 3);
        ($this->email)('p@example.test', 2);

        // Whichever send landed last, the next order with Q must not be skipped while the contact holds other data.
        ($this->email)('q@example.test', 4);

        expect(($this->contactEmail)())->toBe('q@example.test');

        ($this->email)('p@example.test', 5);

        expect(($this->contactEmail)())->toBe('p@example.test');
    })->with(['the other order runs before this send' => [true], 'the other order runs after this send' => [false]]);

    it('leaves the data unknown when a send outlives its claim and another order took the contact meanwhile', function () {
        $inner = new DatabaseOperationRunner();
        $nested = null;
        $runner = new class ($inner, $nested) implements \Elcreator\aFina\Operations\OperationRunner {
            public function __construct(private DatabaseOperationRunner $inner, private ?\Closure &$nested)
            {
            }

            public function run(\Elcreator\aFina\Operations\OperationRequest $request, callable $effect, ?callable $recover = null): \Elcreator\aFina\Operations\OperationResult
            {
                $other = $this->nested;
                $this->nested = null;

                if ($other !== null) {
                    $other();
                }

                return $this->inner->run($request, $effect, $recover);
            }
        };
        $this->resolver = new SubjectResolver(new ExternalReferenceRepository(), $runner, new FakturoidMappings(new MappingRepository(), $this->s['settings']), $this->s['settings'], $this->s['quota']->clock());
        ($this->email)('a@example.test', 1);

        // P's claim runs out before its patch is sent; Q takes the contact and confirms, then P's patch lands.
        $nested = function () {
            fakturoidTravel($this->fake, 151);
            ($this->email)('q@example.test', 3);
        };
        ($this->email)('p@example.test', 2);

        expect(($this->contactEmail)())->toBe('p@example.test')
            ->and(($this->sentRows)()->first())->toMatchArray(['data_hash' => '', 'pending_hash' => null, 'claimed_until' => null]);

        ($this->email)('q@example.test', 4);

        expect(($this->contactEmail)())->toBe('q@example.test');
    });

    it('keeps the contact claimed when a retry finds the same send still in flight, also after that send settles', function () {
        // A runner that runs other orders while this order's patch is in flight: its operation is running.
        $inner = new DatabaseOperationRunner();
        $nested = null;
        $runner = new class ($inner, $nested) implements \Elcreator\aFina\Operations\OperationRunner {
            public function __construct(private DatabaseOperationRunner $inner, private ?\Closure &$nested)
            {
            }

            public function run(\Elcreator\aFina\Operations\OperationRequest $request, callable $effect, ?callable $recover = null): \Elcreator\aFina\Operations\OperationResult
            {
                $other = $this->nested;
                $this->nested = null;

                return $this->inner->run($request, static function ($context) use ($effect, $other) {
                    $other === null || $other();

                    return $effect($context);
                }, $recover);
            }
        };
        $this->resolver = new SubjectResolver(new ExternalReferenceRepository(), $runner, new FakturoidMappings(new MappingRepository(), $this->s['settings']), $this->s['settings'], $this->s['quota']->clock());
        ($this->email)('a@example.test', 1);
        $during = [];

        $nested = function () use (&$during) {
            fakturoidTravel($this->fake, 151); // P's claim ran out, its operation still holds its lease
            ($this->email)('p@example.test', 3);
            $during['retry'] = ($this->sentRows)()->first();
            ($this->email)('q@example.test', 4);
            $during['patches'] = count($this->fake->calls('PATCH'));
        };
        ($this->email)('p@example.test', 2);
        $after = ($this->sentRows)()->first();

        expect($during['retry']->claimed_until)->not->toBeNull()
            ->and($during['patches'])->toBe(1) // only A: neither the retry nor Q was sent beside P
            ->and($after->claimed_until)->toBe($during['retry']->claimed_until) // P's send does not free the retry's claim
            ->and($after->claim_token)->toBe($during['retry']->claim_token)
            ->and($after->data_hash)->toBe('');

        fakturoidTravel($this->fake, 151);
        ($this->email)('q@example.test', 5);

        expect(($this->contactEmail)())->toBe('q@example.test')
            ->and(($this->sentRows)()->first())->toMatchArray(['pending_hash' => null, 'claimed_until' => null, 'claim_token' => null]);
    });

    it('keeps the known data after a refused send, so returning to it sends nothing', function () {
        ($this->email)('a@example.test', 1);
        $this->fake->inject(Fault::rateLimited(40), 'PATCH', "accounts/demo-shop/subjects/{$this->subjectId}.json");
        ($this->email)('b@example.test', 2);
        ($this->email)('a@example.test', 3);

        expect($this->fake->calls('PATCH'))->toHaveCount(2)
            ->and(($this->contactEmail)())->toBe('a@example.test');
    });

    it('sends nothing while a crashed send still holds the contact, and sends once its claim ran out', function () {
        ($this->email)('a@example.test', 1);
        // A process that claimed the contact for B and died before it settled.
        ($this->sentRows)()->update(['data_hash' => '', 'pending_hash' => str_repeat('0', 32), 'sequence' => 2, 'claimed_until' => '2026-12-08 10:02:00']);
        ($this->email)('a@example.test', 2);

        expect($this->fake->calls('PATCH'))->toHaveCount(1);

        fakturoidTravel($this->fake, 151);
        ($this->email)('a@example.test', 3);

        expect($this->fake->calls('PATCH'))->toHaveCount(2)
            ->and(($this->sentRows)()->first())->toMatchArray(['sequence' => 3, 'pending_hash' => null, 'claimed_until' => null]);
    });

    it('records the data as sent only after the update succeeded, and sends it next time when it was refused', function () {
        $this->fake->inject(Fault::rateLimited(40), 'PATCH', "accounts/demo-shop/subjects/{$this->subjectId}.json");
        ($this->email)('b@example.test', 1);

        expect(($this->sentRows)()->value('data_hash'))->toBe(''); // the create recorded nothing, and B was not sent

        fakturoidTravel($this->fake, 60);
        ($this->email)('b@example.test', 2);

        expect(($this->contactEmail)())->toBe('b@example.test')
            ->and(($this->sentRows)()->count())->toBe(1)
            ->and(($this->sentRows)()->value('pending_hash'))->toBeNull()
            ->and(array_unique(($this->updateKeys)()))->toHaveCount(1) // the refused send is retried under its key
            ->and($this->fake->calls('PATCH'))->toHaveCount(2);
    });
});
