<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `fakturoid`. */

function fakturoidPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** @return list<string> sorted migration files of aFina (kernel) or this package */
function fakturoidMigrations(string $package = 'aFinaFakturoid'): array
{
    $dir = $package === 'aFina' ? FAKTUROID_AFINA_PATH . '/database/migrations' : fakturoidPath('database/migrations');
    $files = glob($dir . '/*.php') ?: [];
    sort($files);

    return $files;
}

/** A fresh container with in-memory SQLite; `$migrate` runs the kernel's and the package's real migrations. */
function fakturoidBoot(bool $migrate = true): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    // As Laravel's DatabaseServiceProvider does on a site: after-commit callbacks inside a caller's transaction.
    $capsule->getConnection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    FakturoidTestCore::$config = [];
    FakturoidTestCore::$manager = 0;
    FakturoidTestCore::$permissions = [];
    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    Carbon::setTestNow();

    if ($migrate) {
        // Each require compiles the file's anonymous class again and keeps it: one instance per file keeps the suite's memory flat.
        static $migrations = [];

        foreach ([...fakturoidMigrations('aFina'), ...fakturoidMigrations()] as $file) {
            ($migrations[$file] ??= require $file)->up();
        }
    }

    return $container;
}

/** The package defaults, as merged under `cms.settings.aFinaFakturoid`. */
function fakturoidPackage(array $override = []): array
{
    return array_replace_recursive(require fakturoidPath('config/aFinaFakturoid.php'), $override);
}

/** @return list<string> package files with one of the extensions, relative, outside vendor/tmp/.git */
function fakturoidFiles(array $extensions): array
{
    $root = str_replace('\\', '/', fakturoidPath());
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);

        if (in_array($file->getExtension(), $extensions, true) && !preg_match('~^(vendor|tmp|\.git|\.phpunit\.cache)/~', $relative)) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
}

function fakturoidRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** A fresh empty directory under the suite's temp root. */
function fakturoidTempDir(string $name): string
{
    $dir = FAKTUROID_TEST_ROOT . '/' . $name . '-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0775, true);

    return $dir;
}

/** A PSR-3 logger that keeps its records for assertions. */
function fakturoidLogger(): \Psr\Log\AbstractLogger
{
    return new class () extends \Psr\Log\AbstractLogger {
        /** @var list<array{level: string, message: string, context: array}> */
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };
}

/** Runs `$call` and returns what it threw (failing the test if it threw nothing). */
function fakturoidCatch(callable $call): \Throwable
{
    try {
        $call();
    } catch (\Throwable $e) {
        return $e;
    }

    throw new \RuntimeException('Expected an exception, none was thrown.');
}

// ---- Source guard (spec §3.3) --------------------------------------------------------------------------------

/** Kernel permission names that may appear in src/; any other `afina_*` name is a kernel table. */
const FAKTUROID_ALLOWED_AFINA_NAMES = ['afina_view', 'afina_manage'];

/**
 * Every guard violation in the PHP files under `$dir`, as "file: rule: match".
 *
 * @return list<string>
 */
function fakturoidGuardViolations(string $dir): array
{
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $name = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $dir)) + 1);

        foreach (fakturoidGuardSource((string) file_get_contents($file->getPathname())) as $violation) {
            $found[] = $name . ': ' . $violation;
        }
    }

    return $found;
}

/** @return list<string> "rule: match" for one PHP source */
function fakturoidGuardSource(string $source): array
{
    $found = [];

    if (preg_match_all('/seiger|scommerce/i', $source, $m)) {
        foreach ($m[0] as $match) {
            $found[] = 'shop package: ' . $match;
        }
    }

    if (preg_match_all('/(?<![A-Za-z0-9_])(sOrder|sCart|sCheckout)(?![A-Za-z0-9_])/', $source, $m)) {
        foreach ($m[0] as $match) {
            $found[] = 'shop class: ' . $match;
        }
    }

    // Shop tables count only inside string literals, where a query would name them.
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
            && preg_match_all('/(?<![\w.])s_[a-z_]+/', $token[1], $m)) {
            foreach ($m[0] as $match) {
                $found[] = 'shop table: ' . $match;
            }
        }
    }

    // A table name stands alone; codes such as AFINA_TOO_OLD or error_afina_x do not count.
    if (preg_match_all('/(?<![\w.])afina_[a-z0-9_]+/', $source, $m)) {
        foreach (array_diff($m[0], FAKTUROID_ALLOWED_AFINA_NAMES) as $match) {
            $found[] = 'kernel table: ' . $match;
        }
    }

    return $found;
}

/**
 * Shop packages in the package lists of a composer.json.
 *
 * @return list<string>
 */
function fakturoidComposerViolations(array $composer): array
{
    $found = [];

    foreach (['require', 'require-dev', 'suggest'] as $section) {
        foreach (array_keys((array) ($composer[$section] ?? [])) as $package) {
            if (preg_match('~^seiger/|scommerce~i', (string) $package) === 1) {
                $found[] = $section . ': ' . $package;
            }
        }
    }

    return $found;
}

// ---- Fake Fakturoid and the client ---------------------------------------------------------------------------

/** The technical contact the suite's connections carry (the User-Agent email). */
const FAKTUROID_TEST_CONTACT = 'tech@example.test';

/** A client factory whose app.fakturoid.cz is served by `$fake`; any other request fails the test. */
function fakturoidHttp(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake): \Illuminate\Http\Client\Factory
{
    $http = new \Illuminate\Http\Client\Factory();
    $fake->install($http);
    $http->preventStrayRequests();

    return $http;
}

/** Client config for the seeded paid account; `$connection` and `$package` override settings. */
function fakturoidClientConfig(array $connection = [], array $package = [], string $environment = 'live', array $secrets = []): \Elcreator\aFinaFakturoid\Http\ClientConfig
{
    return \Elcreator\aFinaFakturoid\Http\ClientConfig::fromArray(fakturoidPackage($package), $connection + [
        'account_slug' => \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::ACCOUNT,
        'contact_email' => FAKTUROID_TEST_CONTACT,
    ], $environment, $secrets);
}

/** A sleeper that records what it was asked and advances the fake's clock instead of sleeping. */
function fakturoidSleeper(?\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake = null): \Elcreator\aFinaFakturoid\Support\Sleeper
{
    return new class ($fake) implements \Elcreator\aFinaFakturoid\Support\Sleeper {
        /** @var list<int> */
        public array $slept = [];

        public function __construct(private readonly ?\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake)
        {
        }

        public function sleep(int $seconds): void
        {
            $this->slept[] = $seconds;
            $this->fake?->advance($seconds);
        }
    };
}

