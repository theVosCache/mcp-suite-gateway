<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\ServerConfig;
use Phar;
use TheVosCache\McpSuite\Common\Support\AtomicFile;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

/**
 * mcp-gateway's service on the shared service package: the socket in the home, API version 1, the client kinds of
 * service_api_v1.md and the methods each may call.
 */
final class GatewayService extends ServiceDefinition
{
    public const int API = 1;

    public function __construct(private readonly ServiceState $state, private readonly string $version) {}

    public function name(): string
    {
        return 'mcp-gateway';
    }

    public function socketPath(): string
    {
        return $this->state->home.'/run/gateway.sock';
    }

    public function apiVersion(): int
    {
        return self::API;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function clientKinds(): array
    {
        return [
            'cli' => ['*'],
            'tui' => ['*'],
            'web' => ['*'],
            'worker' => ['server.list', 'profile.list'],
            'session' => [],
        ];
    }

    public function handlers(): array
    {
        return [new ConfigMethods($this->state)];
    }

    public function errorCodes(): array
    {
        return ['login_needed', 'upstream'];
    }

    public function status(Service $service): array
    {
        $config = $this->state->config($service);

        return [
            'home' => $this->state->home,
            'config' => ['path' => $this->state->config->path, 'problem' => $this->state->config->problem()],
            'servers' => array_values(array_map(
                fn (ServerConfig $server): array => ['name' => $server->name, 'type' => $server->type, 'auth' => $server->authKind()],
                $config->servers,
            )),
            'sessions' => 0,
            'logins_needed' => [],
        ];
    }

    public function boot(Service $service): void
    {
        AtomicFile::ensureDirectory($this->state->home);
        $this->state->config->refresh();
        $this->state->log->write('service started (pid '.getmypid().", version {$this->version}).");
        if ($this->state->config->problem() !== null) {
            $this->state->log->write("config.yaml has a problem: {$this->state->config->problem()}");
        }

        // A hand edit of config.yaml reaches subscribers within a second.
        $service->timers()->every(1.0, fn () => $this->state->pickUpHandEdit($service));
    }

    public function stopping(Service $service): void
    {
        $this->state->log->write('service stopped.');
    }

    public function serveCommand(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [$phar, 'serve'] : [PHP_BINARY, base_path('mcp-gateway'), 'serve'];
    }

    public function serviceEnvironment(): array
    {
        return ['MCP_GATEWAY_HOME' => $this->state->home];
    }

    public function logPath(): string
    {
        return $this->state->home.'/log/service.log';
    }
}
