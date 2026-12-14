<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mcp\Tools;

use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaFakturoid\Mcp\FakturoidTool;
use Elcreator\aFinaFakturoid\Mcp\Operations;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('fakturoid.poll')]
#[Description('Queue a Fakturoid poll now (the same as `fakturoid:poll --now`): the worker then reads payments and document changes made in Fakturoid for the connection. Uses Fakturoid API quota (see fakturoid.status). Answers how many polls were queued; connections this instance does not poll, or that are not active, are skipped. Pass now=false to queue only the connections whose interval has come. Needs the afina_manage permission. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder. Recorded with the manager as `mcp:<id>`.')]
#[IsDestructive(false)]
#[IsIdempotent]
class PollTool extends FakturoidTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->poll($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id or account slug; every connection when omitted'),
            'now' => $schema->boolean()->description('Poll whatever the interval (default true); false queues only the connections that are due'),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
        ];
    }
}
