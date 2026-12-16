<?php

declare(strict_types=1);

namespace App\Commands;

class ProfileAddCommand extends GatewayCommand
{
    protected $signature = 'profile:add {name : The profile name, such as personal} {servers* : Its servers}';

    protected $description = 'Add a profile: a named set of servers a session can pick';

    protected string $method = 'profile.add';

    protected string $done = 'Added';

    public function handle(): int
    {
        $servers = array_values((array) $this->argument('servers'));
        if ($this->callService($this->method, ['name' => $this->argument('name'), 'servers' => $servers]) === null) {
            return self::FAILURE;
        }
        $this->info("{$this->done} profile {$this->argument('name')}: ".implode(', ', $servers).'.');

        return self::SUCCESS;
    }
}
