<?php

declare(strict_types=1);

namespace App\Commands;

/**
 * Replaces a server's settings with the ones given (the same options as server:add). Only its group
 * stays without --group: it says nothing about how the server is reached.
 */
final class ServerUpdateCommand extends ServerAddCommand
{
    protected $description = 'Change an upstream server (its settings are replaced by the ones given; its group stays without --group)';

    protected string $method = 'server.update';

    protected string $done = 'Changed';

    public function __construct()
    {
        $this->signature = (string) preg_replace('/^server:add/', 'server:update', $this->signature);
        parent::__construct();
    }

    protected function params(array $server): array
    {
        return [...$server, 'keep' => ['group']];
    }
}
