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

#[Name('fakturoid.proforma.issue')]
#[Description('Issue the Fakturoid proforma (payment request) of one shop order now, in the connection the order routes to (the same as `fakturoid:proforma`); it is then watched for its payment. A number is used in Fakturoid, and when proformas are on in aFina\'s E-mail tab (on an aFina without that tab: with the setting `proforma.email` on) the payment request is emailed to the buyer (off by default: then nobody sends it by itself): only on the owner\'s explicit decision. By default tell them the order and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Safe to repeat: a proforma already issued for the order is found and returned, never issued twice. A refusal comes with its code, such as PROFORMA_DISABLED when proforma.trigger is off, and a review the order raises is answered as a conflict with its code. Needs the afina_manage permission. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent". Recorded with the manager as `mcp:<id>`.')]
#[IsDestructive(false)]
#[IsIdempotent]
class ProformaIssueTool extends FakturoidTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->proformaIssue($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Shop order id, such as 1001')->required(),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
