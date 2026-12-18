<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use App\Gateway\Config\ServerConfig;
use Closure;
use Laravel\Mcp\Schema\Implementation;
use stdClass;

/**
 * Makes the client of one upstream server from its config. Stdio servers get no timeout unless the config sets one
 * (laravel/mcp's default of 30 s kills a slow server and restarts it silently on the next call); HTTP servers 60 s.
 * Secrets come from $secrets (the service's token.get): env values when a stdio server starts, the bearer token and
 * header values on every HTTP request.
 */
final readonly class UpstreamFactory
{
    public const float HTTP_TIMEOUT = 60.0;

    public function __construct(private string $version) {}

    /**
     * @param  (Closure(string): array{token: string|null, headers: array<string, string>, env: array<string, string>})|null  $secrets
     */
    public function make(ServerConfig $server, ?UpstreamHandler $handler = null, ?Closure $secrets = null): UpstreamClient
    {
        $secrets ??= fn (string $name): array => ['token' => null, 'headers' => [], 'env' => []];
        $name = $server->name;

        if ($server->type === 'http') {
            $transport = new GatewayHttpTransport((string) $server->url, function () use ($secrets, $name, $server): array {
                if ($server->authKind() === 'none') {
                    return ['token' => null, 'headers' => []];
                }
                $auth = $secrets($name);

                return ['token' => $auth['token'], 'headers' => $auth['headers']];
            });
            $timeout = $server->timeout ?? self::HTTP_TIMEOUT;
        } else {
            $env = array_filter($server->env, fn (string $value): bool => ! str_starts_with($value, 'secret:'));
            if (count($env) !== count($server->env)) {
                $env = [...$env, ...$secrets($name)['env']];
            }
            $transport = new GatewayStdioTransport((string) $server->command, $server->args, $env);
            $timeout = $server->timeout ?? 0.0;
        }

        $client = new UpstreamClient(new RecordingTransport($transport), new Implementation('mcp-gateway', $this->version), $name, $handler ?? self::refusingHandler());
        $client->withTimeout($timeout);

        return $client;
    }

    private static function refusingHandler(): UpstreamHandler
    {
        return new class implements UpstreamHandler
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
        };
    }
}
