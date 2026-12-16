<?php

declare(strict_types=1);

namespace App\Commands;

final class SecretForgetCommand extends GatewayCommand
{
    protected $signature = 'secret:forget {name : The secret to forget}';

    protected $description = 'Remove a secret from the token store';

    public function handle(): int
    {
        if ($this->callService('secret.forget', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }
        $this->info("Forgot the secret {$this->argument('name')}.");

        return self::SUCCESS;
    }
}
