<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** Every locale carries the files, keys and placeholders of the English source. */
it('keeps every locale in step with the English source', function () {
    $root = dirname(__DIR__, 2) . '/lang';
    $files = static fn (string $dir) => array_map('basename', glob($dir . '/*.php'));
    $flatten = static function (array $rows, string $prefix = '') use (&$flatten): array {
        $flat = [];

        foreach ($rows as $key => $value) {
            $flat += is_array($value) ? $flatten($value, $prefix . $key . '.') : [$prefix . $key => $value];
        }

        return $flat;
    };
    $placeholders = static function (string $text): array {
        preg_match_all('/(?<![A-Za-z]):[A-Za-z_]+|%s|\{\w+\}/', $text, $found);
        $found = array_values(array_unique($found[0]));
        sort($found);

        return $found;
    };
    $locales = array_diff(array_map('basename', glob($root . '/*', GLOB_ONLYDIR)), ['en']);

    expect($locales)->not->toBeEmpty();

    foreach ($locales as $locale) {
        expect($files($root . '/' . $locale))->toBe($files($root . '/en'));

        foreach ($files($root . '/en') as $file) {
            $english = $flatten(require $root . '/en/' . $file);
            $translated = $flatten(require $root . '/' . $locale . '/' . $file);

            expect(array_keys($translated))->toBe(array_keys($english));

            foreach ($english as $key => $text) {
                expect([$key => $placeholders($translated[$key])])->toBe([$key => $placeholders($text)]);
            }
        }
    }
});
