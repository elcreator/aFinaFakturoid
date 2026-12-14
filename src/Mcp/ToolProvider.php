<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mcp;

use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aFinaFakturoid to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service provider
 * registers this class only when eMCP is installed, so nothing under Mcp is loaded on a site without it. The tools
 * join aFina's server unless `mcp.server` names another.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [Tools\StatusTool::class, Tools\InvoiceIssueTool::class, Tools\ProformaIssueTool::class, Tools\PollTool::class];

    public function server(): string
    {
        $app = Container::getInstance();

        if (!$app->bound('config')) {
            return 'content';
        }

        $server = (string) $app['config']->get('cms.settings.' . aFinaFakturoidServiceProvider::NAME . '.mcp.server', '');

        return $server !== '' ? $server : (string) $app['config']->get('cms.settings.aFina.mcp.server', 'content');
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}