/**
 * A FakturoidClient on the fake's clock with a recording sleeper and logger. Tokens come from the fake's
 * oauth/token unless `$tokens` is given.
 *
 * @return array{client: \Elcreator\aFinaFakturoid\Http\FakturoidClient, sleeper: object, logger: \Psr\Log\AbstractLogger, tokens: \Elcreator\aFinaFakturoid\Http\TokenProvider}
 */
function fakturoidClient(
    \Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake,
    ?\Illuminate\Http\Client\Factory $http = null,
    ?\Elcreator\aFinaFakturoid\Http\ClientConfig $config = null,
    ?\Elcreator\aFinaFakturoid\Http\TokenProvider $tokens = null,
): array {
    $http ??= fakturoidHttp($fake);
    $config ??= fakturoidClientConfig();
    $tokens ??= new \Elcreator\aFinaFakturoid\Testing\FakeRefreshTokens($http, $config->userAgent, $config->baseUrl);
    $sleeper = fakturoidSleeper($fake);
    $logger = fakturoidLogger();
    $client = new \Elcreator\aFinaFakturoid\Http\FakturoidClient($config, $tokens, $http, $logger, new \Elcreator\aFinaFakturoid\Support\Clock(fn () => $fake->now()), $sleeper);

    return ['client' => $client, 'sleeper' => $sleeper, 'logger' => $logger, 'tokens' => $tokens];
}

/** A subject on the fake's paid account, created through the API engine; returns its id. */
function fakturoidSubject(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, array $body = [], string $slug = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::ACCOUNT): int
{
    $response = $fake->handle('POST', "https://app.fakturoid.cz/api/v3/accounts/{$slug}/subjects.json", fakturoidFakeHeaders($fake), (string) json_encode($body + ['name' => 'Jana Example', 'email' => 'jana@example.test']));

    return (int) ($response->data()['id'] ?? 0);
}

/** Headers of a well-formed request to the fake engine, with a fresh token. */
function fakturoidFakeHeaders(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake): array
{
    return ['User-Agent' => 'aFinaFakturoid (' . FAKTUROID_TEST_CONTACT . ')', 'Authorization' => 'Bearer ' . $fake->issueToken(), 'Content-Type' => 'application/json'];
}

/** A minimal valid invoice body for `$subjectId`. */
function fakturoidInvoiceBody(int $subjectId, array $override = []): array
{
    return $override + [
        'subject_id' => $subjectId,
        'custom_id' => 'evo:default:shop:order:813',
        'lines' => [['name' => 'Water filter', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 21]],
    ];
}

// ---- Connections (FK02) --------------------------------------------------------------------------------------

/** Freezes the fake's clock and the kernel's (Carbon) at the same instant. */
function fakturoidFreeze(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, string $at): void
{
    $fake->freeze($at);
    Carbon::setTestNow(Carbon::instance($fake->now()));
}

/** OrderUpdated of the suite's order, as orders.v1 delivers it. */
function fakturoidOrderUpdated(string $at = '2026-12-09T09:00:00.000Z'): \Elcreator\aFina\Events\IntegrationEvent
{
    return new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, 'shop', 'order', '1001', null, $at, $at,
        \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']);
}

/** Moves both clocks on. */
function fakturoidTravel(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, int $seconds): void
{
    $fake->advance($seconds);
    Carbon::setTestNow(Carbon::instance($fake->now()));
}

/**
 * The package's connection services on the current container (fakturoidBoot() first), with `$fake` as Fakturoid
 * and its clock as the package's: repository, sources with the Fakturoid kind, the kernel's ConnectionManager,
 * clients, quota, snapshots, finder, logger and HTTP factory.
 *
 * @return array{repo: ConnectionRepository, sources: \Elcreator\aFina\Connections\ConnectionSources, manager: \Elcreator\aFina\Connections\ConnectionManager, clients: \Elcreator\aFinaFakturoid\Http\FakturoidClients, quota: \Elcreator\aFinaFakturoid\Quota\QuotaBudget, snapshots: \Elcreator\aFinaFakturoid\Account\AccountSnapshots, connections: \Elcreator\aFinaFakturoid\Connections\FakturoidConnections, logger: \Psr\Log\AbstractLogger, http: \Illuminate\Http\Client\Factory, settings: \Elcreator\aFinaFakturoid\Support\Settings}
 */
function fakturoidServices(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, array $package = [], ?\Illuminate\Http\Client\Factory $http = null): array
{
    $app = Container::getInstance();
    $http ??= fakturoidHttp($fake);
    $settings = new \Elcreator\aFinaFakturoid\Support\Settings(fakturoidPackage($package));
    $repo = $app->make(ConnectionRepository::class);
    $quota = new \Elcreator\aFinaFakturoid\Quota\QuotaBudget($settings, new \Elcreator\aFinaFakturoid\Support\Clock(fn () => $fake->now()));
    $snapshots = new \Elcreator\aFinaFakturoid\Account\AccountSnapshots($repo, $quota);
    $logger = fakturoidLogger();
    $clients = new \Elcreator\aFinaFakturoid\Http\FakturoidClients($repo, $http, $settings, $quota, $snapshots, $logger, fakturoidSleeper($fake));
    $sources = new \Elcreator\aFina\Connections\ConnectionSources();
    $sources->add(new \Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource(static fn () => $clients));
    $manager = new \Elcreator\aFina\Connections\ConnectionManager($repo, $sources);
    $connections = new \Elcreator\aFinaFakturoid\Connections\FakturoidConnections($repo);

    $app->instance(\Elcreator\aFina\Connections\ConnectionSources::class, $sources);
    $app->instance(\Elcreator\aFina\Connections\ConnectionManager::class, $manager);
    // The kernel's OAuth connect and tokens, as aFina binds them, with the fake behind the HTTP factory.
    $app->bind(\Elcreator\aFina\Connections\OAuth\OAuthClient::class, static fn () => new \Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient($http));
    $app->singleton(\Elcreator\aFina\Connections\OAuth\OAuthStates::class);
    $app->bind(\Elcreator\aFina\Connections\OAuth\OAuthConnect::class, static fn ($app) => new \Elcreator\aFina\Connections\OAuth\OAuthConnect(
        $repo,
        $manager,
        $app->make(\Elcreator\aFina\Connections\OAuth\OAuthStates::class),
        $app->make(\Elcreator\aFina\Connections\OAuth\OAuthClient::class),
        $logger,
    ));
    $app->instance(\Elcreator\aFinaFakturoid\Http\FakturoidClients::class, $clients);
    $app->instance(\Elcreator\aFinaFakturoid\Connections\FakturoidConnections::class, $connections);

    return compact('repo', 'sources', 'manager', 'clients', 'quota', 'snapshots', 'connections', 'logger', 'http', 'settings');
}

/** The seeded client's credentials. */
function fakturoidSecrets(): array
{
    return ['client_id' => \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::CLIENT_ID, 'client_secret' => \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::CLIENT_SECRET];
}

