<?php

declare(strict_types=1);

namespace App\Upstream;

use App\Config\ServerConfig;
use Laravel\Mcp\Schema\Implementation;
use RuntimeException;
use stdClass;

/**
 * Makes the client of one upstream server from its config. Stdio servers get no timeout unless the config sets one:
 * laravel/mcp's default of 30 s kills a slow server and restarts it silently on the next call.
 */
final readonly class UpstreamFactory
{
    public function __construct(private string $version) {}

    public function make(ServerConfig $server, ?UpstreamHandler $handler = null): UpstreamClient
    {
        if ($server->type !== 'stdio' || $server->command === null) {
            throw new RuntimeException("{$server->name} is an HTTP server; this version of mcp-gateway runs stdio servers only.");
        }

        $env = array_filter($server->env, fn (string $value): bool => ! str_starts_with($value, 'secret:'));
        $transport = new RecordingTransport(new GatewayStdioTransport($server->command, $server->args, $env));
        $client = new UpstreamClient($transport, new Implementation('mcp-gateway', $this->version), $server->name, $handler ?? new class implements UpstreamHandler
        {
            public function notification(string $server, stdClass $frame): void {}

            public function request(string $server, stdClass $frame): stdClass
            {
                return (object) ['error' => (object) ['code' => -32601, 'message' => 'Not supported here.']];
            }

            public function clientCapabilities(): stdClass
            {
                return new stdClass;
            }
        });
        $client->withTimeout($server->timeout ?? 0.0);

        return $client;
    }
}
