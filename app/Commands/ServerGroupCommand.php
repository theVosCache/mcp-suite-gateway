<?php

declare(strict_types=1);

namespace App\Commands;

final class ServerGroupCommand extends GatewayCommand
{
    protected $signature = 'server:group {name : The server}
        {group? : The group it is shown under, such as dev or production; leave it out for none}';

    protected $description = 'Put an upstream server in a group, or take it out of its group';

    public function handle(): int
    {
        $answer = $this->callService('server.group', ['name' => $this->argument('name'), 'group' => $this->argument('group')]);
        if ($answer === null) {
            return self::FAILURE;
        }
        $group = $answer['server']['group'];
        $this->info($group === null ? "{$answer['server']['name']} is in no group." : "{$answer['server']['name']} is in the group {$group}.");

        return self::SUCCESS;
    }
}