/**
 * A connection created through the kernel's ConnectionManager (checked once: `pending_auth`, not connected). With an
 * OAuth app among the credentials and `$connect`, it is then connected with the fake's seeded refresh grant, as the
 * callback would store it, and checked again.
 */
function fakturoidConnection(array $services, array $config = [], ?array $credentials = null, string $environment = 'live', ?string $accountKey = null, bool $connect = true): \Elcreator\aFina\Connections\Connection
{
    $config += ['account_slug' => \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::ACCOUNT, 'contact_email' => FAKTUROID_TEST_CONTACT];
    $credentials ??= fakturoidSecrets();
    $connection = $services['manager']->create('fakturoid', '', $environment, $accountKey ?? (string) $config['account_slug'], $config, $credentials)->connection;

    if (!$connect || ($credentials['client_id'] ?? '') === '' || ($credentials['client_secret'] ?? '') === '') {
        return $connection;
    }

    fakturoidGrant($services, $connection, (string) $credentials['client_id']);

    return $services['manager']->test($connection->id())->connection;
}

/** Stores a refresh grant on the connection where the kernel's OAuth connect keeps it (no access token yet). */
function fakturoidGrant(array $services, \Elcreator\aFina\Connections\Connection $connection, string $clientId = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::CLIENT_ID, string $refreshToken = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::REFRESH_TOKEN): void
{
    $repo = $services['repo'];
    $repo->withLock($connection->id(), static fn ($c) => $repo->replaceOAuthCredentials($c->id(), [
        \Elcreator\aFina\Connections\OAuth\OAuthCredentials::REFRESH_TOKEN => $refreshToken,
        \Elcreator\aFina\Connections\OAuth\OAuthCredentials::GRANT_CLIENT => \Elcreator\aFina\Connections\OAuth\OAuthCredentials::clientHash($clientId),
    ]));
}

/** Runs a console command with its services and answers [exit code, output]. */
function fakturoidRun(\Illuminate\Console\Command $command, array $input, object ...$services): array
{
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $args = new \Symfony\Component\Console\Input\ArrayInput($input, $command->getDefinition());
    $command->setInput($args);
    $command->setOutput(new \Illuminate\Console\OutputStyle($args, $output));

    return [$command->handle(...$services), trim($output->fetch())];
}

// ---- Orders, subjects and mappings (FK03) --------------------------------------------------------------------

/** The order source of the suite's snapshots. */
const FAKTUROID_TEST_SOURCE = 'shop';

/** A buyer of a snapshot: a person unless `company`, `companyId` or `vatId` is given. */
function fakturoidCustomer(array $o = []): \Elcreator\aFina\Commerce\OrderCustomer
{
    $company = isset($o['company']) || isset($o['companyId']) || isset($o['vatId']);

    return new \Elcreator\aFina\Commerce\OrderCustomer(
        $o['type'] ?? ($company ? 'company' : 'person'),
        array_key_exists('name', $o) ? $o['name'] : 'Jana Example',
        $o['company'] ?? null,
        $o['vatId'] ?? null,
        null,
        array_key_exists('email', $o) ? $o['email'] : 'jana@example.test',
        $o['phone'] ?? null,
        $o['companyId'] ?? null,
        $o['taxId'] ?? null,
    );
}

/** A billing address; `country` null leaves only `countryText`. */
function fakturoidAddress(array $o = []): \Elcreator\aFina\Commerce\PostalAddress
{
    return new \Elcreator\aFina\Commerce\PostalAddress(
        $o['name'] ?? null,
        $o['company'] ?? null,
        $o['line1'] ?? 'Ukázková 1',
        $o['line2'] ?? null,
        $o['city'] ?? 'Praha',
        $o['postcode'] ?? '11000',
        null,
        array_key_exists('country', $o) ? $o['country'] : 'CZ',
        $o['countryText'] ?? null,
    );
}

/**
 * One order line: 1 × 100.00 CZK at 21 %, prices without VAT. Keys: lineKey, sku, productSku, variantSku, name,
 * currency, quantity, unit (minor), taxRate, taxCode, pricesIncludeTax, discount, net, gross (minor; null: absent).
 */
function fakturoidLine(array $o = []): \Elcreator\aFina\Commerce\OrderLine
{
    $currency = $o['currency'] ?? 'CZK';
    $money = static fn (?int $minor) => $minor === null ? null : new \Elcreator\aFina\Events\Money($minor, $currency);
    $unit = $money($o['unit'] ?? 10000);

    return new \Elcreator\aFina\Commerce\OrderLine(
        $o['lineKey'] ?? 'l1', 1, 0, $o['sku'] ?? 'FLT-100', $o['productSku'] ?? ($o['sku'] ?? 'FLT-100'), $o['name'] ?? 'Water filter', $o['quantity'] ?? '1',
        $unit, $unit, true, true, array_key_exists('taxRate', $o) ? $o['taxRate'] : '21', $o['taxCode'] ?? null, null,
        array_key_exists('pricesIncludeTax', $o) ? $o['pricesIncludeTax'] : false, $money($o['discount'] ?? null), $o['variantSku'] ?? null,
        $money($o['net'] ?? null), $money($o['gross'] ?? null),
    );
}

/**
 * An order snapshot of the suite's source. Keys: localId, environment, customerId, guestIdentity, currency, lang,
 * domain, customer (OrderCustomer|null), billing (PostalAddress|null), lines, paymentMethod, total (minor), totals
 * (OrderTotals|null), deliveryRequired, shipping (array), createdAt, status, deleted.
 */
function fakturoidOrder(array $o = []): \Elcreator\aFina\Commerce\OrderSnapshot
{
    $currency = $o['currency'] ?? 'CZK';

    return new \Elcreator\aFina\Commerce\OrderSnapshot(
        $o['source'] ?? FAKTUROID_TEST_SOURCE,
        (string) ($o['localId'] ?? '1001'),
        null,
        1,
        $o['environment'] ?? 'live',
        array_key_exists('customerId', $o) ? $o['customerId'] : '42',
        $o['guestIdentity'] ?? null,
        [],
        $o['shipping'] ?? [],
        $o['status'] ?? 1,
        1,
        $o['createdAt'] ?? '2026-12-08T09:00:00Z',
        '2026-12-08T09:00:00Z',
        $currency,
        new \Elcreator\aFina\Events\Money($o['total'] ?? 10000, $currency),
        $o['lines'] ?? [fakturoidLine(['currency' => $currency])],
        $o['deleted'] ?? false,
        $o['reference'] ?? 'DEMO-1001',
        $o['totals'] ?? null,
        array_key_exists('customer', $o) ? $o['customer'] : fakturoidCustomer(),
        array_key_exists('billing', $o) ? $o['billing'] : fakturoidAddress(),
        array_key_exists('deliveryRequired', $o) ? $o['deliveryRequired'] : true,
        $o['paymentSchedule'] ?? null,
        null,
        $o['lang'] ?? null,
        $o['domain'] ?? null,
        $o['paymentMethod'] ?? null,
    );
}

