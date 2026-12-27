<?php

// SPDX-License-Identifier: GPL-3.0-or-later

// The eMCP and Laravel MCP stand-ins of the aFina kernel's suite, so the real tool classes run. Once loaded, eMCP counts
// as installed for the rest of the process; the bare boot is checked in a fresh process (ProviderTest).
require_once FAKTUROID_AFINA_PATH . '/tests/Support/McpStubs.php';

use AfinaTests\Mcp\SchemaRecorder;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Inbound\PollJob;
use Elcreator\aFinaFakturoid\Inbound\PollRequests;
use Elcreator\aFinaFakturoid\Invoice\InvoiceActions;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Mcp\Operations;
use Elcreator\aFinaFakturoid\Mcp\ToolProvider;
use Elcreator\aFinaFakturoid\Mcp\Tools;
use Elcreator\aFinaFakturoid\Proforma\ProformaActions;
use Elcreator\aFinaFakturoid\Testing\FakeFakturoid;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

const FAKTUROID_MCP_MANAGER = 5;

/** Runs a tool class as eMCP would: handle() with the arguments. @return array{ok: bool, data: array<string, mixed>, json: string} */
function fakturoidMcpCall(string $class, array $args = []): array
{
    $response = (new $class())->handle(new Request($args));

    if ($response instanceof ResponseFactory) {
        return ['ok' => true, 'data' => $response->getStructuredContent(), 'json' => $response->responses()[0]->text];
    }

    expect($response->isError())->toBeTrue();

    return ['ok' => false, 'data' => json_decode($response->text, true), 'json' => $response->text];
}

/** The manager eMCP runs the call as (role 1 is Administrator). */
function fakturoidMcpAs(int $userId, array $permissions = [], int $role = 2): void
{
    FakturoidTestCore::$manager = $userId;
    FakturoidTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = $role;
}

beforeEach(function () {
    $app = fakturoidBoot();
    $this->fake = FakeFakturoid::seeded();
    fakturoidFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = fakturoidInbound($this->fake, ['invoice' => ['trigger' => 'manual', 'taxable_date' => 'issue_date'], 'proforma' => ['trigger' => 'manual']]);
    $this->log = fakturoidLogger();
    $app->instance('log', $this->log);

    foreach ([\Elcreator\aFinaFakturoid\Connections\FakturoidConnections::class => 'connections', \Elcreator\aFinaFakturoid\Inbound\Poller::class => 'poller',
        \Elcreator\aFinaFakturoid\Http\FakturoidClients::class => 'clients', \Elcreator\aFinaFakturoid\Review\ReviewQueue::class => 'reviews',
        PollRequests::class => 'pollRequests', ProformaActions::class => 'proformaActions'] as $class => $key) {
        $app->instance($class, $this->s[$key]);
    }

    // The invoice action logs through the container's logger, as on a site.
    $app->instance(InvoiceActions::class, new InvoiceActions($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['exporter'],
        $this->s['reviews'], $this->s['clock'], $this->log, $this->s['claims']));
    $app->instance(ProformaActions::class, new ProformaActions($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['proformas'],
        $this->s['reviews'], $this->s['issueIntents'], $this->log, $this->s['claims']));

    Compat::$missing = [];
    fakturoidMcpAs(FAKTUROID_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->order = fn () => $this->s['orders']->put(fakturoidOrder(['total' => 12100]));
    $this->posts = fn () => count($this->fake->calls('POST', 'accounts/*/invoices.json'));
    $this->documents = fn (string $type) => array_values(array_filter($this->fake->records('invoices', FakeFakturoid::ACCOUNT), static fn (array $i) => $i['document_type'] === $type));
    $this->secrets = [FakeFakturoid::CLIENT_SECRET, FakeFakturoid::REFRESH_TOKEN, 'Jana Example', 'jana@example.test'];
});

afterEach(function () {
    Compat::$missing = [];
    $_SESSION = [];
    FakturoidTestCore::$manager = 0;
    FakturoidTestCore::$permissions = [];
});

const FAKTUROID_MCP_TOOLS = [
    'fakturoid.status' => Tools\StatusTool::class,
    'fakturoid.invoice.issue' => Tools\InvoiceIssueTool::class,
    'fakturoid.proforma.issue' => Tools\ProformaIssueTool::class,
    'fakturoid.poll' => Tools\PollTool::class,
];

// ---- Definitions -----------------------------------------------------------------------------------------------

it('offers the four tools with their permissions, write marks and schemas', function () {
    $names = [];

    foreach (FAKTUROID_MCP_TOOLS as $name => $class) {
        $tool = new $class();
        $names[] = $tool->name();
        $write = $tool instanceof WritesSite;
        $schema = array_map(static fn ($field) => $field->spec, $tool->schema(new SchemaRecorder()));

        expect($tool->name())->toBe($name)
            ->and($class::permission())->toBe($write ? Permissions::MANAGE : Permissions::VIEW)
            ->and($tool instanceof DestructiveSite)->toBeFalse()
            ->and($tool->definitionRevision())->toBe(Operations::revision());

        foreach ($schema as $field => $spec) {
            expect($spec['description'] ?? '')->not->toBe('', "{$name}.{$field}")
                ->and($field)->not->toBeIn(['user', 'user_id', 'actor', 'actor_id']);
        }

        if ($write) {
            expect($schema['reason']['required'])->toBeFalse("{$name} reason is optional")
                ->and($tool->annotations()['destructiveHint'] ?? null)->toBeFalse();
        }
    }

    $issue = (new Tools\InvoiceIssueTool())->schema(new SchemaRecorder());

    expect(array_keys(FAKTUROID_MCP_TOOLS))->toBe($names)
        ->and((new Tools\StatusTool())->annotations())->toBe(['readOnlyHint' => true])
        ->and($issue['confirm']->spec['required'])->toBeTrue()
        ->and($issue['order']->spec['required'])->toBeTrue()
        ->and((new Tools\ProformaIssueTool())->schema(new SchemaRecorder())['confirm']->spec['required'])->toBeTrue()
        ->and((new Tools\PollTool())->schema(new SchemaRecorder()))->not->toHaveKey('confirm');
});

// ---- Registration ----------------------------------------------------------------------------------------------

function fakturoidMcpProvider(array $settings): array
{
    $app = Container::getInstance();
    $registry = new ToolRegistry();
    $app->instance(ToolRegistry::class, $registry);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => $settings, 'aFina' => ['mcp' => ['server' => 'content']]]]]));
    $provider = new aFinaFakturoidServiceProvider($app);
    $method = new ReflectionMethod($provider, 'registerMcpTools');
    $method->invoke($provider);

    return $registry->tools;
}

