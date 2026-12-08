<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource;
use Elcreator\aFinaFakturoid\Console\AccountsCommand;
use Elcreator\aFinaFakturoid\Console\DoctorCommand;
use Elcreator\aFinaFakturoid\Console\MappingsCheckCommand;
use Elcreator\aFinaFakturoid\Console\MappingsExportCommand;
use Elcreator\aFinaFakturoid\Console\MappingsImportCommand;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappingValidator;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Tax\TaxResolver;
use Illuminate\Http\Client\Factory;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Registers aFinaFakturoid with Evolution CMS. The package works only through the aFina kernel: it boots without
 * Finance, without eMCP and without an order source, and does no network or database work while registering.
 * The connection kind is added to the kernel's sources when they are built; consumers come in later steps.
 */
class aFinaFakturoidServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaFakturoid';
    public const VERSION = '0.1.0';

    /** Connector, connection provider and Finance internal source id. */
    public const PROVIDER = 'fakturoid';

    public function register(): void
    {
        $this->mergePackageConfig();

        // Built lazily: nothing here touches the network or the database while the site boots.
        $this->app->singleton(Settings::class, static fn ($app) => Settings::fromConfig($app));
        $this->app->singleton(QuotaBudget::class, static fn ($app) => new QuotaBudget($app->make(Settings::class)));
        $this->app->singleton(AccountSnapshots::class, static fn ($app) => new AccountSnapshots($app->make(ConnectionRepository::class), $app->make(QuotaBudget::class)));
        $this->app->singleton(FakturoidConnections::class, static fn ($app) => new FakturoidConnections($app->make(ConnectionRepository::class)));
        $this->app->singleton(FakturoidClients::class, static fn ($app) => new FakturoidClients(
            $app->make(ConnectionRepository::class),
            $app->make(Factory::class),
            $app->make(Settings::class),
            $app->make(QuotaBudget::class),
            $app->make(AccountSnapshots::class),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(ReviewQueue::class, static fn () => new ReviewQueue());
        $this->app->singleton(FakturoidMappings::class, static fn ($app) => new FakturoidMappings($app->make(MappingRepository::class), $app->make(Settings::class)));
        $this->app->singleton(FakturoidMappingValidator::class, static fn ($app) => new FakturoidMappingValidator($app->make(FakturoidClients::class)));
        $this->app->singleton(MappingTransfer::class, static fn ($app) => new MappingTransfer($app->make(MappingRepository::class), $app->make(FakturoidMappingValidator::class)));
        $this->app->singleton(Router::class, static fn ($app) => new Router($app->make(FakturoidConnections::class), $app->make(ExternalReferenceRepository::class), $app->make(Settings::class)));
        $this->app->singleton(SubjectResolver::class, static fn ($app) => new SubjectResolver(
            $app->make(ExternalReferenceRepository::class),
            $app->make(OperationRunner::class),
            $app->make(FakturoidMappings::class),
            $app->make(Settings::class),
            $app->make(QuotaBudget::class)->clock(),
        ));
        $this->app->singleton(LineItems::class, static fn ($app) => new LineItems($app->make(FakturoidMappings::class), $app->make(Settings::class)));
        $this->app->singleton(TaxResolver::class, static fn ($app) => new TaxResolver($app->make(FakturoidMappings::class), $app->make(Settings::class)));
        $this->app->singleton(InvoiceBuilder::class, static fn ($app) => new InvoiceBuilder(
            $app->make(TaxResolver::class),
            $app->make(FakturoidMappings::class),
            $app->make(Settings::class),
            $app->bound('events') ? $app->make('events') : null,
        ));

        // The Fakturoid kind in aFina's Connections tab, `afina:connection:*` commands and agent tools; connecting it
        // with OAuth is the kernel's (Connect on the connection's card).
        $this->whenResolved(ConnectionSources::class, static function (ConnectionSources $sources, Container $app): void {
            // Loading the source on an older kernel would be a fatal error in aFina's Connections tab.
            if (!static::kernelSupported()) {
                self::warn($app, 'aFinaFakturoid: the Fakturoid connection kind needs aFina 0.1.7 or later (OAuth connect); it is not registered.');

                return;
            }

            $sources->add(new FakturoidConnectionSource(static fn () => $app->make(FakturoidClients::class)));
        });
        $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->commands([AccountsCommand::class, DoctorCommand::class, MappingsExportCommand::class, MappingsImportCommand::class, MappingsCheckCommand::class]);
    }

    /** Runs $callback on the kernel singleton now if it exists, else as soon as it is first built. */
    private function whenResolved(string $abstract, callable $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        } else {
            $this->app->afterResolving($abstract, $callback);
        }
    }

    /**
     * The consumers of every usable connection (none yet). Safe on a fresh install and on any kernel error: the
     * site keeps working without the integration and the error goes to the log.
     */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        if (!(bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true)) {
            return;
        }

        try {
            if (!ConnectionRepository::installed()) {
                return;
            }

            // One consumer per active or degraded connection is registered here from FK02 on.
        } catch (\Throwable $e) {
            self::report($app, $e);
        }
    }

    /** Whether the kernel has what the package needs: the OAuth connect of aFina 0.1.7. */
    protected static function kernelSupported(): bool
    {
        return interface_exists(OAuthConnectionSource::class);
    }

    private static function warn(Container $app, string $message): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->warning($message);
            }
        } catch (\Throwable) {
            // Reporting must not take the site down either.
        }
    }

    private static function report(Container $app, \Throwable $e): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->error('aFinaFakturoid: registration skipped: ' . get_class($e), ['exception' => $e]);
            } elseif (function_exists('report')) {
                report($e);
            }
        } catch (\Throwable) {
            // Reporting must not take the site down either.
        }
    }

    /**
     * Site overrides win key by key at every depth (overriding `http.timeout` keeps `http.reserve`); lists and
     * scalars from the site replace the default whole.
     */
    private function mergePackageConfig(): void
    {
        $config = $this->app->make('config');
        $key = 'cms.settings.' . self::NAME;
        $site = $config->get($key, []);

        $config->set($key, self::mergeConfig(require dirname(__DIR__) . '/config/aFinaFakturoid.php', is_array($site) ? $site : []));
    }

    /**
     * @param array<array-key, mixed> $defaults
     * @param array<array-key, mixed> $site
     * @return array<array-key, mixed>
     */
    public static function mergeConfig(array $defaults, array $site): array
    {
        foreach ($site as $name => $value) {
            $default = $defaults[$name] ?? null;
            $defaults[$name] = is_array($value) && is_array($default) && $value !== [] && !array_is_list($value) && !array_is_list($default)
                ? self::mergeConfig($default, $value)
                : $value;
        }

        return $defaults;
    }
}
