<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

/** Calendar dates written as `Y-m-d`, as Fakturoid and the package's commands give them. */
final class Dates
{
    /** True only for a real day written exactly so: `2026-02-30` and `2026-2-3` are not dates. */
    public static function valid(mixed $value): bool
    {
        if (!is_string($value) || preg_match('~^\d{4}-\d{2}-\d{2}$~', $value) !== 1) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return false;
        }

        return $date->format('Y-m-d') === $value;
    }

    /** The value when it is a valid date, otherwise null. */
    public static function orNull(mixed $value): ?string
    {
        return self::valid($value) ? $value : null;
    }
}