/** Saves a mapping of `$connection` as the operator would (no check: the kernel stores values as typed). */
function fakturoidMapping(\Elcreator\aFina\Connections\Connection $connection, string $domain, string $key, mixed $value, string $managedBy = 'local'): \Elcreator\aFina\Mappings\MappingValue
{
    $repo = new \Elcreator\aFina\Mappings\MappingRepository();
    $current = $repo->getExact(new \Elcreator\aFina\Mappings\MappingQuery($domain, $key, $connection->id(), $connection->environment()));

    return $repo->put(new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $connection->id(), $connection->environment(), '', $current?->revision, $managedBy));
}

// ---- Issuing invoices and payments (FK05) ---------------------------------------------------------------------

/** An order port over an array of snapshots, keyed by local id. */
final class FakturoidTestOrders implements \Elcreator\aFina\Commerce\OrderProviderInterface
{
    /** @var array<string, \Elcreator\aFina\Commerce\OrderSnapshot> */
    public array $orders = [];

    public function put(\Elcreator\aFina\Commerce\OrderSnapshot $order): \Elcreator\aFina\Commerce\OrderSnapshot
    {
        return $this->orders[$order->localId] = $order;
    }

    public function get(string $localId): \Elcreator\aFina\Commerce\OrderSnapshot
    {
        return $this->orders[$localId] ?? throw new \Elcreator\aFina\Commerce\NotFoundException("Order {$localId} not found.");
    }
}

/**
 * Everything FK05 needs on the current container (fakturoidBoot() first): the connection services, the kernel's
 * documents on temporary disks, its outbox, task queue and Finance-less payment queries, an order port, and the
 * package's exporter and delivery with the fake's clock. `finance` replaces the order's Finance payments.
 *
 * @return array<string, mixed>
 */
