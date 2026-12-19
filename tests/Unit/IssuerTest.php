<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Delivery\Consumers;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Issuers\RoutingChanges;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\Testing\Fault;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../issuers.php';

// One invoicing service per order: Fakturoid as a DocumentIssuer of aFina, alone and next to a stub second service.

beforeEach(function () {
    fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], bool $second = true): void {
        $this->s = fakturoidInbound($this->fake, array_replace_recursive(['invoice' => ['taxable_date' => 'issue_date']], $package));
        $this->id = $this->s['connection']->id();
        $this->zoho = $second ? fakturoidSecondIssuer($this->s) : null;

        if ($second) {
            ($this->rules)('fakturoid', 'zoho');
        }
    };
    $this->rules = function (string ...$providers): void {
        $this->s['issuerRules']['rules'] = ['live' => array_map(static fn (string $p) => ['provider' => $p], $providers)];
    };
    $this->order = fn (array $o = []) => $this->s['orders']->put(fakturoidOrder($o + ['total' => 12100]));
    $this->pay = fn (array $o = []) => $this->s['delivery']->payment($this->id, fakturoidCaptured($o));
    $this->manual = fn (array $o = []) => $this->s['exporter']->export($this->s['connection'], ($this->order)($o), $this->s['client'], InvoiceExporter::MANUAL);
    $this->proforma = fn (array $o = [], string $trigger = ProformaExporter::MANUAL) => $this->s['proformas']->issue($this->s['connection'], ($this->order)($o), $this->s['client'], $trigger, 'console');
    $this->types = fn (string $type) => array_values(array_filter($this->fake->records('invoices'), static fn (array $i) => $i['document_type'] === $type));
    $this->identity = fn (string $id = '1001') => new OrderIdentity('live', 'shop', $id);
    $this->owner = fn (string $id = '1001') => $this->s['issuers']->assignment(($this->identity)($id))?->provider;
    // The connection serves another shop than the orders' one.
    $this->elsewhere = function (string $id): void {
        $c = $this->s['repo']->get($id);
        $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange('fakturoid', 'invoicing', $c->environment(), $c->accountKey(), $c->status(),
            $c->config() + ['overrides' => ['orders' => ['commerce_source' => 'shop-b']]], $c->configRevision()));
    };
    // The order is the other service's: it asked first.
    $this->foreign = function (array $o = []) {
        ($this->rules)('zoho', 'fakturoid');
        $order = ($this->order)($o);
        $this->s['issuers']->claim($order, 'zoho', 'z-1');

        return $order;
    };
    // Both services had a document before aFina chose one.
    $this->conflict = function () {
        $this->zoho->holdings['1001'] = IssuerHolding::document('z-1');
        DB::table('afina_document_issuers')->delete();
    };
    // Nothing at all reached Fakturoid, and nothing was prepared for it.
    $this->untouched = fn (int $calls): array => [count($this->fake->calls()) - $calls, DB::table(IssueIntents::TABLE)->count(),
        DB::table('afina_external_refs')->where('entity_type', 'order_route')->count()];
    ($this->setUp)();
});

// ---- Alone, without rules: as before --------------------------------------------------------------------------

it('issues every order as before when it is the only service and there are no rules, and keeps the order', function (array $order) {
    ($this->setUp)([], second: false);
    ($this->order)(array_map(static fn ($v) => $v instanceof Closure ? $v() : $v, $order));

    $outcome = ($this->pay)();
    $stored = $this->s['issuers']->assignment(($this->identity)());

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toHaveKeys(['invoice_id', 'payment_id', 'document_id'])
        ->and(($this->types)('invoice'))->toHaveCount(1)
        ->and([$stored->provider, $stored->rule, $stored->connectionId])->toBe(['fakturoid', 'only', $this->id]);
})->with([
    'a Czech order' => [[]],
    'a Slovak company' => [['billing' => fn () => fakturoidAddress(['country' => 'SK']), 'customer' => fn () => fakturoidCustomer(['company' => 'Example s.r.o.'])]],
]);

it('waits for its connection with its own code when it is the only service', function () {
    ($this->setUp)(['routing' => ['rules' => [['match' => ['currency' => 'EUR'], 'connection' => FakeFakturoid::ACCOUNT]]]], second: false);
    ($this->order)();
    $calls = count($this->fake->calls());

    $outcome = ($this->pay)();
    $part = ($this->pay)(['amount' => 2100, 'ledgerKind' => 'deposit']);

    expect([$outcome->kind, $outcome->code, $outcome->remedy])->toBe([DeliveryOutcome::PARKED, 'ROUTING_NO_CONNECTION', 'aFinaFakturoid::global.remedy_routing_no_connection'])
        ->and($part->code)->toBe('ROUTING_NO_CONNECTION')
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
});

