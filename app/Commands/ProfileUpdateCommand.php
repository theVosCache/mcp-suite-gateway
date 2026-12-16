<?php

declare(strict_types=1);

namespace App\Commands;

final class ProfileUpdateCommand extends ProfileAddCommand
{
    protected $signature = 'profile:update {name : The profile} {servers* : Its servers from now on}';

    protected $description = 'Change the servers of a profile';

    protected string $method = 'profile.update';

    protected string $done = 'Changed';
}
