<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mappings;

use Elcreator\aFina\Connectors\MappingCheckFailed;
use Elcreator\aFinaFakturoid\Exceptions\AuthFailed;
use Elcreator\aFinaFakturoid\Exceptions\ConnectionInactive;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotConnected;
use Elcreator\aFinaFakturoid\Exceptions\NotFound;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;

/**
 * Read-only lookups of a Fakturoid account for checking mapping values, each asked once per instance (one check
 * run, one import). A failure that is not an answer about the value is MappingCheckFailed: the value stays unchecked.
 */
final class AccountLookups
{
    /** @var list<array<string, mixed>>|null */
    private ?array $numberFormats = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $bankAccounts = null;

    /** @var array<int, array<string, mixed>|false|string> item, false when unknown, or the refusal code */
    private array $items = [];

    public function __construct(private readonly FakturoidClient $client)
    {
    }

    /** @return list<array<string, mixed>> */
    public function numberFormats(): array
    {
        return $this->numberFormats ??= $this->list('number_formats/invoices.json');
    }

    /** @return list<array<string, mixed>> */
    public function bankAccounts(): array
    {
        return $this->bankAccounts ??= $this->list('bank_accounts.json');
    }

    /**
     * @return array<string, mixed>|false|string the item, false when the account has no such item, or the package
     *         code of a refusal by the plan (`PLAN_UPGRADE_REQUIRED`)
     */
    public function inventoryItem(int $id): array|false|string
    {
        if (!array_key_exists($id, $this->items)) {
            try {
                $this->items[$id] = $this->client->get("inventory_items/{$id}.json")->data;
            } catch (NotFound) {
                $this->items[$id] = false;
            } catch (PolicyRefused $e) {
                $this->items[$id] = $e->errorCode;
            } catch (FakturoidException $e) {
                throw self::failed($e);
            }
        }

        return $this->items[$id];
    }

    /** @return list<array<string, mixed>> */
    private function list(string $path): array
    {
        try {
            $data = $this->client->get($path)->data;
        } catch (FakturoidException $e) {
            throw self::failed($e);
        }

        return array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private static function failed(FakturoidException $e): MappingCheckFailed
    {
        $reason = $e instanceof AuthFailed || $e instanceof NotConnected || $e instanceof ConnectionInactive || $e instanceof PolicyRefused
            ? MappingCheckFailed::PERMISSION_DENIED
            : ($e->retryable() ? MappingCheckFailed::UNAVAILABLE : MappingCheckFailed::FAILED);

        return new MappingCheckFailed($reason, $e->deliveryReason());
    }
}
