<?php

declare(strict_types=1);

namespace App;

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
}
