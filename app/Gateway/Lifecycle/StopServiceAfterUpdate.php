<?php

declare(strict_types=1);

namespace App\Gateway\Lifecycle;

use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use Throwable;

/**
 * After self-update: stops the running service, so launchd (or the next client) starts the new version. The
 * connection is opened and used once before the swap: after it, only code that is already loaded may run.
 */
final class StopServiceAfterUpdate implements AfterUpdate
{
    private ?ServiceClient $client = null;

    private bool $stopped = false;

    public function __construct(private readonly ServiceDefinition $definition) {}

    public function prepare(): void
    {
        if (! file_exists($this->definition->socketPath())) {
            return;
        }
        try {
            $client = $this->definition->client(['client' => 'cli', 'name' => 'mcp-gateway self-update'], false);
            $client->call('status');
            $this->client = $client;
        } catch (Throwable) {
            $this->client = null;
        }
    }

    public function afterSwap(): void
    {
        if (! $this->client instanceof ServiceClient) {
            return;
        }
        try {
            $this->client->call('service.stop');
            $this->stopped = true;
        } catch (Throwable) {
            // It stops when it next fails to load a class from the replaced PHAR.
        }
    }

    public function message(): string
    {
        return $this->stopped ? "Stopped the mcp-gateway service; launchd (or the next command) starts the new version.\n" : '';
    }
}