function fakturoidExport(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, array $package = [], string $slug = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::ACCOUNT, string $environment = 'live'): array
{
    $app = Container::getInstance();
    $s = fakturoidServices($fake, $package);
    $s['connection'] = $s['repo']->find('fakturoid', $slug, $environment) ?? fakturoidConnection($s, ['account_slug' => $slug], null, $environment);
    $s['client'] = $s['clients']->forConnection($s['connection']);

    $root = fakturoidTempDir('disks');
    $app['config']->set('filesystems.disks', [
        'storage' => ['driver' => 'local', 'root' => $root . '/storage'],
        'public' => ['driver' => 'local', 'root' => $root . '/public', 'visibility' => 'public', 'url' => '/assets'],
    ]);
    $app->instance('filesystem', new \Illuminate\Filesystem\FilesystemManager($app));
    $documents = (require FAKTUROID_AFINA_PATH . '/config/aFina.php')['documents'];
    $s['subscriptions'] = new \Elcreator\aFina\Events\SubscriptionRegistry();
    $s['publisher'] = new \Elcreator\aFina\Outbox\OutboxPublisher($s['subscriptions'], 'local');
    $s['files'] = \Elcreator\aFina\Documents\DocumentFiles::fromSettings($documents);
    $s['queries'] = new \Elcreator\aFina\Documents\DocumentQueries();
    $s['registry'] = new \Elcreator\aFina\Documents\DocumentRegistry($s['publisher'], \Elcreator\aFina\Documents\DocumentRetention::fromSettings($documents), $s['queries']);
    $s['jobs'] = new \Elcreator\aFina\Jobs\JobHandlerRegistry();
    $s['queue'] = new \Elcreator\aFina\Jobs\DatabaseTaskQueue($s['jobs']);
    $s['orders'] = new FakturoidTestOrders();
    $s['clock'] = $s['quota']->clock();
    $s['references'] = new \Elcreator\aFina\References\ExternalReferenceRepository();
    $s['runner'] = new \Elcreator\aFina\Operations\DatabaseOperationRunner();
    $s['reviews'] = new \Elcreator\aFinaFakturoid\Review\ReviewQueue();
    $s['intents'] = new \Elcreator\aFinaFakturoid\Payments\PaymentIntents();
    $s['orderRefs'] = new \Elcreator\aFinaFakturoid\Export\OrderReferences($s['references']);
    $mappings = new \Elcreator\aFinaFakturoid\Mappings\FakturoidMappings(new \Elcreator\aFina\Mappings\MappingRepository(), $s['settings']);
    $s['router'] = new \Elcreator\aFinaFakturoid\Routing\Router($s['connections'], $s['references'], $s['settings']);
    // MAIL3: aFina's ledger of e-mails; off by default, so the suite also covers a kernel without it. fakturoidLedger() turns it on.
    $s['mailLedger'] = new \ArrayObject(['mails' => null, 'settings' => null]);
    $s['mailGate'] = new \Elcreator\aFinaFakturoid\Documents\BuyerMailGate(static fn () => $s['mailLedger']['mails'], static fn () => $s['mailLedger']['settings']);
    $s['emails'] = new \Elcreator\aFinaFakturoid\Documents\EmailPolicy($s['settings'], $s['clock']);
    $s['recorder'] = new \Elcreator\aFinaFakturoid\Documents\DocumentRecorder($s['registry'], $s['queries'], $s['files'], $s['queue'], $s['orderRefs'], $s['settings'], $s['clock'], $s['reviews'],
        $s['mailGate'], $s['emails']);
    // ACC-07fk-b: `on` false stands for a kernel without ExternalOrigins; `object` replaces it.
    $s['exportOrigins'] = new \ArrayObject(['on' => true, 'object' => null]);
    $s['exportOriginsService'] = new \Elcreator\aFinaFakturoid\Payments\ExportOrigins(static fn (): ?object => $s['exportOrigins']['object']
        ?? ($s['exportOrigins']['on'] && class_exists(\Elcreator\aFina\Finance\External\ExternalOrigins::class) ? new \Elcreator\aFina\Finance\External\ExternalOrigins() : null), $s['intents'],
        new \Elcreator\aFinaFakturoid\Inbound\InboundTargets($s['references']));
    $s['poster'] = new \Elcreator\aFinaFakturoid\Payments\PaymentPoster($s['runner'], $s['intents'], $s['references'], $s['settings'], $s['clock'],
        static fn (string $connectionId, string $paymentId): bool => !class_exists(\Elcreator\aFina\Finance\External\ExternalOrigins::class)
            || (new \Elcreator\aFina\Finance\External\ExternalOrigins())->mayExport($connectionId, $paymentId),
        $s['exportOriginsService'], new \Elcreator\aFinaFakturoid\Payments\PaymentThanks($s['mailGate'], $s['emails']));
    $s['issueIntents'] = new \Elcreator\aFinaFakturoid\Invoice\IssueIntents();
    $s['issuer'] = new \Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer($s['runner'], $s['settings'], $s['clock'], $s['issueIntents'],
        $s['emails']);
    $s['orderSource'] = new \ArrayObject(['bound' => true]);
    $s['reader'] = new \Elcreator\aFinaFakturoid\Orders\OrderReader(static fn () => $s['orderSource']['bound'] ? $s['orders'] : null, $s['settings']);
    $holder = new \ArrayObject(['finance' => []]);
    $s['financeHolder'] = $holder;
    // The package as the shop's only invoicing service; fakturoidSecondIssuer() adds another.
    $s['issuerRules'] = new \ArrayObject(['rules' => []]);
    $s['issuers'] = null;

    if (class_exists(\Elcreator\aFina\Documents\Issuers\DocumentIssuers::class)) {
        $s['issuerRegistry'] = new \Elcreator\aFina\Documents\Issuers\IssuerRegistry();
        $s['fakturoidIssuer'] = new \Elcreator\aFinaFakturoid\Issuers\FakturoidIssuer($s['connections'], $s['router'], $s['reader'], $s['orderRefs'], $s['issueIntents'],
            new \Elcreator\aFinaFakturoid\Advances\Advances(), new \Elcreator\aFinaFakturoid\Inbound\DocumentStates(), $s['queries'], new \Elcreator\aFina\Operations\OperationQueries());
        $s['issuerRegistry']->register($s['fakturoidIssuer']);
        $s['issuers'] = new \Elcreator\aFina\Documents\Issuers\DocumentIssuers($s['issuerRegistry'], static fn () => $s['issuerRules']['rules'], $s['queries'],
            new \Elcreator\aFina\Delivery\DeliveryOperations(), new \Elcreator\aFina\Checkpoints\CheckpointRepository());
    }

    $s['claims'] = new \Elcreator\aFinaFakturoid\Issuers\OrderClaims(static fn () => $s['issuers']);
    $s['exporter'] = new \Elcreator\aFinaFakturoid\Export\InvoiceExporter(
        $s['router'],
        new \Elcreator\aFinaFakturoid\Subjects\SubjectResolver($s['references'], $s['runner'], $mappings, $s['settings'], $s['clock']),
        new \Elcreator\aFinaFakturoid\Items\LineItems($mappings, $s['settings']),
        new \Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder(new \Elcreator\aFinaFakturoid\Tax\TaxResolver($mappings, $s['settings']), $mappings, $s['settings']),
        $s['issuer'],
        $s['orderRefs'],
        $s['recorder'],
        $s['poster'],
        $s['settings'],
        $s['clock'],
        static fn (\Elcreator\aFina\Commerce\OrderSnapshot $order): ?array => $holder['finance'],
        $s['issueIntents'],
        $s['claims'],
    );
    $s['opened'] = new \ArrayObject();
    $s['states'] = new \Elcreator\aFinaFakturoid\Inbound\DocumentStates();
    $s['proformas'] = new \Elcreator\aFinaFakturoid\Proforma\ProformaExporter(
        $s['router'],
        new \Elcreator\aFinaFakturoid\Subjects\SubjectResolver($s['references'], $s['runner'], $mappings, $s['settings'], $s['clock']),
        new \Elcreator\aFinaFakturoid\Items\LineItems($mappings, $s['settings']),
        new \Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder(new \Elcreator\aFinaFakturoid\Tax\TaxResolver($mappings, $s['settings']), $mappings, $s['settings']),
        $s['issuer'],
        $s['issueIntents'],
        $s['orderRefs'],
        $s['recorder'],
        $s['reviews'],
        $s['states'],
        $s['settings'],
        $s['clock'],
        static fn (\Elcreator\aFina\Commerce\OrderSnapshot $order): ?array => $holder['finance'],
        static function (\Elcreator\aFina\Connections\Connection $connection, int $id) use ($s): void {
            $s['opened'][] = [$connection->id(), $id];
        },
        $s['poster'],
        $s['claims'],
    );
    $s['invoiceActions'] = new \Elcreator\aFinaFakturoid\Invoice\InvoiceActions($s['reader'], $s['router'], $s['repo'], $s['clients'], $s['exporter'], $s['reviews'], $s['clock'], null, $s['claims']);
    $s['proformaActions'] = new \Elcreator\aFinaFakturoid\Proforma\ProformaActions($s['reader'], $s['router'], $s['repo'], $s['clients'], $s['proformas'], $s['reviews'], $s['issueIntents'], null, $s['claims']);
    $s['delivery'] = new \Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery($s['repo'], $s['clients'], $s['reader'], $s['exporter'],
        new \Elcreator\aFinaFakturoid\Http\OutcomeMapper(), $s['reviews'], $s['settings'], $s['proformas'], claims: $s['claims'], emails: $s['emails']);
    $s['pdfJob'] = new \Elcreator\aFinaFakturoid\Documents\PdfFetchJob($s['repo'], $s['clients'], $s['queries'], $s['recorder'], $s['reviews']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Documents\DocumentRecorder::JOB, $s['pdfJob']);
    $s['emailJob'] = new \Elcreator\aFinaFakturoid\Documents\EmailJob($s['repo'], $s['clients'], $s['runner'], $s['emails'], $s['reviews'], $s['settings'], $s['clock'],
        new \Elcreator\aFinaFakturoid\Documents\BuyerMailReports($s['mailGate'], $s['queries'], $s['reader'], $s['clients'], $s['reviews'], $s['settings'], $s['clock']));
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Documents\EmailProofJob::TYPE, new \Elcreator\aFinaFakturoid\Documents\EmailProofJob($s['repo'], $s['clients'], $s['mailGate']));
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE, $s['emailJob']);

    return $s;
}

/**
 * A PaymentCaptured as aFina delivers it to `payments.v1` (the package's allowlist applied). Keys: source,
 * entityId, orderId, orderSource, amount (minor), currency, ledgerKind, provider, providerRef, factId, methodCode,
 * capturedAt, occurredAt, allocations (list of [source, id, amount|null]), environment, eventId.
 */
