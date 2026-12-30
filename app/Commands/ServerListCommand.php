<?php

declare(strict_types=1);

namespace App\Commands;

final class ServerListCommand extends GatewayCommand
{
    protected $signature = 'server:list {--json : The servers as JSON}';

    protected $description = 'List the upstream servers';

    public function handle(): int
    {
        $answer = $this->callService('server.list');
        if ($answer === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($answer);

            return self::SUCCESS;
        }
        if ($answer['servers'] === []) {
            $this->line('No servers yet. Add one with `mcp-gateway server:add`.');

            return self::SUCCESS;
        }

        $this->table(['Server', 'Group', 'Type', 'Runs', 'Auth'], array_map(fn (array $server): array => [
            $server['name'],
            $server['group'] ?? '',
            $server['type'],
            $server['type'] === 'stdio' ? trim($server['command'].' '.implode(' ', $server['args'])) : $server['url'],
            $server['auth'],
        ], $answer['servers']));

        return self::SUCCESS;
    }
}