it('issues as before on an aFina without document issuers', function () {
    ($this->setUp)([], second: false);
    $this->s['issuers'] = null;
    $delivery = fakturoidExport($this->fake);
    $claims = new \Elcreator\aFinaFakturoid\Issuers\OrderClaims(static fn () => null);
    $order = ($this->order)();
    $claims->refuseForeign($order);

    expect($claims->refusal($order, $delivery['connection']))->toBeNull()
        ->and($claims->expected($order))->toBeNull()
        ->and($claims->wakeOn($order))->toBe([])
        ->and((new RoutingChanges($this->s['connections'], $this->s['settings'], $this->s['checkpoints'], static fn () => null))->refresh())->toBe([]);
});

// ---- What the issuer answers ----------------------------------------------------------------------------------

it('issues in an environment as long as a connection is there, whatever its state', function () {
    $issuer = $this->s['fakturoidIssuer'];
    $live = [$issuer->issuesIn('live'), $issuer->issuesIn('test')];
    $this->s['repo']->transitionStatus($this->id, 'needs_reauth', 'access_refused');
    $reauth = $issuer->issuesIn('live');
    $accepts = $issuer->accepts(($this->order)())->answer;
    $this->s['repo']->transitionStatus($this->id, 'disabled');

    expect($live)->toBe([true, false])->and($reauth)->toBeTrue()->and($accepts)->toBe(IssuerAnswer::YES)
        ->and($issuer->issuesIn('live'))->toBeFalse()
        ->and([$issuer->provider(), $issuer->label()])->toBe(['fakturoid', 'Fakturoid']);
});

it('answers yes, no or unclear from its routing alone, and never claims a legal duty', function (array $package, array $order, string $answer, string $reason) {
    ($this->setUp)($package);
    $got = $this->s['fakturoidIssuer']->accepts(($this->order)(array_map(static fn ($v) => $v instanceof Closure ? $v() : $v, $order)));

    expect($got->answer)->toBe($answer)->and((string) $got->reason)->toContain($reason);
})->with([
    'no rules' => [[], [], IssuerAnswer::YES, ''],
    'no rules and no country' => [[], ['billing' => null], IssuerAnswer::YES, ''],
    'a rule takes it' => [['routing' => ['rules' => [['match' => ['country' => 'CZ'], 'connection' => FakeFakturoid::ACCOUNT]]]], [], IssuerAnswer::YES, ''],
    'no rule takes it' => [['routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]], [], IssuerAnswer::NO, 'no routing rule'],
    'a rule on a country the order does not say' => [['routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]],
        ['billing' => null], IssuerAnswer::UNCLEAR, 'country'],
    'another field of that rule rules it out' => [['routing' => ['rules' => [['match' => ['country' => 'SK', 'currency' => 'EUR'], 'connection' => FakeFakturoid::ACCOUNT]]]],
        ['billing' => null], IssuerAnswer::NO, 'no routing rule'],
    'the rule names a missing connection' => [['routing' => ['rules' => [['match' => [], 'connection' => 'gone-shop']]]], [], IssuerAnswer::UNCLEAR, 'gone-shop'],
    'a malformed rule' => [['routing' => ['rules' => [['match' => ['contry' => 'CZ'], 'connection' => FakeFakturoid::ACCOUNT]]]], [], IssuerAnswer::UNCLEAR, 'contry'],
    'an order of another shop' => [['orders' => ['commerce_source' => 'shop-b']], [], IssuerAnswer::NO, 'commerce_source'],
]);

it('is unclear when an earlier rule on something the order does not say would change the answer', function (array $rules, string $elsewhere, string $answer, string $reason) {
    ($this->setUp)(['routing' => ['rules' => array_map(static fn (array $rule) => ['match' => $rule[0], 'connection' => $rule[1]], $rules)]]);
    $accounts = [FakeFakturoid::ACCOUNT => $this->s['connection'], FakeFakturoid::SK_ACCOUNT => fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT])];

    if ($elsewhere !== '') {
        ($this->elsewhere)($accounts[$elsewhere]->id());
    }

    $got = $this->s['fakturoidIssuer']->accepts(($this->order)(['billing' => null, 'lang' => null]));

    expect($got->answer)->toBe($answer)->and($got->reason)->toContain($reason);
})->with([
    'the fallback is for another shop' => [[[['country' => 'SK'], FakeFakturoid::SK_ACCOUNT]], FakeFakturoid::ACCOUNT, IssuerAnswer::UNCLEAR, 'routing rule 0 depends'],
    'a later rule is for another shop' => [[[['country' => 'SK'], FakeFakturoid::SK_ACCOUNT], [['currency' => 'CZK'], FakeFakturoid::ACCOUNT]], FakeFakturoid::ACCOUNT, IssuerAnswer::UNCLEAR, 'routing rule 0 depends'],
    'the earlier rule is for another shop' => [[[['lang' => 'sk'], FakeFakturoid::SK_ACCOUNT]], FakeFakturoid::SK_ACCOUNT, IssuerAnswer::UNCLEAR, 'routing rule 0 depends'],
    'the earlier rule names a missing connection' => [[[['lang' => 'sk'], 'gone-shop']], '', IssuerAnswer::UNCLEAR, 'routing rule 0 depends'],
    'Fakturoid takes it either way' => [[[['country' => 'SK'], FakeFakturoid::SK_ACCOUNT]], '', IssuerAnswer::YES, ''],
    'the rule that may take it is for another shop and no other does' => [[[['country' => 'SK'], FakeFakturoid::SK_ACCOUNT], [['currency' => 'EUR'], FakeFakturoid::ACCOUNT]], FakeFakturoid::SK_ACCOUNT, IssuerAnswer::NO, 'no routing rule'],
    'only a later rule depends on it' => [[[['currency' => 'CZK'], FakeFakturoid::ACCOUNT], [['country' => 'SK'], FakeFakturoid::SK_ACCOUNT]], FakeFakturoid::ACCOUNT, IssuerAnswer::NO, 'commerce_source'],
    'another field rules the earlier rule out' => [[[['country' => 'SK', 'currency' => 'EUR'], FakeFakturoid::SK_ACCOUNT]], FakeFakturoid::ACCOUNT, IssuerAnswer::NO, 'commerce_source'],
]);

it('still issues through the fallback for an order without the field of an earlier rule when it is the only service', function () {
    ($this->setUp)(['routing' => ['rules' => [['match' => ['lang' => 'sk'], 'connection' => 'gone-shop']]]], second: false);
    ($this->order)(['lang' => null]);

    expect($this->s['fakturoidIssuer']->accepts(($this->order)(['lang' => null]))->answer)->toBe(IssuerAnswer::UNCLEAR)
        ->and(($this->pay)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->types)('invoice'))->toHaveCount(1);
});

