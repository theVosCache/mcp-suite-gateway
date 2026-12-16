<?php

declare(strict_types=1);

namespace App\Commands;

final class ServerRemoveCommand extends GatewayCommand
{
    protected $signature = 'server:remove {name : The server to remove}';

    protected $description = 'Remove an upstream server (and take it out of its profiles)';

    public function handle(): int
    {
        if ($this->callService('server.remove', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }
        $this->info("Removed server {$this->argument('name')}.");

        return self::SUCCESS;
    }
}
