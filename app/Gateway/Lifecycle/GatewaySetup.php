<?php

declare(strict_types=1);

namespace App\Gateway\Lifecycle;

use DateTimeZone;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Setup\Setting;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;

/**
 * What `mcp-gateway setup` asks and does: the time zone, then the launchd agent. The settings grow per phase.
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

    /**
     * On macOS: install the launchd agent that keeps the service running (it refreshes OAuth tokens on a timer).
     */
    public function afterSetup(Command $command): bool
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $command->warn('No launchd here: start the service with `mcp-gateway serve:start`; a client starts it when it is not running.');

            return true;
        }

        return $command->call('service:install') === Command::SUCCESS;
    }

    /**
     * The service needs no settings, and launchd starts it while setup is still running (before the flag is written).
     */
    public function allowedBeforeSetup(): array
    {
        return ['serve:start', 'serve:stop', 'serve', 'stop'];
    }
}