it('asks a person instead of giving the order to the next service while an earlier rule may take it', function () {
    ($this->setUp)(['routing' => ['rules' => [['match' => ['lang' => 'sk'], 'connection' => FakeFakturoid::SK_ACCOUNT]]]]);
    fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT]);
    ($this->elsewhere)($this->id);

    $undecided = $this->s['issuers']->preview(($this->order)(['lang' => null]), 'fakturoid');
    $czech = $this->s['issuers']->preview(($this->order)(['lang' => 'cs']), 'fakturoid');

    expect([$undecided->isMine(), $undecided->code])->toBe([false, 'ISSUER_UNCLEAR'])
        ->and([$czech->isMine(), $czech->owner])->toBe([false, 'zoho']);
});

it('answers yes for several connections without a rule, and unclear for an order given to a disabled one', function () {
    $order = ($this->order)();
    $other = fakturoidConnection($this->s, ['account_slug' => FakeFakturoid::SK_ACCOUNT]);
    $several = $this->s['fakturoidIssuer']->accepts($order)->answer;
    $this->s['router']->pin($order, new \Elcreator\aFinaFakturoid\Routing\RouteDecision($other->id(), 'rule:0'));
    $pinned = $this->s['fakturoidIssuer']->accepts($order)->answer;
    $this->s['repo']->transitionStatus($other->id(), 'disabled');

    expect([$several, $pinned, $this->s['fakturoidIssuer']->accepts($order)->answer])->toBe([IssuerAnswer::YES, IssuerAnswer::YES, IssuerAnswer::UNCLEAR]);
});

it('holds an order with an invoice, also one of a disabled connection, until the invoice is cancelled', function (string $how) {
    $before = $this->s['fakturoidIssuer']->holds(($this->identity)());
    $invoice = ($this->manual)();
    $held = $this->s['fakturoidIssuer']->holds(($this->identity)());
    $this->s['repo']->transitionStatus($this->id, 'disabled');
    $disabled = $this->s['fakturoidIssuer']->holds(($this->identity)());

    if ($how === 'by the package') {
        $this->s['registry']->transition($invoice['document_id'], new \Elcreator\aFina\Documents\StatusReport('lifecycle', 'cancelled', $this->s['clock']->now(), source: 'fakturoid'));
    } else {
        $target = $this->s['targets']->find($this->s['connection'], $invoice['invoice_id']);
        $this->s['states']->save($target, ['status' => $how]);
    }

    expect($before)->toBeNull()
        ->and([$held->unfinished, $held->connectionId])->toBe([false, $this->id])
        ->and([$disabled->unfinished, $disabled->connectionId])->toBe([false, $this->id])
        ->and($this->s['fakturoidIssuer']->holds(($this->identity)()))->toBeNull()
        ->and($this->s['fakturoidIssuer']->holds(($this->identity)('1002')))->toBeNull();
})->with(['by the package', 'cancelled', 'removed']);

