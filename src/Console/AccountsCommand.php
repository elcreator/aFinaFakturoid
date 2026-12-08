<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Illuminate\Console\Command;

/**
 * Lists the accounts the credentials of a connection can use (`GET /user.json`, A.3): slug, name and company id,
 * to find the slug a connection needs. Nothing about the user of the credentials is shown (no name, no email).
 */
class AccountsCommand extends Command
{
    protected $signature = 'fakturoid:accounts {connection : Connection id or account slug}';

    protected $description = 'List the Fakturoid accounts (slug, name, company id) the credentials of a connection can use.';

    public function handle(FakturoidConnections $connections, FakturoidClients $clients): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            // The slug may be the very thing that is wrong: /user.json does not need it.
            $client = $clients->forConnection($connection, $clients->tokens($connection, true), false, true);
            $accounts = $client->get('/user.json')->data['accounts'] ?? [];
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());

            return self::FAILURE;
        }

        $rows = [];

        foreach (is_array($accounts) ? $accounts : [] as $account) {
            if (!is_array($account)) {
                continue;
            }

            $slug = (string) ($account['slug'] ?? '');
            $rows[] = [$slug, (string) ($account['name'] ?? ''), (string) ($account['registration_no'] ?? ''), $slug === $connection->accountKey() ? 'this connection' : ''];
        }

        if ($rows === []) {
            $this->line('[fakturoid:accounts] the credentials can use no account.');

            return self::FAILURE;
        }

        $this->table(['Slug', 'Name', 'Company id', ''], $rows);

        return self::SUCCESS;
    }
}
