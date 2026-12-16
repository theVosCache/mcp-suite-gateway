<?php

declare(strict_types=1);

namespace App\Commands;

/**
 * Replaces a server's settings with the ones given (the same options as server:add).
 */
final class ServerUpdateCommand extends ServerAddCommand
{
    protected $description = 'Change an upstream server (its settings are replaced by the ones given)';

    protected string $method = 'server.update';

    protected string $done = 'Changed';

    public function __construct()
    {
        $this->signature = (string) preg_replace('/^server:add/', 'server:update', $this->signature);
        parent::__construct();
    }
}
