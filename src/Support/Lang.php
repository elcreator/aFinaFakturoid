<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

/**
 * Translation that never throws and never answers with a bare key: the translator when it works, otherwise the
 * English source file read directly (console, jobs and unit tests may have no translator), otherwise the key.
 */
final class Lang
{
    public const PREFIX = 'aFinaFakturoid::global.';

    /** @var array<string, string>|null */
    private static ?array $english = null;

    /**
     * @param string $key either `aFinaFakturoid::global.name` or just `name`
     * @param array<string, scalar> $replace placeholder name => value
     */
    public static function get(string $key, array $replace = []): string
    {
        $full = self::key($key);

        try {
            if (function_exists('__')) {
                $text = __($full, $replace);

                if (is_string($text) && $text !== '' && $text !== $full) {
                    return $text;
                }
            }
        } catch (\Throwable) {
            // No translator in this process: fall through to the English file.
        }

        $source = self::english()[substr($full, strlen(self::PREFIX))] ?? null;

        if ($source === null || !str_starts_with($full, self::PREFIX)) {
            return $full;
        }

        foreach ($replace as $placeholder => $value) {
            $source = str_replace(':' . $placeholder, (string) $value, $source);
        }

        return $source;
    }

    /** The full key of a short name. */
    public static function key(string $name): string
    {
        return str_contains($name, '::') ? $name : self::PREFIX . $name;
    }

    /** Whether the English source has the key (short or full). */
    public static function has(string $key): bool
    {
        $full = self::key($key);

        return str_starts_with($full, self::PREFIX) && isset(self::english()[substr($full, strlen(self::PREFIX))]);
    }

    /** @return array<string, string> */
    private static function english(): array
    {
        if (self::$english === null) {
            $file = dirname(__DIR__, 2) . '/lang/en/global.php';
            $rows = is_file($file) ? require $file : [];
            self::$english = is_array($rows) ? $rows : [];
        }

        return self::$english;
    }
}
