<?php

declare(strict_types=1);

namespace App\Commands;

final class LogoutCommand extends GatewayCommand
{
    protected $signature = 'logout {server : The OAuth server to log out of}';

    protected $description = 'Drop the OAuth tokens of a server';

    public function handle(): int
    {
        if ($this->callService('logout', ['server' => $this->argument('server')]) === null) {
            return self::FAILURE;
        }
        $this->info("Logged out of {$this->argument('server')}.");

        return self::SUCCESS;
    }
}
