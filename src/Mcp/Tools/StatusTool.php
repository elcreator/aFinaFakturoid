<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mcp\Tools;

use Elcreator\aFinaFakturoid\Mcp\FakturoidTool;
use Elcreator\aFinaFakturoid\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('fakturoid.status')]
#[Description('Read-only, from stored state (no request to Fakturoid, no quota used). The Fakturoid connections at a glance: account, environment and status, the plan, the monthly request quota (used, limit, share, about how many orders are left), polling (this instance polls, the interval, whether a poll is due), the deliveries of the connection by status (the queue), and its open reviews by code (read them with afina.review.list; decide one with afina.review.act when it offers actions). Start here.')]
#[IsReadOnly]
class StatusTool extends FakturoidTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->status($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id or account slug; every Fakturoid connection when omitted'),
        ];
    }
}