function fakturoidCaptured(array $o = []): \Elcreator\aFina\Events\IntegrationEvent
{
    $amount = $o['amount'] ?? 12100;
    $allocations = array_map(static fn (array $a) => array_filter(['commerce_source' => $a[0], 'order_local_id' => $a[1], 'amount_minor' => $a[2] ?? null], static fn ($v) => $v !== null),
        $o['allocations'] ?? [[$o['orderSource'] ?? FAKTUROID_TEST_SOURCE, $o['orderId'] ?? '1001', $amount]]);
    $payload = array_filter([
        'amount_minor' => $amount,
        'currency' => $o['currency'] ?? 'CZK',
        'ledger_kind' => $o['ledgerKind'] ?? 'final',
        'provider' => $o['provider'] ?? 'card',
        'provider_ref' => array_key_exists('providerRef', $o) ? $o['providerRef'] : 'ch_' . substr(md5((string) ($o['factId'] ?? $o['eventId'] ?? $amount)), 0, 10),
        'fact_id' => array_key_exists('factId', $o) ? $o['factId'] : 'fact-' . substr(md5((string) ($o['eventId'] ?? $amount)), 0, 12),
        'method_code' => $o['methodCode'] ?? 'card',
        'captured_at' => $o['capturedAt'] ?? '2026-12-08T09:30:00.000Z',
        'environment' => $o['environment'] ?? 'live',
        'allocations' => $allocations,
    ], static fn ($v) => $v !== null);

    return new \Elcreator\aFina\Events\IntegrationEvent(
        $o['eventId'] ?? \Illuminate\Support\Str::uuid()->toString(),
        'PaymentCaptured',
        1,
        $o['source'] ?? 'afina',
        'payment',
        $o['entityId'] ?? '0192a4f0-7c1e-7d3a-9b1e-' . str_pad(substr(md5((string) ($o['factId'] ?? $amount)), 0, 12), 12, '0'),
        null,
        $o['occurredAt'] ?? '2026-12-08T09:30:00.000Z',
        '2026-12-08T09:30:00.000Z',
        \Illuminate\Support\Str::uuid()->toString(),
        null,
        $payload,
    );
}

/**
 * A PaymentRefunded as aFina delivers it to `refunds.v1` (the package's allowlist applied). Keys: amount (minor),
 * currency, provider, factId, refundId, refundedAt, occurredAt, allocations (list of [source, id, amount|null]), lines
 * (list of [line_key, amount, quantity|null]), source, eventId.
 */
function fakturoidRefunded(array $o = []): \Elcreator\aFina\Events\IntegrationEvent
{
    $amount = $o['amount'] ?? 2100;
    $allocations = array_map(static fn (array $a) => array_filter(['commerce_source' => $a[0], 'order_local_id' => $a[1], 'amount_minor' => $a[2] ?? null], static fn ($v) => $v !== null),
        $o['allocations'] ?? [[FAKTUROID_TEST_SOURCE, $o['orderId'] ?? '1001', $amount]]);
    $payload = [
        'refund_id' => $o['refundId'] ?? '0192a4f0-7c1e-7d3a-9b1e-00000000f001',
        'amount_minor' => $amount,
        'currency' => $o['currency'] ?? 'CZK',
        'ledger_kind' => 'final',
        'provider' => $o['provider'] ?? 'card',
        'provider_ref' => 're_' . substr(md5((string) ($o['factId'] ?? $amount)), 0, 10),
        'fact_id' => $o['factId'] ?? 'refund-fact-1',
        'method_code' => 'card',
        'refund_of' => ['fact_id' => 'fact-capture-1', 'provider_ref' => 'ch_1'],
        'refunded_at' => $o['refundedAt'] ?? '2026-12-08T10:30:00.000Z',
        'environment' => 'live',
        'allocations' => $allocations,
        'lines' => array_map(static fn (array $l) => array_filter(['line_key' => $l[0], 'amount_minor' => $l[1], 'quantity' => $l[2] ?? null], static fn ($v) => $v !== null),
            $o['lines'] ?? []),
    ];

    // The outbox contract needs it; a consumer called directly does not.
    if (array_key_exists('fees', $o)) {
        $payload['fees'] = $o['fees'];
    }

    return new \Elcreator\aFina\Events\IntegrationEvent($o['eventId'] ?? \Illuminate\Support\Str::uuid()->toString(), 'PaymentRefunded', 1, $o['source'] ?? 'afina', 'payment',
        '0192a4f0-7c1e-7d3a-9b1e-000000000001', null, $o['occurredAt'] ?? '2026-12-08T10:30:00.000Z', '2026-12-08T10:30:00.000Z', \Illuminate\Support\Str::uuid()->toString(),
        null, $payload);
}

/** A Finance payment record of the suite's order. */
function fakturoidFinancePayment(int $captured, string $id, string $provider = 'card', string $currency = 'CZK', string $orderId = '1001', int $refunded = 0): \Elcreator\aFina\Finance\Payments\PaymentRecord
{
    return new \Elcreator\aFina\Finance\Payments\PaymentRecord($id, '', $provider, 'live', FAKTUROID_TEST_SOURCE, 'order', $orderId, $captured, $currency,
        $refunded > 0 ? 'partially_refunded' : 'captured', $captured, $refunded, null);
}

// ---- Inbound (FK06) ------------------------------------------------------------------------------------------

/**
 * fakturoidExport() plus the inbound side: targets, queue, states, sync, jobs (registered), poller, webhooks and the
 * kernel's webhook intake (synchronous handoff) with the package's verifier and processor, and a job worker.
 */
