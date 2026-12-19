<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Boots the provider on a bare container in a fresh process: no database, no Finance provider, no eMCP, no order
 * source and no kernel documents. Resolves the subscription registry (which runs the package's hook against the
 * missing kernel tables) and prints JSON: the merged `enabled` flag, what was logged and every loaded class of the
 * optional layers (expected: none).
 */

require dirname(__DIR__) . '/autoload.php';

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));
$logged = [];
$app->instance('log', new class ($logged) extends \Psr\Log\AbstractLogger {
    public function __construct(private array &$logged)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->logged[] = (string) $level . ' ' . $message;
    }
});

$provider = new aFinaFakturoidServiceProvider($app);
$provider->register();
$provider->boot();
$app->singleton(SubscriptionRegistry::class);
$app->make(SubscriptionRegistry::class);

$optional = array_values(array_filter(
    [...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class) => str_contains($class, 'aFina\\Finance\\')
        || str_contains($class, 'aFina\\Documents\\')
        || str_contains($class, 'aFina\\Commerce\\')
        || str_contains($class, 'aFinaFakturoid\\Mcp\\')
        || str_contains($class, 'eMCP')
        || str_contains($class, 'Laravel\\Mcp')
        || str_contains($class, 'aFinaFakturoid\\Testing\\'),
));

echo json_encode([
    'enabled' => $app['config']->get('cms.settings.aFinaFakturoid.enabled'),
    'logged' => $logged,
    'php' => PHP_VERSION,
    'optional' => $optional,
]);
