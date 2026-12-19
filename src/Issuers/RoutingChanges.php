<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Issuers;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Support\Settings;

/**
 * Tells aFina when what FakturoidIssuer::accepts() depends on has changed (`routing.rules`, `orders.commerce_source`,
 * which connections there are), so the orders nobody was chosen for are decided again. aFina sees only its own rules
 * and whether Fakturoid issues at all. Run by `fakturoid:poll` every minute.
 */
final class RoutingChanges
{
    /** @param \Closure(): ?DocumentIssuers $issuers null: an aFina without document issuers */
    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly Settings $settings,
        private readonly CheckpointRepository $checkpoints,
        private readonly \Closure $issuers,
    ) {
    }

    /** @return list<string> the environments whose undecided orders were woken */
    public function refresh(): array
    {
        $issuers = ($this->issuers)();

        if ($issuers === null) {
            return [];
        }

        $all = $this->connections->all();
        $woken = [];

        foreach (FakturoidConnections::ENVIRONMENTS as $environment) {
            $connections = array_values(array_map(
                fn (Connection $c) => [$c->id(), $c->accountKey(), $c->configKey(), $c->status() === 'disabled', $this->settings->get($c, 'orders.commerce_source')],
                array_filter($all, static fn (Connection $c) => $c->environment() === $environment),
            ));
            $state = hash('sha256', (string) json_encode([$this->settings->get(null, 'routing.rules'), $connections], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $scope = new CheckpointScope('fakturoid.issuer', 'routing', environment: $environment);

            if (($this->checkpoints->get($scope)?->cursor['state'] ?? null) === $state) {
                continue;
            }

            // Woken before it is remembered: a stop in between wakes once more instead of never.
            $issuers->rulesChanged($environment);
            $this->checkpoints->locked($scope, static fn () => ['state' => $state]);
            $woken[] = $environment;
        }

        return $woken;
    }
}