it('registers the tools on aFina\'s server, on mcp.server when set, and not when mcp.enabled is false', function () {
    $on = fakturoidMcpProvider([]);
    $other = fakturoidMcpProvider(['mcp' => ['enabled' => true, 'server' => 'shop']]);
    $off = fakturoidMcpProvider(['mcp' => ['enabled' => false]]);

    expect($on)->toBe(['content' => ToolProvider::TOOLS])
        ->and($other)->toBe(['shop' => ToolProvider::TOOLS])
        ->and($off)->toBe([])
        ->and(array_values(FAKTUROID_MCP_TOOLS))->toBe(ToolProvider::TOOLS);
});

it('registers nothing when the package is disabled, as boot() returns before the tools', function () {
    $app = Container::getInstance();
    $registry = new ToolRegistry();
    $app->instance(ToolRegistry::class, $registry);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => ['enabled' => false]]]]));

    (new aFinaFakturoidServiceProvider($app))->boot();

    expect($registry->tools)->toBe([]);
});

it('registers the tools from boot() when the package and mcp.enabled are on, and not when either is off', function () {
    $boot = function (array $settings): array {
        $app = Container::getInstance();
        $registry = new ToolRegistry();
        $app->instance(ToolRegistry::class, $registry);
        $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => $settings, 'aFina' => ['mcp' => ['server' => 'content']]]]]));
        (new aFinaFakturoidServiceProvider($app))->boot();

        return $registry->tools;
    };

    expect($boot(['enabled' => true]))->toBe(['content' => ToolProvider::TOOLS])
        ->and($boot(['enabled' => true, 'mcp' => ['enabled' => false]]))->toBe([])
        ->and($boot(['enabled' => false]))->toBe([]);
});

it('ships mcp.enabled on and mcp.server null in the defaults', function () {
    expect((require fakturoidPath('config/aFinaFakturoid.php'))['mcp'])->toBe(['enabled' => true, 'server' => null]);
});

// ---- fakturoid.status ------------------------------------------------------------------------------------------

