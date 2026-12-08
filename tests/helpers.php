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
        foreach ([...fakturoidMigrations('aFina'), ...fakturoidMigrations()] as $file) {
            (require $file)->up();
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
 * (OrderTotals|null), deliveryRequired, shipping (array), createdAt.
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
        1,
        1,
        $o['createdAt'] ?? '2026-12-08T09:00:00Z',
        '2026-12-08T09:00:00Z',
        $currency,
        new \Elcreator\aFina\Events\Money($o['total'] ?? 10000, $currency),
        $o['lines'] ?? [fakturoidLine(['currency' => $currency])],
        false,
        $o['reference'] ?? 'DEMO-1001',
        $o['totals'] ?? null,
        array_key_exists('customer', $o) ? $o['customer'] : fakturoidCustomer(),
        array_key_exists('billing', $o) ? $o['billing'] : fakturoidAddress(),
        array_key_exists('deliveryRequired', $o) ? $o['deliveryRequired'] : true,
        null,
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
