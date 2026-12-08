<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\SubscriptionRegistry;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Registers aFinaFakturoid with Evolution CMS. The package works only through the aFina kernel: it boots without
 * Finance, without eMCP and without an order source, and does no network or database work while registering.
 * Consumers and the connection kind are wired in later steps from the hooks below.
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

        $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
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
