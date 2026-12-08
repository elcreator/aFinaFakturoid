<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Proforma;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * When a proforma is issued (spec §11.2, `proforma.trigger`):
 *
 * - `manual` (default): by an operator only (console, ProformaActions);
 * - `on_order`: also when an order is created or updated with a payment method `proforma.methods` names (a list of
 *   the shop's method codes, or a map of codes to `bank_transfer`); with no list, a method of kind `bank_transfer`.
 *   Needs the payment method on the kernel's order snapshot (K45); without it the trigger stays manual and the check
 *   reports `payment_method_unknown`;
 * - `off`: never, not even by hand.
 */
final class ProformaTrigger
{
    public const MANUAL = 'manual';
    public const ON_ORDER = 'on_order';
    public const OFF = 'off';

    /** @internal tests only: pretends the kernel has (true) or lacks (false) the payment method on the snapshot */
    public static ?bool $supportOverride = null;

    /** Whether the kernel's order snapshot carries the payment method (K45). */
    public static function supported(): bool
    {
        return self::$supportOverride ?? property_exists(OrderSnapshot::class, 'paymentMethod');
    }

    /** The trigger in effect: an unknown value or `on_order` without K45 is `manual`. */
    public static function effective(mixed $setting): string
    {
        return match (true) {
            $setting === self::OFF => self::OFF,
            $setting === self::ON_ORDER && self::supported() => self::ON_ORDER,
            default => self::MANUAL,
        };
    }

    public static function automatic(Connection $connection, Settings $settings): bool
    {
        return self::effective($settings->get($connection, 'proforma.trigger', self::MANUAL)) === self::ON_ORDER;
    }

    /** Whether the order's payment method asks for a proforma under `on_order`. */
    public static function qualifies(Connection $connection, Settings $settings, OrderSnapshot $order): bool
    {
        $method = self::supported() && property_exists($order, 'paymentMethod') ? $order->paymentMethod : null;

        if (!$method instanceof PaymentMethod) {
            return false;
        }

        $methods = $settings->get($connection, 'proforma.methods', []);
        $methods = is_array($methods) ? $methods : [];

        if ($methods === []) {
            return $method->kind === PaymentMethod::BANK_TRANSFER;
        }

        if (array_is_list($methods)) {
            return in_array($method->code, array_map(static fn ($c) => is_scalar($c) ? (string) $c : '', $methods), true);
        }

        return ($methods[$method->code] ?? null) === PaymentMethod::BANK_TRANSFER;
    }
}
