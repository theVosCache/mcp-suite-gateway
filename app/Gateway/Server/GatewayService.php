<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use App\Gateway\Config\ServerConfig;
use App\Gateway\Gateway;
use App\Gateway\Server\Methods\CacheMethods;
use App\Gateway\Server\Methods\ConfigMethods;
use App\Gateway\Server\Methods\ConnectionMethods;
use App\Gateway\Server\Methods\LoginMethods;
use App\Gateway\Server\Methods\LogMethods;
use App\Gateway\Server\Methods\SecretMethods;
use App\Gateway\Server\Methods\SessionMethods;
use App\Gateway\Server\OAuth\LoginNeeded;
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

    /** What the user's clients (CLI, TUI) may call; a web app the same, without setting or forgetting secrets. */
    public const array MANAGEMENT = [
        'service.stop',
        'server.list', 'server.add', 'server.update', 'server.group', 'server.remove', 'server.check',
        'profile.list', 'profile.add', 'profile.update', 'profile.remove',
        'session.list', 'session.close', 'tools.refresh', 'log.tail',
        'secret.set', 'secret.forget', 'secret.list',
        'login.start', 'login.status', 'logout',
    ];

    /** What a worker may call: config and cache, its session's reports, and the secrets of its servers. */
    public const array WORKER = [
        'server.list', 'profile.list', 'config.get', 'cache.tools', 'cache.store', 'refresh.failed',
        'worker.session', 'call.started', 'call.log', 'upstream.log', 'upstream.restarted', 'upstream.status', 'token.get', 'token.failed',
        'login.start', 'login.status',
    ];

    public function clientKinds(): array
    {
        return [
            'cli' => self::MANAGEMENT,
            'tui' => self::MANAGEMENT,
            'web' => array_values(array_diff(self::MANAGEMENT, ['secret.set', 'secret.forget'])),
            'worker' => self::WORKER,
            'session' => ['session.open'],
        ];
    }

    public function handlers(): array
    {
        return [
            new ConfigMethods($this->state),
            new ConnectionMethods($this->state),
            new SessionMethods($this->state),
            new CacheMethods($this->state),
            new LogMethods($this->state),
            new SecretMethods($this->state),
            new LoginMethods($this->state),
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
            'logins_needed' => $this->state->loginsNeeded($service),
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
        // OAuth tokens are refreshed before they expire, whether or not a server is used (decision 6); after the
        // computer slept, the first tick refreshes what expired.
        $service->timers()->every(1.0, function () use ($service): void {
            $refreshed = $this->state->tokens->refreshDue(function (string $server) use ($service): void {
                $this->state->loginNeededError(new LoginNeeded($server), $service);
            });
            foreach ($refreshed as $server) {
                $service->emit('token.refreshed', ['server' => $server]);
            }
        });
    }

    public function stopping(Service $service): void
    {
        $this->state->checks->stopAll();
        $this->state->sessions->stopAll();
        $this->state->secrets->wipe();
        $this->state->log->write('service stopped.');
    }

    public function serveCommand(): array
    {
        return [...Gateway::command(), 'serve:start'];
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