it('answers the status of the connections from stored state, without a request to Fakturoid and without secrets', function () {
    ($this->order)();
    $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::TOTAL_MISMATCH, 'order:1001', ['buyer' => 'Jana Example']);
    $before = count($this->fake->calls('GET', '*'));

    $result = fakturoidMcpCall(Tools\StatusTool::class);
    $one = fakturoidMcpCall(Tools\StatusTool::class, ['connection' => FakeFakturoid::ACCOUNT]);
    $none = fakturoidMcpCall(Tools\StatusTool::class, ['connection' => 'nothing-here']);
    $row = $result['data']['connections'][0];

    expect($result['ok'])->toBeTrue()
        ->and($result['data']['enabled'])->toBeTrue()
        ->and($row)->toHaveKeys(['id', 'account', 'environment', 'status', 'plan', 'quota', 'polling', 'deliveries', 'open_reviews'])
        ->and($row['id'])->toBe($this->s['connection']->id())
        ->and($row['account'])->toBe(FakeFakturoid::ACCOUNT)
        ->and($row['quota'])->toHaveKeys(['month', 'used', 'limit', 'share', 'orders_left'])
        ->and($row['polling'])->toHaveKeys(['local', 'interval_minutes', 'due'])
        ->and($row['open_reviews'])->toBe(['total' => 1, 'by_code' => [ReviewRequired::TOTAL_MISMATCH => 1]])
        ->and($one['data']['connections'])->toHaveCount(1)
        ->and($none['ok'])->toBeFalse()
        ->and($none['data']['error'])->toBe('not_found')
        ->and(count($this->fake->calls('GET', '*')))->toBe($before);

    foreach ($this->secrets as $secret) {
        expect($result['json'])->not->toContain($secret);
    }
});

it('refuses the status without the view permission and without a manager', function () {
    fakturoidMcpAs(FAKTUROID_MCP_MANAGER, []);
    $noPermission = fakturoidMcpCall(Tools\StatusTool::class);
    fakturoidMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);
    $noManager = fakturoidMcpCall(Tools\StatusTool::class);

    expect($noPermission['ok'])->toBeFalse()
        ->and($noPermission['data']['error'])->toBe('forbidden')
        ->and($noManager['ok'])->toBeFalse()
        ->and($noManager['data']['error'])->toBe('forbidden');
});

// ---- fakturoid.invoice.issue and fakturoid.proforma.issue --------------------------------------------------------

it('issues the invoice without a reason, logs the reason as null with the actor mcp:<id>, and issues once', function () {
    ($this->order)();

    $first = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]);
    $again = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]);
    $invoice = ($this->documents)('invoice')[0];

    // The buyer's public link is a secret no tool answers or logs.
    expect($invoice['public_html_url'])->toContain('fake-token-')
        ->and((string) json_encode([$first, $again, $this->log->records, fakturoidMcpCall(Tools\StatusTool::class, ['order' => '1001'])]))->not->toContain('fake-token-');
    $context = $this->log->records[0]['context'];

    expect($first['ok'])->toBeTrue()
        ->and($first['data'])->toMatchArray(['order' => '1001', 'invoice_id' => $invoice['id'], 'number' => $invoice['number'], 'connection_id' => $this->s['connection']->id(), 'reviews' => []])
        ->and($again['ok'])->toBeTrue()
        ->and($again['data']['invoice_id'])->toBe($invoice['id'])
        ->and(($this->documents)('invoice'))->toHaveCount(1)
        ->and(($this->posts)())->toBe(1)
        ->and($context)->toMatchArray(['actor' => 'mcp:' . FAKTUROID_MCP_MANAGER, 'reason' => null])
        ->and(DB::table(IssueIntents::TABLE)->where('document_type', 'invoice')->value('actor'))->toBe('mcp:' . FAKTUROID_MCP_MANAGER);

    foreach ($this->secrets as $secret) {
        expect($first['json'])->not->toContain($secret);
    }
});

it('logs the reason of an invoice when the owner gave one, and treats a blank one as none', function () {
    ($this->order)();

    fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true, 'reason' => '   ']);
    fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true, 'reason' => 'Paid in cash']);

    expect($this->log->records[0]['context']['reason'])->toBeNull()
        ->and($this->log->records[1]['context']['reason'])->toBe('Paid in cash');
});

it('issues the proforma without a reason and keeps the actor on its intent', function () {
    ($this->order)();

    $first = fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true]);
    $again = fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true, 'reason' => 'Customer asked']);
    $proforma = ($this->documents)('proforma')[0];

    expect($first['ok'])->toBeTrue()
        ->and($first['data'])->toMatchArray(['order' => '1001', 'proforma_id' => $proforma['id'], 'number' => $proforma['number']])
        ->and($again['ok'])->toBeTrue()
        ->and(($this->documents)('proforma'))->toHaveCount(1)
        ->and(DB::table(IssueIntents::TABLE)->value('actor'))->toBe('mcp:' . FAKTUROID_MCP_MANAGER)
        ->and($this->log->records[0]['context'])->toMatchArray(['actor' => 'mcp:' . FAKTUROID_MCP_MANAGER, 'reason' => null])
        ->and($this->log->records[1]['context']['reason'])->toBe('Customer asked');

    foreach ($this->secrets as $secret) {
        expect($first['json'])->not->toContain($secret);
    }
});

