<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Borrowed-core autoloading for the Pest bootstrap: Illuminate and Pest come from an Evolution CMS core
 * (`EVO_CORE_PATH_TEST`), the aFina kernel from source (`AFINA_PATH_TEST` or the sibling `aFina/` checkout).
 */

$core = getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 2) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "aFinaFakturoid tests need an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\nSet EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

$afina = getenv('AFINA_PATH_TEST') ?: dirname(__DIR__) . '/../aFina';
$afina = rtrim(str_replace('\\', '/', $afina), '/');

if (!is_dir($afina . '/src')) {
    fwrite(STDERR, "aFinaFakturoid tests need the aFina kernel source.\nLooked in: {$afina}\nSet AFINA_PATH_TEST to point at it.\n");
    exit(1);
}

if (!defined('FAKTUROID_AFINA_PATH')) {
    define('FAKTUROID_AFINA_PATH', $afina);
}

require_once $core . '/vendor/autoload.php';

foreach (['Elcreator\\aFina\\' => $afina . '/src/', 'Elcreator\\aFinaFakturoid\\' => dirname(__DIR__) . '/src/'] as $prefix => $base) {
    spl_autoload_register(static function (string $class) use ($prefix, $base): void {
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require $path;
        }
    });
}
