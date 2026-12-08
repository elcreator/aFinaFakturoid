<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Items;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Account\Plans;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\MappingDomains;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * The inventory link of an invoice line (spec §8.1, `items.mode`):
 *
 * - `adhoc`: none; with `items.require_inventory` every line is UNMAPPED_PRODUCT (an unknown mode likewise);
 * - `sku`: `sku` = the variant SKU, else the SKU; Fakturoid loads its inventory item and the package's own line
 *   fields override it (A.15). Only with `items.require_inventory` is the item looked up first, so a missing one is
 *   UNMAPPED_PRODUCT instead of whatever Fakturoid does with an unknown SKU;
 * - `mapped`: `inventory_item_id` from the mapping `fakturoid.item` `sku:<sku>` (checked against Fakturoid when it is
 *   saved or by `fakturoid:mappings:check`, not per order).
 *
 * On a plan without inventory (below Na maximum) lines go ad hoc; with `require_inventory` that is
 * PLAN_UPGRADE_REQUIRED. Name, quantity, price and VAT of the line are the invoice builder's.
 */
final class LineItems
{
    public function __construct(private readonly FakturoidMappings $mappings, private readonly Settings $settings)
    {
    }

    /**
     * @param string $source the order's source, for source-scoped `fakturoid.item` mappings
     * @return array{sku?: string, inventory_item_id?: int}
     */
    public function link(Connection $connection, string $source, OrderLine $line, FakturoidClient $client): array
    {
        $mode = (string) $this->settings->get($connection, 'items.mode', 'adhoc');
        $required = (bool) $this->settings->get($connection, 'items.require_inventory', false);

        if (!in_array($mode, ['sku', 'mapped'], true)) {
            if ($required) {
                throw new OrderRefused(OrderRefused::UNMAPPED_PRODUCT, "Line {$line->lineKey} links no inventory item: items.mode is {$mode}, which links none, and items.require_inventory is on.");
            }

            return [];
        }

        if (Plans::features(AccountSnapshots::plan($connection))['inventory'] === false) {
            if ($required) {
                throw new OrderRefused(OrderRefused::PLAN_UPGRADE_REQUIRED, 'items.require_inventory is on, but the Fakturoid plan of the account has no inventory (it needs Na maximum).');
            }

            return [];
        }

        $sku = trim((string) ($line->variantSku ?: $line->sku));

        if ($sku === '') {
            return $required ? throw self::unmapped($line, '') : [];
        }

        if ($mode === 'mapped') {
            $id = $this->mappings->inventoryItemId($connection, $sku, $source);

            return $id !== null ? ['inventory_item_id' => $id] : ($required ? throw self::unmapped($line, $sku) : []);
        }

        if ($required) {
            $items = array_filter($client->paginate('inventory_items.json', ['sku' => $sku]), static fn (array $i) => ($i['sku'] ?? null) === $sku);

            if ($items === []) {
                throw self::unmapped($line, $sku);
            }
        }

        return ['sku' => $sku];
    }

    private static function unmapped(OrderLine $line, string $sku): OrderRefused
    {
        return new OrderRefused(OrderRefused::UNMAPPED_PRODUCT, $sku === ''
            ? "Line {$line->lineKey} has no SKU, and items.require_inventory is on."
            : "Line {$line->lineKey}: Fakturoid has no inventory item for " . MappingDomains::ITEM . ":sku:{$sku}.");
    }
}
