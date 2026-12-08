<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Inbound\Webhooks;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/** Replaces the webhook token (spec §16.1); the old one is accepted until Fakturoid takes the new one. */
class WebhooksRotateCommand extends Command
{
    protected $signature = 'fakturoid:webhooks:rotate {connection : Connection id or account slug}';

    protected $description = 'Replace the token of the Fakturoid webhook of a connection.';

    public function handle(FakturoidConnections $connections, Webhooks $webhooks): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            $result = $webhooks->rotate($connection);
        } catch (\LogicException $e) {
            $this->error(Lang::get($e->getMessage()));

            return self::FAILURE;
        } catch (InDoubt|Transient $e) {
            $this->error($e->deliveryReason());
            $this->line(Lang::get('console_webhooks_rotate_doubt'));

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $this->line(Lang::get('console_webhooks_rotate_refused'));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_webhooks_rotated', ['id' => $result['id']]));

        return self::SUCCESS;
    }
}
