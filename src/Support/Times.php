<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

use Carbon\Carbon;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\ConnectionInterface;

/**
 * Moments of the package's rows as aFina keeps them (EventTime, aFina 0.1.89 and later): whole seconds since 1970 UTC in
 * `<name>_ts` beside the older local-time column `<name>`, and the time zone of an event. With an older aFina only
 * `<name>` counts, as before; its seconds are emptied then, so they are never stale. Works before the migration ran too.
 */
final class Times
{
    /** Which way a fraction goes, and which moment counts when a row allows more than one (EventTime). */
    public const EARLIER = 'earlier';
    public const LATER = 'later';

    /**
     * The columns of a moment to write; null empties them.
     *
     * @return array<string, Carbon|int|null>
     */
    public static function columns(ConnectionInterface $db, string $table, string $name, ?\DateTimeInterface $at, string $side = self::EARLIER): array
    {
        $local = [$name => $at === null ? null : Carbon::instance($at)->setTimezone(date_default_timezone_get())];
        $seconds = self::seconds($name);

        return match (true) {
            !self::has($db, $table, $seconds) => $local,
            !class_exists(EventTime::class) => $local + [$seconds => null],
            default => EventTime::columns($name, $at, $side),
        };
    }

    /**
     * The zone columns of an event recorded now; `$zone` and `$from` when they were kept with it elsewhere.
     *
     * @param string $column `day_zone`, or `<name>_zone` where the row holds days of another zone too
     * @return array<string, ?string>
     */
    public static function zone(ConnectionInterface $db, string $table, string $column = 'day_zone', ?string $zone = null, ?string $from = null): array
    {
        if (!class_exists(EventTime::class) || !self::has($db, $table, $column)) {
            return [];
        }

        $kept = $zone !== null && EventTime::isZone($zone) ? EventTime::zone($zone, $from ?? EventTime::ASSUMED) : EventTime::zone();

        return [$column => $kept['day_zone'], $column . '_from' => $kept['day_zone_from']];
    }

    /** The moment of `<name>`, of both columns when they disagree the one on `$side`; null without a time. */
    public static function read(object $row, string $name, string $side): ?Carbon
    {
        if (($row->{$name} ?? null) === null) {
            return null;
        }

        return self::local(class_exists(EventTime::class) ? EventTime::read($row, $name, $side) : Carbon::parse((string) $row->{$name}));
    }

    /** The moment of a past event nobody changes later: its seconds alone when the row has them. */
    public static function fixed(object $row, string $name, string $side = self::EARLIER): ?Carbon
    {
        if (($row->{$name} ?? null) === null) {
            return null;
        }

        return self::local(class_exists(EventTime::class) ? EventTime::fixed($row, $name, $side) : Carbon::parse((string) $row->{$name}));
    }

    /** The moment in the zone kept with the row, for a local-time column written later than the zone. */
    public static function inZoneOf(object $row, Carbon $at): Carbon
    {
        return class_exists(EventTime::class) && isset($row->day_zone) ? $at->copy()->setTimezone(EventTime::zoneOf($row)) : $at;
    }

    /** Whether the row's `<name>` is this moment, in whole seconds; also when an older worker wrote it alone. */
    public static function same(object $row, string $name, \DateTimeInterface $at): bool
    {
        if (!class_exists(EventTime::class)) {
            return Carbon::parse((string) $row->{$name})->getTimestamp() === $at->getTimestamp();
        }

        if (isset($row->{self::seconds($name)}) && !EventTime::stale($row, $name)) {
            return (int) $row->{self::seconds($name)} === $at->getTimestamp();
        }

        foreach (EventTime::moments((string) $row->{$name}, EventTime::zoneOf($row)) as $moment) {
            if ($moment->getTimestamp() === $at->getTimestamp()) {
                return true;
            }
        }

        return false;
    }

    /** `2026-12-08 11:00:00 Europe/Prague`: a moment as a person reads it, in the kept zone, else the application's. */
    public static function text(?\DateTimeInterface $at, ?string $zone = null): string
    {
        if ($at === null) {
            return '-';
        }

        $zone = $zone !== null && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $zone : date_default_timezone_get();

        return Carbon::instance($at)->setTimezone($zone)->format('Y-m-d H:i:s') . ' ' . $zone;
    }

    /** `sent_ts` of `sent_at`, `waiting_since_ts` of `waiting_since`. */
    public static function seconds(string $name): string
    {
        return (str_ends_with($name, '_at') ? substr($name, 0, -3) : $name) . '_ts';
    }

    public static function has(ConnectionInterface $db, string $table, string $column): bool
    {
        return $db->getSchemaBuilder()->hasColumn($table, $column);
    }

    private static function local(?\DateTimeInterface $at): ?Carbon
    {
        return $at === null ? null : Carbon::instance($at)->setTimezone(date_default_timezone_get());
    }
}
