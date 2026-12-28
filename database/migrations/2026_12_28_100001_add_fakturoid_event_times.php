<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * When a payment was sent, an order cancelled, a refund resolved and a review raised or closed, as whole seconds since
 * 1970 UTC beside the older columns, which keep their values (Support\Times). A cancellation, a resolution and a review
 * keep their time zone too; older rows get the website's of now, marked `assumed`. A row in the hour the clocks repeat
 * keeps its seconds empty and is named in the log. A second run changes nothing; one that stopped halfway goes on.
 * With an aFina before 0.1.89 only the columns are added.
 */
return new class () extends Migration {
    /** table => [zone column or null, [older column => its seconds]] */
    private const TABLES = [
        'fakturoid_payment_intents' => [null, ['first_sent_at' => 'first_sent_ts', 'sent_at' => 'sent_ts']],
        'fakturoid_cancellation_waits' => ['day_zone', ['cancelled_at' => 'cancelled_ts', 'waiting_since' => 'waiting_since_ts']],
        // Not day_zone: `refunded_on` is a day in `fakturoid.timezone`.
        'fakturoid_refunds' => ['resolved_zone', ['resolved_at' => 'resolved_ts']],
        'fakturoid_reviews' => ['day_zone', ['created_at' => 'created_ts', 'updated_at' => 'updated_ts']],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => [$zone, $moments]) {
            foreach ($moments as $seconds) {
                if (!Schema::hasColumn($table, $seconds)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
                }
            }

            foreach ($zone === null ? [] : [$zone => 64, $zone . '_from' => 8] as $column => $length) {
                if (!Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
                }
            }

            if (!class_exists(EventTime::class)) {
                continue;
            }

            if ($zone !== null) {
                // First: a later run then reads the rest in the same zone, whatever the website's is by then.
                $assumed = EventTime::zone(null, EventTime::ASSUMED);
                DB::table($table)->whereNull($zone)->when($table === 'fakturoid_refunds', static fn ($q) => $q->whereNotNull('resolved_at'))
                    ->update([$zone => $assumed['day_zone'], $zone . '_from' => $assumed['day_zone_from']]);
            }

            foreach ($moments as $older => $seconds) {
                $this->fill($table, $zone, $older, $seconds);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => [$zone, $moments]) {
            foreach ([...array_values($moments), ...($zone === null ? [] : [$zone, $zone . '_from'])] as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }

    private function fill(string $table, ?string $zone, string $older, string $seconds): void
    {
        $refunds = $table === 'fakturoid_refunds';
        $columns = ['id', $older, ...($zone === null ? [] : [$zone . ' as day_zone']), ...($refunds ? ['decision'] : [])];

        DB::table($table)->select($columns)->whereNotNull($older)->whereNull($seconds)
            ->chunkById(500, static function ($rows) use ($table, $older, $seconds, $refunds) {
                $unclear = [];

                foreach ($rows as $row) {
                    // A resolution was written in UTC, only "no correction is due" in local time (RefundLog::resolvedAt()).
                    $moments = EventTime::moments((string) $row->{$older}, $refunds && $row->decision !== 'not_due' ? 'UTC' : EventTime::zoneOf($row));

                    if (count($moments) > 1) {
                        $unclear[] = (int) $row->id;
                    } else {
                        DB::table($table)->where('id', $row->id)->where($older, $row->{$older})->whereNull($seconds)
                            ->update([$seconds => $moments[0]->getTimestamp()]);
                    }
                }

                $app = Container::getInstance();

                if ($unclear !== [] && $app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning("aFinaFakturoid: {$table}.{$older} of these rows is in the hour the clocks repeat; its seconds stay empty.",
                        ['ids' => $unclear]);
                }
            });
    }
};