it('holds an order with a proforma, and with a tax document whose proforma is gone', function () {
    ($this->proforma)();
    $proforma = $this->s['fakturoidIssuer']->holds(($this->identity)());
    $this->s['states']->save($this->s['targets']->find($this->s['connection'], ($this->types)('proforma')[0]['id']), ['status' => 'cancelled']);
    $none = $this->s['fakturoidIssuer']->holds(($this->identity)());
    DB::table('fakturoid_advances')->insert(['connection_id' => $this->id, 'environment' => 'live', 'order_local_id' => '1001', 'commerce_source' => 'shop', 'proforma_id' => 5,
        'payment_id' => 6, 'amount_minor' => 12100, 'currency' => 'CZK', 'status' => 'documented', 'tax_document_id' => 7]);

    expect($proforma?->unfinished)->toBeFalse()->and($none)->toBeNull()
        ->and($this->s['fakturoidIssuer']->holds(($this->identity)())?->unfinished)->toBeFalse();
});

it('holds an order while a create has no answer, not once Fakturoid refused it, and one that succeeded without a record', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch($this->manual);
    $lost = $this->s['fakturoidIssuer']->holds(($this->identity)());
    $key = InvoiceIssuer::invoiceKeyOf($this->id, 'shop', '1001');

    // A create from before the package kept intents: the operation is all there is.
    DB::table(IssueIntents::TABLE)->delete();
    $operation = $this->s['fakturoidIssuer']->holds(($this->identity)());
    DB::table('afina_operations')->where('idempotency_key', $key)->update(['state' => 'succeeded']);
    $unrecorded = $this->s['fakturoidIssuer']->holds(($this->identity)());
    DB::table('afina_operations')->where('idempotency_key', $key)->update(['state' => 'pending']);

    expect([$lost?->unfinished, $lost?->connectionId])->toBe([true, $this->id])
        ->and($operation?->unfinished)->toBeTrue()
        ->and($unrecorded?->unfinished)->toBeFalse()
        ->and($this->s['fakturoidIssuer']->holds(($this->identity)()))->toBeNull();

    $this->fake->inject(Fault::refused('lines', 'is invalid'), 'POST', 'accounts/*/invoices.json');
    fakturoidCatch(fn () => ($this->manual)(['localId' => '1002']));

    expect($this->s['fakturoidIssuer']->holds(($this->identity)('1002')))->toBeNull();
});

it('holds nothing before its own migrations have run, instead of failing every other service', function () {
    \Illuminate\Support\Facades\Schema::drop(IssueIntents::TABLE);

    expect($this->s['fakturoidIssuer']->holds(($this->identity)()))->toBeNull();
});

// ---- Another service's order ----------------------------------------------------------------------------------

it('leaves another service\'s paid order alone: skipped, no request, no intent, no pin', function () {
    ($this->rules)('zoho', 'fakturoid');
    ($this->order)();
    $calls = count($this->fake->calls());

    // Nobody asked before: Fakturoid's claim gives the order to the other service.
    $outcome = ($this->pay)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'zoho'])
        ->and(($this->owner)())->toBe('zoho')
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
});

it('skips an order its own routing has no connection for, instead of waiting for one until the delivery is dead', function () {
    ($this->setUp)(['routing' => ['rules' => [['match' => ['country' => 'CZ'], 'connection' => FakeFakturoid::ACCOUNT]]]]);
    // Fakturoid comes first in the rules, but answers no.
    ($this->rules)('fakturoid', 'zoho');
    ($this->order)(['billing' => fakturoidAddress(['country' => 'DE'])]);
    $calls = count($this->fake->calls());

    $paid = ($this->pay)();
    $refund = $this->s['delivery']->refund($this->id, fakturoidRefunded());

    expect($paid->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'zoho'])
        ->and($refund->receipt)->toMatchArray(['skipped' => 'other_issuer', 'issuer' => 'zoho', 'order_local_id' => '1001'])
        ->and(DB::table('fakturoid_refunds')->value('status'))->toBe('skipped')
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
});

it('does not choose the service before its trigger has fired, and ends the wait once another service has the order', function (array $package, array $capture, string $code) {
    ($this->setUp)($package);
    ($this->rules)('zoho', 'fakturoid');
    $order = ($this->order)();

    $waiting = ($this->pay)($capture);
    $undecided = ($this->owner)();
    $this->s['issuers']->claim($order, 'zoho', 'z-1');

    expect([$waiting->kind, $waiting->code, $undecided])->toBe([DeliveryOutcome::PARKED, $code, null])
        ->and(array_map(fn ($w) => $w->toArray(), $waiting->wakeOn))->toContain(($this->identity)()->issuerSubject()->toArray())
        ->and(($this->pay)($capture)->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'zoho']);
})->with([
    'a deposit' => [[], ['amount' => 2100, 'ledgerKind' => 'deposit'], 'AWAITING_FULL_PAYMENT'],
    'invoices on a status' => [['invoice' => ['trigger' => 'on_status']], [], 'AWAITING_INVOICE'],
    'no connection of its own for the order' => [['invoice' => ['trigger' => 'on_status'], 'routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]],
        [], 'AWAITING_INVOICE'],
]);

it('skips the payment of another service\'s order that Fakturoid itself would refuse, such as a cancelled one', function () {
    ($this->foreign)(['status' => 9]);

    expect(($this->pay)()->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'zoho'])
        ->and($this->fake->writes('accounts/**'))->toBe([]);
});

