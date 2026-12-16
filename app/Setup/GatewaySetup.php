<?php

declare(strict_types=1);

namespace App\Setup;

use DateTimeZone;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Setup\Setting;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;

/**
 * What `mcp-gateway setup` asks and does. The settings grow per phase.
 */
final class GatewaySetup implements SetupDefinition
{
    public function settings(): array
    {
        return [
            new Setting(
                'MCP_GATEWAY_TIMEZONE',
                'timezone',
                'Your time zone, for the times mcp-gateway shows (empty: the system zone)',
                default: '',
                check: fn (string $zone): ?string => $zone === '' || in_array($zone, DateTimeZone::listIdentifiers(), true)
                    ? null
                    : "'{$zone}' is not a time zone, such as Europe/Amsterdam.",
            ),
        ];
    }

    public function afterSetup(Command $command): bool
    {
        return true;
    }

    public function allowedBeforeSetup(): array
    {
        return [];
    }
}
