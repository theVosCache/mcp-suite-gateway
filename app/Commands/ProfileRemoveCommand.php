<?php

declare(strict_types=1);

namespace App\Commands;

final class ProfileRemoveCommand extends GatewayCommand
{
    protected $signature = 'profile:remove {name : The profile to remove}';

    protected $description = 'Remove a profile';

    public function handle(): int
    {
        if ($this->callService('profile.remove', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }
        $this->info("Removed profile {$this->argument('name')}.");

        return self::SUCCESS;
    }
}
