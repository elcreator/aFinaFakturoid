<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** docs/configuration.md names every setting key and every environment variable the package reads. */

/** @return list<string> `group.leaf` keys of the defaults; a top-level scalar is its own key */
function fakturoidConfigKeys(): array
{
    $keys = [];

    foreach (require fakturoidPath('config/aFinaFakturoid.php') as $name => $value) {
        if (!is_array($value)) {
            $keys[] = (string) $name;

            continue;
        }

        foreach (array_keys($value) as $leaf) {
            $keys[] = $name . '.' . $leaf;
        }
    }

    return $keys;
}

it('documents every key of config/aFinaFakturoid.php', function () {
    $doc = (string) @file_get_contents(fakturoidPath('docs/configuration.md'));
    $missing = array_values(array_filter(fakturoidConfigKeys(), static fn (string $key) => !str_contains($doc, '`' . $key . '`')));

    expect(fakturoidConfigKeys())->not->toBeEmpty()
        ->and($missing)->toBe([]);
});

it('documents every environment variable read in src', function () {
    $doc = (string) @file_get_contents(fakturoidPath('docs/configuration.md'));
    $names = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(fakturoidPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match_all('/\b(?:getenv|env)\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', (string) file_get_contents($file->getPathname()), $found)) {
            array_push($names, ...$found[1]);
        }
    }

    $names = array_values(array_unique($names));
    $missing = array_values(array_filter($names, static fn (string $name) => !str_contains($doc, '`' . $name . '`')));

    expect($names)->not->toBeEmpty()
        ->and($missing)->toBe([]);
});
