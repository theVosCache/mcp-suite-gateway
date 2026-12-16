<?php

declare(strict_types=1);

namespace App\Commands;

final class ProfileListCommand extends GatewayCommand
{
    protected $signature = 'profile:list {--json : The profiles as JSON}';

    protected $description = 'List the profiles (named sets of servers)';

    public function handle(): int
    {
        $answer = $this->callService('profile.list');
        if ($answer === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($answer);

            return self::SUCCESS;
        }
        if ($answer['profiles'] === []) {
            $this->line('No profiles yet. Add one with `mcp-gateway profile:add <name> <server> ...`.');

            return self::SUCCESS;
        }
        $this->table(['Profile', 'Servers'], array_map(
            fn (array $profile): array => [$profile['name'], implode(', ', $profile['servers'])],
            $answer['profiles'],
        ));

        return self::SUCCESS;
    }
}
