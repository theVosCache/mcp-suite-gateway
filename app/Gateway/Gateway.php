<?php

declare(strict_types=1);

namespace App\Gateway;

use Phar;
use TheVosCache\McpSuite\Common\Tool;

/**
 * Who this tool is, for the shared packages: the command name, the home folder (~/.mcp-gateway), the settings prefix
 * (MCP_GATEWAY_) and where its releases come from.
 */
final class Gateway
{
    public static function tool(): Tool
    {
        return new Tool(
            'mcp-gateway',
            displayName: 'mcp-gateway',
            repository: 'theVosCache/mcp-suite-gateway',
            asset: 'mcp-gateway',
        );
    }

    /**
     * How to run this gateway again (for the service, launchd and the workers): the PHAR, or php with the checkout's
     * entry script. Arguments follow.
     *
     * @return list<string>
     */
    public static function command(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [$phar] : [PHP_BINARY, base_path('mcp-gateway')];
    }
}
