<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Support;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * The `custom_id` values the package writes to Fakturoid ("identifier in your application", A.11). Each names the
 * order source, since two sources may use the same local id for different records, and each is bounded once here,
 * so create, lookup, operations and their recovery all use the value Fakturoid stores.
 */
final class CustomIds
{
    public const MAX = 255;

    /** `evo:<site>:<source>:order:<localId>`, the custom_id of an order's invoice. */
    public static function order(string $site, OrderSnapshot $order): string
    {
        return self::bounded("evo:{$site}:{$order->source}:order:{$order->localId}");
    }

    /** `evo:<site>:<source>:order:<localId>:proforma`, the custom_id of an order's proforma (one per order, spec §11.7). */
    public static function proforma(string $site, OrderSnapshot $order): string
    {
        return self::bounded("evo:{$site}:{$order->source}:order:{$order->localId}:proforma");
    }

    /** `evo:<site>:<source>:order:<localId>:final`, the custom_id of the final invoice that settles a proforma's tax documents (§11.4). */
    public static function finalInvoice(string $site, OrderSnapshot $order): string
    {
        return self::bounded("evo:{$site}:{$order->source}:order:{$order->localId}:final");
    }

    /**
     * `evo:<site>:<source>:order:<localId>:correction:<ref>`, the custom_id of a correction of the order's invoice (FK09):
     * `<ref>` is the refund's fact, or `cancel` for the correction of a cancelled order; one order of a refund of
     * several is `…:correction-allocation:<ref>`.
     */
    /** `$split`: one order's ref of a refund of several orders, apart from any fact id. */
    public static function correction(string $site, OrderSnapshot $order, string $ref, bool $split = false): string
    {
        return self::bounded("evo:{$site}:{$order->source}:order:{$order->localId}:correction" . ($split ? '-allocation' : '') . ":{$ref}");
    }

    /**
     * A custom_id of at most MAX bytes: as it is when it fits, else its readable start and the SHA-256 of the whole
     * value, so two long ids with the same start stay apart.
     */
    public static function bounded(string $customId): string
    {
        if (strlen($customId) <= self::MAX) {
            return $customId;
        }

        $hash = hash('sha256', $customId);

        return mb_strcut($customId, 0, self::MAX - strlen($hash) - 1, 'UTF-8') . ':' . $hash;
    }
}