function fakturoidInbound(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, array $package = [], string $slug = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::ACCOUNT,
    ?\Elcreator\aFina\Delivery\Parking $parking = null): array
{
    $s = fakturoidExport($fake, $package, $slug);
    $s['targets'] = new \Elcreator\aFinaFakturoid\Inbound\InboundTargets($s['references']);
    $s['inboundQueue'] = new \Elcreator\aFinaFakturoid\Inbound\InboundQueue($s['queue']);
    $s['states'] = new \Elcreator\aFinaFakturoid\Inbound\DocumentStates();
    $s['sync'] = new \Elcreator\aFinaFakturoid\Inbound\DocumentSync($s['registry'], $s['queries'], $s['intents'], $s['reviews'], $s['states'], $s['clock'], $s['settings'],
        static function (\Elcreator\aFinaFakturoid\Inbound\InboundTarget $proforma, array $ids) use ($s): void {
            foreach ($ids as $id) {
                $s['queue']->enqueue(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::request($proforma, $id));
            }
        }, $s['targets'], static fn (\Elcreator\aFina\Connections\Connection $connection, int $id, string $change) => $s['recorder']->proformaPaid($connection, $id, 'sync-' . $change));
    $poller = new \ArrayObject();
    $s['followupJob'] = new \Elcreator\aFinaFakturoid\Inbound\FollowupJob($s['repo'], $s['clients'], $s['targets'], $s['orderRefs'], $s['recorder'],
        static fn (\Elcreator\aFina\Connections\Connection $connection, int $id) => $poller['poller']->openDocumentCreated($connection, $id), $s['emails']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE, $s['followupJob']);
    // FK08: advances, Finance (a real InternalPayments on the suite's database) and the capture of bank payments.
    $s['advances'] = new \Elcreator\aFinaFakturoid\Advances\Advances();
    $s['providers'] = new \Elcreator\aFina\Finance\ProviderRegistry();
    $s['providers']->registerInternalSource(\Elcreator\aFinaFakturoid\Advances\CaptureRecorder::SOURCE);
    $s['finance'] = new \Elcreator\aFina\Finance\Internal\InternalPayments($s['providers'], $s['publisher']);
    $s['financeOn'] = new \ArrayObject(['on' => true]);
    $s['paymentQueries'] = new \Elcreator\aFina\Finance\Payments\PaymentQueries();
    $s['origins'] = class_exists(\Elcreator\aFina\Finance\External\ExternalOrigins::class) ? new \Elcreator\aFina\Finance\External\ExternalOrigins() : null;
    $s['ledger'] = class_exists(\Elcreator\aFina\Finance\External\ExternalMoneyLedger::class) ? new \Elcreator\aFina\Finance\External\ExternalMoneyLedger($s['finance'], $s['providers'], $s['origins'], $s['references'], $s['paymentQueries']) : null;
    $s['ledgerOn'] = new \ArrayObject(['on' => false]);
    // The order's Finance payments: the suite's records (financeHolder, null = not all read) and what was captured for real.
    $s['financePayments'] = static function (\Elcreator\aFina\Commerce\OrderSnapshot $order) use ($s): ?array {
        $held = $s['financeHolder']['finance'];

        return $held === null ? null : [...$held, ...$s['paymentQueries']->forOrder($order->localId, $order->environment, $order->source, null, 500, 0)];
    };
    $s['captures'] = new \Elcreator\aFinaFakturoid\Advances\CaptureRecorder($s['advances'], $s['intents'], $s['reviews'], $s['proformas'], $s['reader'], $s['references'],
        $s['settings'], $s['clock'], static fn () => $s['financeOn']['on'] ? $s['finance'] : null, $s['financePayments'],
        static fn (\Elcreator\aFina\Connections\Connection $connection, int $proformaId, int $paymentId) => $s['queue']->enqueue(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::request($connection, $proformaId, $paymentId)),
        static fn (\Elcreator\aFina\Connections\Connection $connection, string $source, string $localId, string $suppliedOn) => $s['queue']->enqueue(\Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob::request($connection, $source, $localId, $suppliedOn)),
        // ACC-07: off by default, so the suite also covers a kernel without the ledger; ledgerOn turns it on.
        static fn (): ?object => $s['ledgerOn']['on'] ? $s['ledger'] : null);
    $s['finals'] = new \Elcreator\aFinaFakturoid\Advances\FinalInvoices($s['orderRefs'], $s['proformas'], $s['issuer'], $s['issueIntents'], $s['advances'], $s['recorder'], $s['reviews'],
        $s['reader'], $s['settings'], $s['claims'], $s['captures']->dayWaits(...));
    $s['finalJob'] = new \Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob($s['repo'], $s['clients'], $s['reader'], $s['finals'], new \Elcreator\aFinaFakturoid\Http\OutcomeMapper(), $s['reviews'], $s['emails']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob::TYPE, $s['finalJob']);
    // FK09: corrections, cancels and refunds.
    $s['corrections'] = new \Elcreator\aFinaFakturoid\Refunds\Corrections($s['issuer'], $s['issueIntents'], $s['orderRefs'], $s['recorder'], $s['queries'], $s['registry'],
        $s['runner'], $s['reviews'], $s['settings'], $s['clock'], \Elcreator\aFinaFakturoid\Refunds\LedgerCorrections::make());
    $s['cancellations'] = new \Elcreator\aFinaFakturoid\Refunds\Cancellations($s['runner'], $s['orderRefs'], $s['corrections'], $s['queries'], $s['registry'], $s['reviews'],
        $s['settings'], $s['clock'], $s['issueIntents'], $s['financePayments']);
    $s['refundLog'] = new \Elcreator\aFinaFakturoid\Refunds\RefundLog();
    $s['refundDeadlines'] = new \Elcreator\aFinaFakturoid\Refunds\RefundDeadlines($s['refundLog'], $s['repo'], $s['reviews'], $s['settings'], $s['clock']);
    $s['refunds'] = new \Elcreator\aFinaFakturoid\Refunds\Refunds($s['reader'], $s['orderRefs'], $s['corrections'], $s['cancellations'], $s['issueIntents'], $s['router'],
        $s['reviews'], $s['settings'], $s['financePayments'], $s['refundLog'], $s['refundDeadlines'], $s['claims'],
        $s['allocations'] = new \Elcreator\aFinaFakturoid\Refunds\RefundAllocations($s['connections'], $s['clients'], $s['orderRefs'], $s['corrections'], $s['reviews'],
            $s['refundLog'], $s['settings']), $s['advances']);
    $s['adoptions'] = new \Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions($s['connections'], $s['clients'], $s['orderRefs'], $s['corrections'], $s['reviews'],
        $s['refundLog'], $s['settings'], $s['refundDeadlines']);
    $s['delivery'] = new \Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery($s['repo'], $s['clients'], $s['reader'], $s['exporter'],
        new \Elcreator\aFinaFakturoid\Http\OutcomeMapper(), $s['reviews'], $s['settings'], $s['proformas'], $s['finals'], $s['refunds'], $s['cancellations'],
        new \Elcreator\aFina\Delivery\DeliveryQueries(), $parking ?? new \Elcreator\aFina\Delivery\Parking(),
        $waits = new \Elcreator\aFinaFakturoid\Refunds\CancellationWaits($s['settings']),
        new \Elcreator\aFinaFakturoid\Refunds\CancellationOrigins($s['reader'], $waits, new \Elcreator\aFina\Checkpoints\CheckpointRepository(),
            new \Elcreator\aFina\Delivery\DeliveryQueries(), interface_exists(\Elcreator\aFina\Commerce\OrderStatusHistoryInterface::class) ? new \Elcreator\aFina\Commerce\JournalOrderStatusHistory() : null),
        $s['claims'], $s['emails']);
    $s['inboundJob'] = new \Elcreator\aFinaFakturoid\Inbound\InboundJob($s['repo'], $s['clients'], $s['targets'], $s['sync'], $s['captures'],
        new \Elcreator\aFinaFakturoid\Inbound\InvoiceLocker($s['runner'], $s['settings']));
    $s['taxdocJob'] = new \Elcreator\aFinaFakturoid\Advances\TaxDocumentJob($s['repo'], $s['clients'], $s['targets'], $s['advances'], $s['runner'], $s['proformas'], $s['reviews'],
        $s['inboundQueue'], $s['settings'], $s['clock'], $s['claims'], $s['reader']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::TYPE, $s['taxdocJob']);
    $s['checkpoints'] = new \Elcreator\aFina\Checkpoints\CheckpointRepository();
    $s['poller'] = $poller['poller'] = new \Elcreator\aFinaFakturoid\Inbound\Poller($s['clients'], $s['checkpoints'], $s['targets'], $s['inboundQueue'], $s['sync'], $s['states'], $s['clock'], $s['advances']);
    $s['pollJob'] = new \Elcreator\aFinaFakturoid\Inbound\PollJob($s['repo'], $s['poller']);
    $s['routingChanges'] = new \Elcreator\aFinaFakturoid\Issuers\RoutingChanges($s['connections'], $s['settings'], $s['checkpoints'], static fn () => $s['issuers']);
    $s['pollRequests'] = new \Elcreator\aFinaFakturoid\Inbound\PollRequests($s['connections'], $s['poller'], $s['queue']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Inbound\InboundJob::TYPE, $s['inboundJob']);
    $s['jobs']->register(\Elcreator\aFinaFakturoid\Inbound\PollJob::TYPE, $s['pollJob']);
    $s['webhooks'] = new \Elcreator\aFinaFakturoid\Inbound\Webhooks($s['repo'], $s['clients'], $s['clock']);
    $s['verifier'] = new \Elcreator\aFinaFakturoid\Inbound\WebhookVerifier($s['repo']);
    $s['processor'] = new \Elcreator\aFinaFakturoid\Inbound\WebhookProcessor($s['targets'], $s['inboundQueue']);
    $s['webhookRegistry'] = new \Elcreator\aFina\Webhooks\WebhookRegistry();
    $s['webhookRegistry']->register('fakturoid', $s['verifier'], $s['processor']);
    $s['receipts'] = new \Elcreator\aFina\Webhooks\WebhookReceipts();
    $s['intake'] = new \Elcreator\aFina\Webhooks\ConnectorWebhookIntake($s['repo'], $s['webhookRegistry'], $s['receipts'],
        new \Elcreator\aFina\Webhooks\SynchronousWebhookHandoff($s['webhookRegistry'], $s['receipts']));
    $s['worker'] = new \Elcreator\aFina\Jobs\JobWorker($s['jobs'], new \Elcreator\aFina\Delivery\Heartbeat(), random: static fn (int $min, int $max) => $min);

    return $s;
}

