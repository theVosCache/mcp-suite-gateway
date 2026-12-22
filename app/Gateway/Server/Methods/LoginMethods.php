<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Config\ServerConfig;
use App\Gateway\Server\OAuth\LoginNeeded;
use App\Gateway\Server\OAuth\OAuthLogin;
use App\Gateway\Server\ServiceState;
use Closure;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * login.start (the link; the service listens on the loopback port for the callback while the login runs, five
 * minutes at most), login.status, logout, and token.failed (a worker got a 401: one refresh).
 */
final class LoginMethods implements Handler
{
    public const int LOGIN_SECONDS = 300;

    /** @var array<string, array{login: OAuthLogin, listener: SocketServer, stop: Closure}> */
    private array $pending = [];

    public function __construct(private readonly ServiceState $state) {}

    public function methods(): array
    {
        return ['login.start', 'login.status', 'logout', 'token.failed'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'login.start' => $this->start($call),
            'login.status' => $this->status($call->string('server')),
            'logout' => $this->logout($call),
            'token.failed' => $this->state->withAuthVersion($call->string('server'), fn (): array => $this->failed($call)),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /** The link of a login that runs now. */
    public function link(string $server): ?string
    {
        return isset($this->pending[$server]) ? $this->pending[$server]['login']->link : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $server): array
    {
        $status = $this->state->tokens->status($server);

        return [
            'server' => $server,
            'state' => isset($this->pending[$server]) ? 'pending' : $status['state'],
            'link' => $this->link($server),
            'expires_at' => $status['expires_at'],
            'last_refresh' => $status['last_refresh'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function start(Call $call): array
    {
        $server = $this->oauthServer($call);
        if (isset($this->pending[$server->name])) {
            return ['server' => $server->name, 'link' => $this->pending[$server->name]['login']->link];
        }

        try {
            $login = new OAuthLogin($server, $this->state->oauth);
            $listener = new SocketServer("127.0.0.1:{$login->port}");
        } catch (Throwable $exception) {
            throw new ServiceError('upstream', "The login to {$server->name} could not start: {$exception->getMessage()}");
        }

        $service = $call->service;
        $name = $server->name;
        $timeout = $service->timers()->after(self::LOGIN_SECONDS, function () use ($name, $service): void {
            $this->finish($name, $service, 'The login was not finished within five minutes: start it again.');
        });
        $this->pending[$name] = ['login' => $login, 'listener' => $listener, 'stop' => $timeout];
        $this->state->loginLinks[$name] = $login->link;
        $listener->on('connection', fn (ConnectionInterface $connection) => $this->callback($name, $connection, $service));
        $this->state->log->write("A login to {$name} started (callback on port {$login->port}).");

        return ['server' => $name, 'link' => $login->link];
    }

    private function callback(string $server, ConnectionInterface $connection, Service $service): void
    {
        $buffer = '';
        $connection->on('data', function (string $data) use (&$buffer, $server, $connection, $service): void {
            $buffer .= $data;
            if (! str_contains($buffer, "\r\n\r\n") || ! isset($this->pending[$server])) {
                return;
            }
            $target = preg_match('#^GET (\S+) HTTP#', $buffer, $match) === 1 ? $match[1] : '';
            if (parse_url($target, PHP_URL_PATH) !== '/callback') {
                $connection->end("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

                return;
            }
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

            try {
                $this->pending[$server]['login']->complete($query);
                $page = "mcp-gateway: you are logged in to {$server}. You can close this tab.";
                $this->finish($server, $service, null);
            } catch (Throwable $exception) {
                $page = "mcp-gateway: the login to {$server} failed. {$exception->getMessage()}";
                if (! str_contains($exception->getMessage(), 'did not match')) {
                    $this->finish($server, $service, $exception->getMessage());
                }
            }
            $body = '<!doctype html><meta charset="utf-8"><title>mcp-gateway</title><p>'.htmlspecialchars($page).'</p>';
            $connection->end("HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
        });
    }

    private function finish(string $server, Service $service, ?string $failure): void
    {
        if (! isset($this->pending[$server])) {
            return;
        }
        ($this->pending[$server]['stop'])();
        $this->pending[$server]['listener']->close();
        unset($this->pending[$server], $this->state->loginLinks[$server]);

        if ($failure === null) {
            $this->state->log->write("Logged in to {$server}.");
            $this->state->loginNeeded = array_values(array_diff($this->state->loginNeeded, [$server]));
            $this->state->authChanged($service, $server);
            $service->emit('login.done', ['server' => $server]);

            return;
        }
        $this->state->log->write("The login to {$server} failed: {$failure}");
        $service->emit('login.failed', ['server' => $server, 'message' => $failure]);
    }

    /**
     * @return array<string, mixed>
     */
    private function logout(Call $call): array
    {
        $server = $this->oauthServer($call);
        $this->state->tokens->logout($server->name);
        $this->state->authChanged($call->service, $server->name);
        $this->state->log->write("Logged out of {$server->name}.");

        return ['server' => $server->name, 'logged_out' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(Call $call): array
    {
        $server = $this->oauthServer($call);
        try {
            return ['token' => $this->state->tokens->failed($server->name, null)];
        } catch (LoginNeeded $needed) {
            throw $this->state->loginNeededError($needed, $call->service, $this->link($server->name));
        } catch (RuntimeException $exception) {
            throw new ServiceError('upstream', $exception->getMessage());
        }
    }

    private function oauthServer(Call $call): ServerConfig
    {
        $name = $call->string('server');
        $server = $this->state->config($call->service)->servers[$name] ?? null;
        if (! $server instanceof ServerConfig) {
            throw ServiceError::notFound("There is no server named {$name}.");
        }
        if ($server->authKind() !== 'oauth') {
            throw ServiceError::invalid("{$name} does not log in with OAuth (its auth is {$server->authKind()}).");
        }

        return $server;
    }
}
