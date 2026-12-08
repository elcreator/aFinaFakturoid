<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Console;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Manager\OAuthCallback;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Console\Command;

/**
 * Tests Fakturoid connections through the kernel (the same check as "Test connection", recorded with the
 * connection) and prints its steps with their codes, the plan, the monthly quota, the environment and the redirect
 * URL to register in the Fakturoid OAuth app (aFina's one OAuth callback). Never prints secrets or personal data.
 */
class DoctorCommand extends Command
{
    protected $signature = 'fakturoid:doctor {connection? : Connection id or account slug; every Fakturoid connection when omitted}';

    protected $description = 'Test Fakturoid connections and show their readiness: check steps, plan, quota and environment.';

    public function handle(FakturoidConnections $connections, ConnectionManager $manager, FakturoidClients $clients): int
    {
        $wanted = (string) ($this->argument('connection') ?? '');

        if ($wanted !== '') {
            $target = $connections->resolve($wanted);

            if (is_string($target)) {
                $this->error($target);

                return self::FAILURE;
            }

            $targets = [$target];
        } else {
            $targets = $connections->all();
        }

        if ($targets === []) {
            $this->line('[fakturoid:doctor] ' . Lang::get('console_no_connection'));

            return self::SUCCESS;
        }

        $healthy = true;

        foreach ($targets as $connection) {
            $healthy = $this->report($connection, $manager, $clients) && $healthy;
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function report(Connection $connection, ConnectionManager $manager, FakturoidClients $clients): bool
    {
        try {
            $saved = $manager->test($connection->id(), 'cli');
        } catch (ConnectionException $e) {
            $this->line("[fakturoid:doctor] {$connection->accountKey()} ({$connection->environment()}): {$e->getMessage()}");

            return false;
        }

        $current = $saved->connection;
        $check = $saved->check;
        $this->line("[fakturoid:doctor] {$current->accountKey()} ({$current->environment()}, {$current->id()}): {$current->status()}");
        $this->line('  ' . $check->message);

        // The quota values of the check are summed up on one line below.
        foreach (array_diff_key($check->checks, array_flip(['plan', 'quota_used', 'quota_limit', 'orders_left'])) as $step => $value) {
            $this->line("  {$step}: " . self::scalar($value));
        }

        $usage = $clients->quota()->usage($current);
        $this->line('  plan: ' . (AccountSnapshots::plan($current) ?? 'unknown'));
        $this->line(sprintf(
            '  quota %s: %d of %s requests used%s, about %s MVP orders left; poll every %d min',
            $usage['month'],
            $usage['used'],
            $usage['limit'] ?? 'unknown',
            $usage['share'] === null ? '' : ' (' . round($usage['share'] * 100) . ' %)',
            $usage['orders_left'] ?? 'unknown',
            $clients->quota()->pollInterval($current),
        ));

        try {
            $host = (string) parse_url($clients->config($current, false)->baseUrl, PHP_URL_HOST);
        } catch (FakturoidException $e) {
            $host = $e->errorCode;
        }

        $this->line("  environment: {$current->environment()}, Fakturoid host: {$host}");
        $callback = OAuthCallback::url();
        $this->line('  ' . ($callback === '' ? Lang::get('console_redirect_uri_none') : Lang::get('console_redirect_uri', ['uri' => $callback])));

        if ($callback !== '' && OAuthCallback::local($callback)) {
            $this->line('  ' . Lang::get('console_redirect_uri_local'));
        }

        return in_array($current->status(), ['active', 'degraded'], true);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => 'unknown',
            is_bool($value) => $value ? 'yes' : 'no',
            $value === '' => '-',
            default => (string) $value,
        };
    }
}
