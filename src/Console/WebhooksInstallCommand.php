<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Inbound\Webhooks;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Creates (or updates) the connection's webhook in Fakturoid (spec §16.1). Without webhooks on the plan, or before
 * Fakturoid approves the app (A.25), it explains why; the connection is polled either way. The token is never shown.
 */
class WebhooksInstallCommand extends Command
{
    protected $signature = 'fakturoid:webhooks:install {connection : Connection id or account slug} {--url= : Base URL of the site (default: the CMS site URL)}';

    protected $description = 'Create or update the Fakturoid webhook of a connection.';

    public function handle(FakturoidConnections $connections, Webhooks $webhooks): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            $url = Webhooks::url($connection, $this->option('url') ?: Webhooks::siteUrl());
        } catch (\InvalidArgumentException $e) {
            $this->error(Lang::get($e->getMessage()));

            return self::FAILURE;
        }

        if (preg_match('~^https?://(localhost|127\.|\[::1\])~i', $url) === 1) {
            $this->warn(Lang::get('console_webhooks_local'));
        }

        try {
            $result = $webhooks->install($connection, $url);
        } catch (PolicyRefused $e) {
            $this->error(Lang::get($e->errorCode === 'PLAN_UPGRADE_REQUIRED' ? 'console_webhooks_plan' : 'console_webhooks_unapproved'));
            $this->line(Lang::get('console_webhooks_polling'));

            return self::FAILURE;
        } catch (FakturoidException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        $this->info(Lang::get($result['created'] ? 'console_webhooks_created' : 'console_webhooks_updated', ['id' => $result['id'], 'url' => $result['url']]));

        return self::SUCCESS;
    }
}
