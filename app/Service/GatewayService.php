<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\ServerConfig;
use App\Gateway;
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
            'worker' => ['server.list', 'profile.list', 'config.get', 'cache.tools', 'cache.store', 'refresh.failed', 'worker.session', 'call.log', 'upstream.log', 'upstream.restarted'],
            'session' => ['session.open'],
        ];
    }

    public function handlers(): array
    {
        return [
            new ConfigMethods($this->state),
            new SessionMethods($this->state),
            new CacheMethods($this->state),
            new LogMethods($this->state),
        ];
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
            'sessions' => count($this->state->sessions->all()),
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
        // A session whose worker ended is dropped within a quarter second.
        $service->timers()->every(0.25, fn () => $this->state->sessions->reap($service));
    }

    public function stopping(Service $service): void
    {
        $this->state->sessions->stopAll();
        $this->state->log->write('service stopped.');
    }

    public function serveCommand(): array
    {
        return [...Gateway::command(), 'serve'];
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
