<?php

declare(strict_types=1);

namespace App\Commands;

use App\Gateway\Tui\ApiBackend;
use App\Gateway\Tui\GatewayScreen;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Tui\TerminalRunner;
use TheVosCache\McpSuite\Tui\TimingLog;

final class TuiCommand extends Command
{
    protected $signature = 'tui';

    protected $description = 'Manage the gateway in the terminal: sessions, servers, profiles, secrets, logins, logs';

    public function handle(ServiceDefinition $definition, HomeFolder $home): int
    {
        if (! TerminalRunner::isInteractive()) {
            $this->error('The interface needs an interactive terminal.');

            return self::FAILURE;
        }

        TimingLog::defaults('MCP_GATEWAY', $home->path);
        $backend = new ApiBackend($definition->client(['client' => 'tui', 'name' => 'mcp-gateway tui']));
        GatewayScreen::viewer($backend, TimingLog::fromEnvironment())->run(new TerminalRunner);

        return self::SUCCESS;
    }
}