/** Sends one fake delivery to the kernel's intake, as Fakturoid would POST it. */
function fakturoidPost(array $s, array $delivery): \Elcreator\aFina\Webhooks\WebhookResponse
{
    $headers = array_change_key_case((array) $delivery['headers'], CASE_LOWER);

    return $s['intake']->handle(basename((string) $delivery['url']), new \Elcreator\aFina\Webhooks\WebhookRequest((string) $delivery['body'], $headers));
}

/** @return list<\Elcreator\aFina\Webhooks\WebhookResponse> every pending delivery of the fake, sent and removed */
function fakturoidPump(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid $fake, array $s): array
{
    return array_map(static fn (array $d) => fakturoidPost($s, $d), $fake->webhooks()->take());
}

/** Runs due jobs of the kernel queue until none is left (bounded). */
function fakturoidWork(array $s, int $rounds = 5): void
{
    for ($i = 0; $i < $rounds && $s['worker']->run(50)->claimed > 0; $i++) {
    }
}

/** Records in aFina's journal what an event did to the status of order 1001; `$before` null: not known. */
function fakturoidStatusChange(\Elcreator\aFina\Events\IntegrationEvent $event, ?int $before, ?int $after, ?string $at = null): \Elcreator\aFina\Events\IntegrationEvent
{
    $journal = \Illuminate\Support\Facades\DB::table('afina_source_journal');
    $revision = 1 + (int) $journal->clone()->where('source', $event->source)->where('aggregate_key', 'order:1001')->max('revision');
    $journal->insert(['source' => $event->source, 'environment' => 'live', 'aggregate_key' => 'order:1001', 'revision' => $revision,
        'mutation_key' => "{$event->source}:live:order:1001:{$revision}", 'event_id' => $event->event_id,
        'before' => $before === null ? null : json_encode(['status' => $before]), 'after' => $after === null ? null : json_encode(['status' => $after]),
        'fingerprint' => 'sha256:' . str_repeat('0', 64), 'created_at' => $at === null ? Carbon::now() : Carbon::parse($at)]);

    return $event;
}

/** The shop's OrderUpdated of order 1001. */
function fakturoidOrder1001Updated(string $at = '2026-12-08T11:00:00.000Z'): \Elcreator\aFina\Events\IntegrationEvent
{
    return new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, FAKTUROID_TEST_SOURCE, 'order', '1001', null,
        $at, $at, \Illuminate\Support\Str::uuid()->toString(), null, ['environment' => 'live']);
}

/** A job runtime at attempt `$attempt`. */
function fakturoidRuntime(int $attempt): \Elcreator\aFina\Jobs\JobRuntime
{
    return new class ($attempt) implements \Elcreator\aFina\Jobs\JobRuntime {
        public function __construct(private readonly int $attempt)
        {
        }

        public function jobId(): \Elcreator\aFina\Jobs\JobId
        {
            return new \Elcreator\aFina\Jobs\JobId(1);
        }

        public function attempt(): int
        {
            return $this->attempt;
        }

        public function cancellationRequested(): bool
        {
            return false;
        }

        public function heartbeat(): bool
        {
            return true;
        }

        public function progress(string $message, ?int $percent = null): bool
        {
            return true;
        }
    };
}

/**
 * Turns aFina's ledger of e-mails on for the services (aFina 0.1.91+), as an update of aFina does.
 *
 * @param array<string, string|null> $senders by purpose: `service`, `afina` or null for off
 * @param array<string, object> $s
 */
function fakturoidLedger(array $s, array $senders): object
{
    $settings = Container::getInstance()->make(\Elcreator\aFina\BuyerMail\BuyerMailSetting::class);
    $key = \Elcreator\aFina\BuyerMail\BuyerMailSetting::key('live');
    $current = $settings->read($key);
    $value = array_map(static fn (?string $sender) => ['on' => $sender !== null, 'sender' => $sender], $senders);
    \Illuminate\Support\Facades\DB::transaction(static fn () => $settings->write($key, $settings->validate($key, $value, $current, false), $current, new \Elcreator\aFina\Settings\SettingDecision('manager:1')));

    if ($s['mailLedger']['mails'] !== null) {
        return $s['mailLedger']['mails'];
    }

    $registry = new \Elcreator\aFina\BuyerMail\BuyerMailSenders();
    $registry->register($s['mailLedger']['sender'] = new \Elcreator\aFinaFakturoid\Documents\FakturoidMailSender($s['repo'], $s['clients'], $s['queries'], $s['queue'], $s['reviews'], $s['settings'], $s['clock']));
    $s['mailLedger']['senders'] = $registry;
    $s['mailLedger']['settings'] = $settings;

    return $s['mailLedger']['mails'] = new \Elcreator\aFina\BuyerMail\BuyerMails($settings, $registry, $s['queries'], $s['issuers'], $s['issuerRegistry']);
}