it('shares the keys with the console: a console issue then the tool, and the tool then the console, issue once', function () {
    ($this->order)();
    $invoice = fn () => fakturoidRun(new \Elcreator\aFinaFakturoid\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'by hand'], $this->s['invoiceActions']);

    [$consoleCode] = $invoice();
    $tool = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]);

    expect($consoleCode)->toBe(0)
        ->and($tool['ok'])->toBeTrue()
        ->and(($this->documents)('invoice'))->toHaveCount(1)
        ->and(($this->posts)())->toBe(1);

    // A second order: the tool first, then the console.
    $this->s['orders']->put(fakturoidOrder(['localId' => '1002', 'total' => 12100]));
    $tool = fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1002', 'confirm' => true]);
    [$consoleCode] = fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ProformaCommand(), ['order' => '1002', '--reason' => 'by hand'], $this->s['proformaActions']);

    expect($tool['ok'])->toBeTrue()
        ->and($consoleCode)->toBe(0)
        ->and(($this->documents)('proforma'))->toHaveCount(1);
});

it('refuses an issue without the manage permission, without a manager and without confirm, with nothing sent', function (string $class) {
    ($this->order)();

    fakturoidMcpAs(FAKTUROID_MCP_MANAGER, [Permissions::VIEW]);
    $viewOnly = fakturoidMcpCall($class, ['order' => '1001', 'confirm' => true]);
    fakturoidMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);
    $noManager = fakturoidMcpCall($class, ['order' => '1001', 'confirm' => true]);
    fakturoidMcpAs(FAKTUROID_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $noConfirm = fakturoidMcpCall($class, ['order' => '1001']);
    $falseConfirm = fakturoidMcpCall($class, ['order' => '1001', 'confirm' => false, 'reason' => 'x']);
    $noOrder = fakturoidMcpCall($class, ['confirm' => true]);

    expect($viewOnly['data']['error'])->toBe('forbidden')
        ->and($noManager['data']['error'])->toBe('forbidden')
        ->and($noConfirm['data']['error'])->toBe('invalid')
        ->and($noConfirm['data']['message'])->toContain('confirm=true')
        ->and($falseConfirm['data']['error'])->toBe('invalid')
        ->and($noOrder['data']['error'])->toBe('invalid')
        ->and(($this->posts)())->toBe(0)
        ->and(DB::table(IssueIntents::TABLE)->count())->toBe(0);
})->with([Tools\InvoiceIssueTool::class, Tools\ProformaIssueTool::class]);

it('refuses a write on an eMCP that cannot gate writes', function () {
    ($this->order)();
    Compat::$missing = ['WritesSite'];

    $result = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]);

    expect($result['ok'])->toBeFalse()
        ->and($result['data']['error'])->toBe('refused')
        ->and(($this->posts)())->toBe(0);
});

it('answers a refusal with its code and remedy, without the exception text', function () {
    $this->s = fakturoidInbound($this->fake, ['proforma' => ['trigger' => 'off']]);
    $app = Container::getInstance();
    $app->instance(ProformaActions::class, $this->s['proformaActions']);
    ($this->order)();

    $result = fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true]);

    expect($result['ok'])->toBeFalse()
        ->and($result['data']['error'])->toBe('refused')
        ->and($result['data']['code'])->toBe('PROFORMA_DISABLED')
        ->and($result['data']['message'])->toContain('PROFORMA_DISABLED')->toContain('Set proforma.trigger to manual or on_order');
});

it('refuses to issue an order another invoicing service has, in the tool and in the console, with the remedy', function () {
    require_once __DIR__ . '/../issuers.php';
    fakturoidSecondIssuer($this->s);
    $this->s['issuerRules']['rules'] = ['live' => [['provider' => 'zoho']]];
    ($this->order)();

    $tools = [fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]), fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true])];
    $console = [fakturoidRun(new \Elcreator\aFinaFakturoid\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'by hand'], $this->s['invoiceActions']),
        fakturoidRun(new \Elcreator\aFinaFakturoid\Console\ProformaCommand(), ['order' => '1001', '--reason' => 'by hand'], $this->s['proformaActions'])];

    foreach ($tools as $tool) {
        expect($tool['ok'])->toBeFalse()->and($tool['json'])->toContain('OTHER_ISSUER');
    }

    foreach ($console as [$code, $out]) {
        expect($code)->not->toBe(0)->and($out)->toContain('OTHER_ISSUER');
    }

    expect(($this->posts)())->toBe(0);
});

