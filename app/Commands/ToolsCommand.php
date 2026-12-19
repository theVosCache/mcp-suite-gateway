<?php

declare(strict_types=1);

namespace App\Commands;

final class ToolsCommand extends GatewayCommand
{
    protected $signature = 'tools {server : The server} {--refresh : Connect once and fill the cache first}';

    protected $description = 'Show the cached tools of a server, or fill the cache with --refresh';

    public function handle(): int
    {
        if ($this->option('refresh')) {
            $answer = $this->callService('tools.refresh', ['server' => $this->argument('server')]);
            if ($answer === null) {
                return self::FAILURE;
            }
            $this->info("{$answer['server']}: ".count($answer['tools']).' tools cached.');
            foreach ($answer['tools'] as $tool) {
                $this->line("  {$tool}");
            }

            return self::SUCCESS;
        }

        $servers = $this->callService('server.list');
        if ($servers === null) {
            return self::FAILURE;
        }
        $matching = array_values(array_filter($servers['servers'], fn (array $server): bool => $server['name'] === $this->argument('server')));
        $server = $matching[0] ?? null;
        if ($server === null) {
            $this->sayError("There is no server named {$this->argument('server')}.");

            return self::FAILURE;
        }
        if ($server['tools'] === null) {
            $this->line("{$server['name']}: no tools cached yet. Run `mcp-gateway tools {$server['name']} --refresh`.");

            return self::SUCCESS;
        }
        $this->line("{$server['name']}: {$server['tools']} tools cached.");
        foreach ($server['tool_names'] ?? [] as $tool) {
            $this->line("  {$tool}");
        }

        return self::SUCCESS;
    }
}