it('leaves the cancellation of another service\'s order alone: skipped, no request, no review', function (array $package) {
    ($this->setUp)($package);
    ($this->foreign)(['status' => 9]);
    $calls = count($this->fake->calls());

    $outcome = $this->s['delivery']->order($this->id, fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toHaveKey('skipped')
        ->and($this->s['reviews']->open($this->id))->toBe([])
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
})->with([
    'invoices on payment' => [[]],
    'triggers on orders' => [['invoice' => ['trigger' => 'on_status', 'supply_statuses' => [4]], 'proforma' => ['trigger' => 'on_order']]],
    'no connection of its own for the order' => [['proforma' => ['trigger' => 'on_order'], 'routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]]],
]);

it('issues neither on the supply status nor a proforma on the order event for another service\'s order', function (array $package) {
    ($this->setUp)($package);
    ($this->foreign)(['status' => 4, 'paymentMethod' => new \Elcreator\aFina\Commerce\PaymentMethod('wire', \Elcreator\aFina\Commerce\PaymentMethod::BANK_TRANSFER)]);
    $calls = count($this->fake->calls());

    $outcome = $this->s['delivery']->order($this->id, fakturoidOrder1001Updated());

    expect($outcome->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'zoho'])
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
})->with([
    'invoice on a status' => [['invoice' => ['trigger' => 'on_status', 'supply_statuses' => [4]]]],
    'proforma on the order' => [['proforma' => ['trigger' => 'on_order']]],
    'proforma, and no connection for the order' => [['proforma' => ['trigger' => 'on_order'], 'routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]]],
]);

it('refuses to issue another service\'s order by hand, naming the service', function (string $actions) {
    $order = ($this->foreign)();
    $calls = count($this->fake->calls());

    $error = fakturoidCatch(fn () => $this->s[$actions]->issue($order->localId, 'asked', 'manager:5'));

    expect($error)->toBeInstanceOf(NotOurOrder::class)
        ->and([$error->errorCode, $error->undecided(), $error->remedy()])->toBe(['OTHER_ISSUER', false, 'aFinaFakturoid::global.remedy_other_issuer'])
        ->and($error->getMessage())->toContain('zoho')
        ->and(($this->untouched)($calls))->toBe([0, 0, 0]);
})->with(['invoiceActions', 'proformaActions']);

it('says by hand whose order it is when no connection takes it, choosing nobody', function (string $actions) {
    ($this->setUp)(['routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]]);
    ($this->rules)('zoho', 'fakturoid');
    ($this->order)();

    expect(fakturoidCatch(fn () => $this->s[$actions]->issue('1001', null, 'console'))->errorCode)->toBe('OTHER_ISSUER')
        ->and(($this->owner)())->toBeNull();
})->with(['invoiceActions', 'proformaActions']);

it('records who issued by hand as the one who fixed the service', function () {
    ($this->rules)('fakturoid');
    ($this->order)();
    $this->s['invoiceActions']->issue('1001', null, 'mcp:7');

    expect($this->s['issuers']->assignment(($this->identity)())->assignedBy)->toBe('mcp:7')
        ->and(($this->types)('invoice'))->toHaveCount(1);
});

// ---- Undecided orders -----------------------------------------------------------------------------------------

it('parks an undecided order with aFina\'s code and subjects, and issues after the decision', function () {
    ($this->rules)();
    ($this->order)();
    $calls = count($this->fake->calls());

    $outcome = ($this->pay)();
    $untouched = ($this->untouched)($calls);
    $this->s['issuers']->assign(($this->identity)(), 'fakturoid', 'manager:1', 'ours');
    $after = ($this->pay)();

    expect([$outcome->kind, $outcome->code, $outcome->remedy])->toBe([DeliveryOutcome::PARKED, IssuerDecision::NOT_CHOSEN, 'aFina::global.remedy_issuer_not_chosen'])
        ->and(array_map(fn ($w) => $w->toArray(), $outcome->wakeOn))->toContain(($this->identity)()->issuerSubject()->toArray(), ['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($untouched)->toBe([0, 0, 0])
        ->and($after->receipt)->toHaveKeys(['invoice_id', 'payment_id']);
});

it('leaves an order without a country to a person once there are rules', function () {
    ($this->rules)('fakturoid', 'zoho');
    ($this->order)(['billing' => null]);

    expect(($this->pay)()->code)->toBe(IssuerDecision::NO_COUNTRY)->and($this->fake->writes('accounts/**'))->toBe([]);
});

it('posts only its own shares of a payment of several orders', function (bool $undecided) {
    $this->s['issuerRules']['rules'] = ['live' => [['match' => ['country' => 'SK'], 'provider' => 'zoho'], ['match' => ['country' => 'CZ'], 'provider' => 'fakturoid']]];
    ($this->order)();
    ($this->order)(['localId' => '1002', 'billing' => fakturoidAddress(['country' => 'SK'])]);
    ($this->order)(['localId' => '1003', 'billing' => $undecided ? null : fakturoidAddress(['country' => 'SK'])]);

    $outcome = ($this->pay)(['amount' => 36300, 'allocations' => [['shop', '1001', 12100], ['shop', '1002', 12100], ['shop', '1003', 12100]]]);
    $invoices = ($this->types)('invoice');

    expect($invoices)->toHaveCount(1)
        ->and(array_column($invoices[0]['payments'], 'amount'))->toBe([121.0]);

    if ($undecided) {
        expect([$outcome->kind, $outcome->code, $outcome->remedy])->toBe([DeliveryOutcome::PARKED, IssuerDecision::NO_COUNTRY, 'aFina::global.remedy_issuer_no_country'])
            ->and(array_map(fn ($w) => $w->toArray(), $outcome->wakeOn))->toContain(($this->identity)('1003')->issuerSubject()->toArray());
    } else {
        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt['orders'][0])->toHaveKey('invoice_id')
            ->and($outcome->receipt['orders'][1])->toBe(['order_local_id' => '1002', 'skipped' => 'other_issuer', 'issuer' => 'zoho'])
            ->and($outcome->receipt['orders'][2]['skipped'])->toBe('other_issuer');
    }
})->with(['all decided' => [false], 'one undecided' => [true]]);

it('tells aFina when its routing changed, so undecided orders are decided again', function () {
    $changes = fn (array $rules) => (new RoutingChanges($this->s['connections'], new \Elcreator\aFinaFakturoid\Support\Settings(['routing' => ['rules' => $rules]]),
        $this->s['checkpoints'], fn () => $this->s['issuers']))->refresh();

    expect($changes([]))->toBe(['live', 'test'])->and($changes([]))->toBe([])
        ->and($changes([['match' => [], 'connection' => FakeFakturoid::ACCOUNT]]))->toBe(['live', 'test']);

    $this->s['repo']->transitionStatus($this->id, 'needs_reauth', 'access_refused');
    $state = $changes([['match' => [], 'connection' => FakeFakturoid::ACCOUNT]]);
    $this->s['repo']->transitionStatus($this->id, 'disabled');

    expect($state)->toBe([])->and($changes([['match' => [], 'connection' => FakeFakturoid::ACCOUNT]]))->toBe(['live']);
});

// ---- Its own documents, whoever the order belongs to ------------------------------------------------------------

it('claims again for a retry after a lost answer, and recovers the same invoice', function () {
    ($this->rules)('fakturoid', 'zoho');
    ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'accounts/*/invoices.json');
    $lost = ($this->pay)();
    // An address changed meanwhile does not move the order.
    ($this->rules)('zoho');
    fakturoidTravel($this->fake, 600);
    $again = ($this->pay)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->types)('invoice'))->toHaveCount(1)
        ->and($again->receipt['invoice_id'])->toBe(($this->types)('invoice')[0]['id'])
        ->and(($this->owner)())->toBe('fakturoid');
});

it('only looks a document in doubt up once the order is in conflict: adopted when it is there, never sent again', function (string $what, bool $landed) {
    $this->fake->inject($landed ? Fault::timeoutAfterWrite() : Fault::serverError(500), 'POST', 'accounts/*/invoices.json');
    $error = fakturoidCatch($what === 'invoice' ? $this->manual : $this->proforma);
    ($this->conflict)();
    $posts = count($this->fake->calls('POST', 'accounts/*/invoices.json'));
    $early = fakturoidCatch($what === 'invoice' ? $this->manual : $this->proforma);
    fakturoidTravel($this->fake, 600);

    if ($landed) {
        $receipt = $what === 'invoice' ? ($this->manual)() : ($this->proforma)();
        expect($receipt[$what . '_id'])->toBe(($this->types)($what)[0]['id'])->and($receipt['document_id'])->toBeString();
    } else {
        $refused = fakturoidCatch($what === 'invoice' ? $this->manual : $this->proforma);
        expect($refused)->toBeInstanceOf(NotOurOrder::class)->and($refused->errorCode)->toBe(IssuerDecision::CONFLICT)
            ->and($this->s['fakturoidIssuer']->holds(($this->identity)()))->toBeNull()
            // Proven absent: only the other service has a document now.
            ->and(fakturoidCatch($what === 'invoice' ? $this->manual : $this->proforma)->errorCode)->toBe('OTHER_ISSUER');
    }

    expect($error)->toBeInstanceOf(InDoubt::class)->and($early)->toBeInstanceOf(InDoubt::class)
        ->and(count($this->fake->calls('POST', 'accounts/*/invoices.json')))->toBe($posts)
        ->and(($this->types)($what))->toHaveCount($landed ? 1 : 0);
})->with([['invoice', true], ['invoice', false], ['proforma', true], ['proforma', false]]);

it('posts a payment on its invoice, corrects a refund and follows a cancellation while the order is in conflict or another service\'s', function (string $state) {
    ($this->manual)();
    ($this->conflict)();

    if ($state === 'other') {
        $this->s['issuers']->assign(($this->identity)(), 'zoho', 'manager:1', 'their invoice counts');
    }

    if ($state === 'cancelled') {
        ($this->order)(['status' => 9]);
        $outcome = $this->s['delivery']->order($this->id, fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9));

        expect($outcome->receipt['cancellation']['invoice'])->toHaveKey('correction_id')->and(($this->types)('correction'))->toHaveCount(1);

        return;
    }

    $paid = ($this->pay)();
    $refund = $this->s['delivery']->refund($this->id, fakturoidRefunded());

    expect($paid->receipt)->toHaveKey('payment_id')
        ->and($refund->receipt)->toHaveKey('correction_id')
        ->and(($this->types)('invoice'))->toHaveCount(1);
})->with(['conflict', 'other', 'cancelled']);

it('posts a payment on its own invoice even when its routing would not take the order any more', function () {
    ($this->manual)();
    DB::table('afina_external_refs')->where('entity_type', 'order_route')->delete();
    ($this->setUp)(['routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeFakturoid::ACCOUNT]]]]);
    ($this->order)();

    expect(($this->pay)()->receipt)->toHaveKey('payment_id')->and(($this->types)('invoice')[0]['status'])->toBe('paid');
});

// ---- Proforma, tax document, final invoice: one service for the whole order ---------------------------------------

it('keeps the whole order once it issued the proforma: the tax document and the final invoice follow, whatever the rules say then', function () {
    ($this->setUp)(['invoice' => ['supply_statuses' => [4]]]);
    ($this->rules)('fakturoid', 'zoho');
    ($this->proforma)();
    ($this->rules)('zoho');
    $this->zoho->answer = IssuerAnswer::yes();
    ($this->pay)();
    $this->s['inboundQueue']->enqueue($this->s['connection'], ($this->types)('proforma')[0]['id']);
    fakturoidWork($this->s);
    ($this->order)(['status' => 4]);
    $outcome = $this->s['delivery']->order($this->id, fakturoidOrder1001Updated('2026-12-09T11:00:00.000Z'));

    expect(($this->types)('tax_document'))->toHaveCount(1)
        ->and($outcome->receipt['final'])->toHaveKey('final_invoice_id')
        ->and(($this->types)('final_invoice'))->toHaveCount(1)
        ->and(($this->owner)())->toBe('fakturoid')
        ->and($this->s['issuers']->claim(fakturoidOrder(), 'zoho', 'z-1')->status)->toBe(IssuerDecision::OTHER);
});

it('issues no tax document and no final invoice of an order in conflict, and both after the decision', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment']]);
    ($this->proforma)();
    ($this->conflict)();
    // Posted: it is Fakturoid's proforma. Without the tax document Fakturoid would issue with it.
    $paid = ($this->pay)();
    $proforma = ($this->types)('proforma')[0];
    $this->s['inboundQueue']->enqueue($this->s['connection'], $proforma['id']);
    fakturoidWork($this->s, 10);
    $deadlines = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'],
        $this->s['clock'], $this->s['issueIntents']);
    $hour = function () use ($deadlines): void {
        fakturoidTravel($this->fake, 3600);
        $deadlines->run();
        fakturoidWork($this->s, 10);
    };
    $hour();
    $before = [count(($this->types)('tax_document')), count(($this->types)('final_invoice'))];
    $this->zoho->holdings = [];
    $this->s['issuers']->assign(($this->identity)(), 'fakturoid', 'manager:1', 'our proforma counts');
    $hour();
    $taxed = count(($this->types)('tax_document'));
    $hour();

    expect($paid->receipt)->toHaveKey('payment_id')
        ->and($proforma['payments'])->toHaveCount(1)
        ->and($before)->toBe([0, 0])
        ->and($taxed)->toBe(1)
        ->and(count(($this->types)('final_invoice')))->toBe(1);
});

it('keeps the final invoice job waiting while the order is undecided, and issues it after the decision', function () {
    ($this->setUp)(['advance' => ['final_trigger' => 'on_full_payment']]);
    ($this->rules)('fakturoid');
    $receipt = ($this->proforma)();
    $this->fake->merchant()->bankTransfer($receipt['variable_symbol'], 121.00, '2026-12-08');
    ($this->conflict)();
    $this->s['inboundQueue']->enqueue($this->s['connection'], $receipt['proforma_id']);
    fakturoidWork($this->s, 10);
    $deadlines = new AdvanceDeadlines($this->s['advances'], $this->s['repo'], $this->s['reviews'], $this->s['inboundQueue'], $this->s['queue'], $this->s['settings'],
        $this->s['clock'], $this->s['issueIntents']);
    $queued = 0;

    for ($i = 0; $i < 10; $i++) {
        fakturoidTravel($this->fake, 3600);
        $queued += $deadlines->run()['finals'];
        fakturoidWork($this->s, 10);
    }

    $before = count(($this->types)('final_invoice'));
    $this->s['issuers']->assign(($this->identity)(), 'fakturoid', 'manager:1', 'ours');
    $deadlines->run();
    fakturoidWork($this->s, 10);

    expect([$before, $queued])->toBe([0, 10])
        ->and(count(($this->types)('final_invoice')))->toBe(1)
        ->and(DB::table('afina_jobs')->where('status', 'dead')->count())->toBe(0);
});

it('lets a payment that would make Fakturoid issue the final invoice wait for the decision, and posts it plain for another service\'s order', function (string $owner) {
    ($this->setUp)(['advance' => ['scenario' => 'final_on_payment']]);
    ($this->proforma)();
    ($this->conflict)();
    $waiting = ($this->pay)();
    $before = count(($this->types)('proforma')[0]['payments'] ?? []);
    $this->s['issuers']->assign(($this->identity)(), $owner, 'manager:1', 'decided');
    $after = ($this->pay)();

    expect([$waiting->kind, $waiting->code, $before])->toBe([DeliveryOutcome::PARKED, IssuerDecision::CONFLICT, 0])
        ->and($after->receipt)->toHaveKey('payment_id')
        ->and(($this->types)('proforma')[0]['payments'])->toHaveCount(1)
        ->and(($this->types)('proforma')[0]['related_id'] ?? null)->{$owner === 'fakturoid' ? 'toBeInt' : 'toBeNull'}();
})->with(['fakturoid', 'zoho']);

// ---- Two packages in one shop -----------------------------------------------------------------------------------

it('gives one shop with two packages one invoice per order, and issues an order given to it later', function () {
    $this->s['issuerRules']['rules'] = ['live' => [['match' => ['country' => 'CZ'], 'provider' => 'fakturoid'], ['match' => ['country' => 'DE'], 'provider' => 'zoho']]];
    $config = Container::getInstance()['config'];
    (new Consumers($this->s['settings'], fn () => $this->s['delivery']))->register($this->s['subscriptions'], $config, $this->s['connections']->all());
    $this->s['subscriptions']->register(new FakturoidOtherSubscriber($this->s, $this->zoho), '', 'live');
    $recipients = $config->get('cms.settings.aFina.minimisation.recipients');
    $config->set('cms.settings.aFina.minimisation.recipients', $recipients + ['zoho/payments.v1' => ['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW, 'mask' => []]]);
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', []));
    $work = fn () => (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $pay = fn (string $order, string $entity) => $this->s['publisher']->publish(PaymentEvents::captured('afina', $entity, '2026-12-08T09:30:00.000Z', new Money(12100, 'CZK'), 'final', 'card',
        'ch_' . $order, 'live', [new PaymentAllocation('shop', $order, 12100)], [], 'card', 'fact-' . $order, [], false, ['captured_at' => '2026-12-08T09:30:00.000Z']));
    ($this->order)();
    ($this->order)(['localId' => '1002', 'billing' => fakturoidAddress(['country' => 'DE'])]);
    ($this->order)(['localId' => '1003', 'billing' => fakturoidAddress(['country' => 'AT'])]);

    $pay('1001', '0192a4f0-7c1e-7d3a-9b1e-0000000000a1');
    $pay('1002', '0192a4f0-7c1e-7d3a-9b1e-0000000000a2');
    $pay('1003', '0192a4f0-7c1e-7d3a-9b1e-0000000000a3');
    $work();
    $custom = fn () => array_column(($this->types)('invoice'), 'custom_id');
    $first = [$custom(), $this->zoho->issued, DB::table('afina_deliveries')->orderBy('status')->pluck('status')->countBy()->all()];

    // The operator gives the order no rule matches to Fakturoid, and takes 1002 over after the other service's draft is gone.
    $this->s['issuers']->assign(($this->identity)('1003'), 'fakturoid', 'manager:1', 'our buyer');
    $this->zoho->holdings = [];
    fakturoidTravel($this->fake, 1200);
    $this->s['issuers']->assign(($this->identity)('1002'), 'fakturoid', 'manager:1', 'moved');
    $work();

    expect($first)->toBe([['evo:default:shop:order:1001'], ['1002'], ['parked' => 2, 'succeeded' => 4]])
        ->and($custom())->toEqualCanonicalizing(['evo:default:shop:order:1001', 'evo:default:shop:order:1002', 'evo:default:shop:order:1003'])
        ->and($this->zoho->issued)->toBe(['1002'])
        ->and(DB::table('afina_deliveries')->where('status', '!=', 'succeeded')->count())->toBe(0);
});