it('answers a review the order raises as a conflict with its code, and an unknown order as a refusal', function () {
    // An order with a proforma that may exist gets no invoice: review PROFORMA_OPEN.
    ($this->order)();
    fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true]);

    $review = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '1001', 'confirm' => true]);
    $unknown = fakturoidMcpCall(Tools\InvoiceIssueTool::class, ['order' => '9999', 'confirm' => true]);

    expect($review['ok'])->toBeFalse()
        ->and($review['data']['error'])->toBe('afina.conflict')
        ->and($review['data']['code'])->toBe(ReviewRequired::PROFORMA_OPEN)
        // The proforma exists, so the answer must not say that no document does.
        ->and($review['json'])->not->toContain('Nothing was issued')
        ->and($review['json'])->toContain('may already exist in Fakturoid')
        ->and($unknown['ok'])->toBeFalse()
        ->and(($this->documents)('invoice'))->toBe([]);
});

it('does not claim a review for a proforma ambiguity raised before a connection was chosen', function () {
    ($this->order)();
    fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true]);
    $row = (array) DB::table(IssueIntents::TABLE)->first();
    unset($row['id']);
    DB::table(IssueIntents::TABLE)->insert(['order_source' => 'shop-b', 'operation_key' => 'other-key', 'custom_id' => 'evo:default:shop-b:order:1001:proforma'] + $row);
    DB::table(IssueIntents::TABLE)->where('order_source', '!=', 'shop-b')->update(['order_source' => 'shop-a']);

    $out = fakturoidMcpCall(Tools\ProformaIssueTool::class, ['order' => '1001', 'confirm' => true]);

    expect($out['ok'])->toBeFalse()
        ->and($out['data']['code'])->toBe(ReviewRequired::PROFORMA_AMBIGUOUS)
        ->and($out['json'])->toContain('no review item was raised')
        ->and($out['json'])->not->toContain('Nothing was issued')
        ->and($out['json'])->not->toContain('closes it');
});

// ---- fakturoid.poll --------------------------------------------------------------------------------------------

it('queues a poll now with the same job as the console, logs the actor, and queues once for the same minute', function () {
    $first = fakturoidMcpCall(Tools\PollTool::class);
    $again = fakturoidMcpCall(Tools\PollTool::class, ['connection' => FakeFakturoid::ACCOUNT, 'reason' => 'after a Fakturoid outage']);
    $jobs = DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count();

    expect($first['ok'])->toBeTrue()
        ->and($first['data'])->toBe(['queued' => 1, 'now' => true])
        ->and($again['data']['queued'])->toBe(1)
        ->and($jobs)->toBe(1)
        ->and($this->log->records[0]['context'])->toMatchArray(['actor' => 'mcp:' . FAKTUROID_MCP_MANAGER, 'reason' => null])
        ->and($this->log->records[1]['context']['reason'])->toBe('after a Fakturoid outage');
});

it('queues only the due connections with now=false, and refuses an unknown connection', function () {
    $this->s['checkpoints']->locked(\Elcreator\aFinaFakturoid\Inbound\Poller::scope($this->s['connection']), fn ($c) => ['next_at' => '2026-12-08T11:00:00Z'] + $c->cursor);

    $notDue = fakturoidMcpCall(Tools\PollTool::class, ['now' => false]);
    $unknown = fakturoidMcpCall(Tools\PollTool::class, ['connection' => 'nothing-here']);

    expect($notDue['data'])->toBe(['queued' => 0, 'now' => false])
        ->and($unknown['ok'])->toBeFalse()
        ->and($unknown['data']['error'])->toBe('not_found');
});

it('refuses a poll without the manage permission', function () {
    fakturoidMcpAs(FAKTUROID_MCP_MANAGER, [Permissions::VIEW]);

    $result = fakturoidMcpCall(Tools\PollTool::class);

    expect($result['data']['error'])->toBe('forbidden')
        ->and(DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count())->toBe(0);
});

it('counts every open review in the status, not only the first page', function () {
    ($this->order)();

    for ($i = 1; $i <= 501; $i++) {
        $this->s['reviews']->raise($this->s['connection']->id(), 'live', ReviewRequired::TOTAL_MISMATCH, 'order:' . (2000 + $i));
    }

    $row = fakturoidMcpCall(Tools\StatusTool::class)['data']['connections'][0];

    expect($row['open_reviews'])->toBe(['total' => 501, 'by_code' => [ReviewRequired::TOTAL_MISMATCH => 501]]);
});
