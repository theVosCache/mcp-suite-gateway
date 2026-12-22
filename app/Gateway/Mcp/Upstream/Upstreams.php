<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use App\Gateway\Config\GatewayConfig;
use App\Gateway\Config\ServerConfig;
use App\Gateway\ConnectionState;
use App\Gateway\Mcp\Session\ServiceLink;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use RuntimeException;
use stdClass;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * A session's upstream servers: their clients (started on the first call, one per session, never shared) and their
 * tools (from the service's cache; a server without a cache is connected once to fill it). A stdio server that changed
 * its tools did so for this session only: that list stays here, out of the cache every session shares.
 */
final class Upstreams
{
    /** @var array<string, UpstreamClient> */
    private array $clients = [];

    private ?GatewayConfig $config = null;

    private ?UpstreamHandler $handler = null;

    /** @var array<string, int> the last pid seen per server, to notice a restart */
    private array $pids = [];

    /** @var array<string, int> cache writes of this worker that changed a tool list (their tools.changed events) */
    private array $ownChanges = [];

    /** @var array<string, array{tools_json: string, instructions: string|null, pid: int|null}> the tools a stdio server changed to, and the process that did */
    private array $own = [];

    /** @var array<string, array<string, int>> the versions that came with the configuration this worker read last */
    private array $latest = [];

    /** @var array<string, array<string, int>> the versions each client was made with (it keeps its configuration) */
    private array $versions = [];

    public function __construct(private readonly ServiceLink $link, private readonly UpstreamFactory $factory) {}

    /** Who gets the upstreams' notifications and requests (the session's server). */
    public function handleWith(UpstreamHandler $handler): void
    {
        $this->handler = $handler;
    }

    /** The configuration, read again from the service (when the session starts and picks a profile). */
    public function reload(): GatewayConfig
    {
        $data = $this->link->call('config.get');
        $this->latest = is_array($data['versions'] ?? null) ? $data['versions'] : [];
        unset($data['problem'], $data['versions']);

        return $this->config = GatewayConfig::fromArray($data);
    }

    public function config(): GatewayConfig
    {
        return $this->config ?? $this->reload();
    }

    public function server(string $name): ?ServerConfig
    {
        return $this->config()->servers[$name] ?? null;
    }

    /**
     * The tools a session may see of a server (its tools.only / tools.except applied), exactly as the upstream sent
     * them.
     *
     * @return array{tools: list<stdClass>, instructions: string|null}
     */
    public function tools(string $name): array
    {
        $cached = $this->own[$name] ?? $this->link->call('cache.tools', ['server' => $name]);
        if (! is_string($cached['tools_json'] ?? null)) {
            $cached = $this->refresh($name);
        }
        $tools = json_decode((string) $cached['tools_json']);
        $server = $this->server($name);

        return [
            'tools' => array_values(array_filter(
                is_array($tools) ? $tools : [],
                fn (mixed $tool): bool => $tool instanceof stdClass && $server instanceof ServerConfig && self::allows($server, (string) ($tool->name ?? '')),
            )),
            'instructions' => is_string($cached['instructions'] ?? null) ? $cached['instructions'] : null,
        ];
    }

    /**
     * After the server said its tools changed. A stdio server runs for this session alone (a workspace it started, a
     * login), so its new list is this session's; an HTTP server's goes to the cache, for every session.
     */
    public function toolsChanged(string $name): void
    {
        if ($this->server($name)?->type !== 'stdio') {
            $this->refresh($name);

            return;
        }
        $tools = $this->listTools($name);
        $client = $this->client($name);
        $this->own[$name] = ['tools_json' => self::toolsJson($tools), 'instructions' => $client->instructions(), 'pid' => $client->pid()];
    }

    /** Whether this session has its own list of the server's tools, so a change of the cached one does not concern it. */
    public function hasOwnTools(string $name): bool
    {
        return isset($this->own[$name]);
    }

    /**
     * Drops the lists whose server runs in a new process, which starts with its first tools again.
     *
     * @return list<string> the servers whose list was dropped
     */
    public function dropOutdatedTools(): array
    {
        $dropped = [];
        foreach ($this->own as $name => $own) {
            $pid = isset($this->clients[$name]) ? $this->clients[$name]->pid() : null;
            if ($pid !== null && $pid !== $own['pid']) {
                unset($this->own[$name]);
                $dropped[] = $name;
            }
        }

        return $dropped;
    }

    /**
     * Connects (when needed), lists the tools and stores them in the service's cache.
     *
     * @return array{tools_json: string, instructions: string|null, changed: bool}
     */
    public function refresh(string $name): array
    {
        try {
            $tools = $this->listTools($name);
            $client = $this->client($name);
        } catch (Throwable $exception) {
            $this->failed($name, $exception);

            throw $exception;
        }
        $this->tellStatus($name, ConnectionState::Connected);
        $toolsJson = self::toolsJson($tools);
        $instructions = $client->instructions();
        $stored = $this->link->call('cache.store', ['server' => $name, 'tools_json' => $toolsJson, 'instructions' => $instructions]);
        $changed = (bool) ($stored['changed'] ?? false);
        if ($changed) {
            $this->ownChanges[$name] = ($this->ownChanges[$name] ?? 0) + 1;
        }

        return ['tools_json' => $toolsJson, 'instructions' => $instructions, 'changed' => $changed];
    }

    /**
     * Whether a tools.changed event for this server came from this worker's own cache write (then the session was
     * told already); counts it off.
     */
    public function ownChange(string $name): bool
    {
        if (($this->ownChanges[$name] ?? 0) < 1) {
            return false;
        }
        $this->ownChanges[$name]--;

        return true;
    }

    public function client(string $name): UpstreamClient
    {
        if (isset($this->clients[$name])) {
            return $this->clients[$name];
        }
        $server = $this->server($name) ?? throw new RuntimeException("There is no server named {$name}.");
        if (isset($this->latest[$name])) {
            $this->versions[$name] = $this->latest[$name];
        }
        $client = $this->factory->make($server, $this->handler, function (string $server): array {
            $answer = $this->auth('token.get', $server);

            return [
                'token' => is_string($answer['token'] ?? null) ? $answer['token'] : null,
                'headers' => array_map(strval(...), is_array($answer['headers'] ?? null) ? $answer['headers'] : []),
                'env' => array_map(strval(...), is_array($answer['env'] ?? null) ? $answer['env'] : []),
            ];
        });
        $client->connect();
        $this->tellStatus($name, ConnectionState::Connected);

        return $this->clients[$name] = $client;
    }

    /** Tells the service that a contact with the server failed: it wants a login or secret, or it is not there. */
    public function failed(string $name, Throwable $exception): void
    {
        $server = $this->server($name);
        [$state, $message] = match (true) {
            $exception instanceof AuthorizationRequiredException => [ConnectionState::Login, $server instanceof ServerConfig ? self::refused($server) : $exception->getMessage()],
            // token.get and token.failed: a login is needed, or a secret is not set (or cannot be read).
            $exception instanceof ServiceError => [in_array($exception->errorCode, ['login_needed', ServiceError::NOT_FOUND, ServiceError::INVALID], true) ? ConnectionState::Login : ConnectionState::Failed, $exception->getMessage()],
            // Without what the server wrote to stderr: it may hold a secret, and every client can read the status.
            default => [ConnectionState::Failed, "{$name} could not be reached: ".explode(' stderr: ', $exception->getMessage(), 2)[0]],
        };
        $this->tellStatus($name, $state, $message);
    }

    /** After a 401 with a token that looked valid: the service refreshes it. */
    public function tokenFailed(string $name): void
    {
        $this->auth('token.failed', $name);
    }

    /**
     * Asks the service for a server's secrets; the answer, and a refusal, say which version they are.
     *
     * @return array<string, mixed>
     */
    private function auth(string $method, string $name): array
    {
        $version = null;
        try {
            $answer = $this->link->call($method, ['server' => $name]);
            $version = $answer['version'] ?? null;

            return $answer;
        } catch (ServiceError $error) {
            $version = $error->data['version'] ?? null;

            throw $error;
        } finally {
            if (is_array($version) && is_int($version['auth'] ?? null)) {
                $this->versions[$name] = [...$this->version($name) ?? [], 'auth' => $version['auth']];
            }
        }
    }

    /**
     * @return array<string, int>|null with what configuration and secrets this worker reaches the server
     */
    public function version(string $name): ?array
    {
        return $this->versions[$name] ?? $this->latest[$name] ?? null;
    }

    private function tellStatus(string $name, ConnectionState $state, ?string $message = null): void
    {
        $this->link->tell('upstream.status', ['server' => $name, 'state' => $state->value, 'message' => $message, 'version' => $this->version($name)]);
    }

    /** What to do after a 401. */
    public static function refused(ServerConfig $server): string
    {
        return $server->authKind() === 'oauth'
            ? "{$server->name} needs a login: run `mcp-gateway login {$server->name}`."
            : "{$server->name} refused the token: set it again with `mcp-gateway secret:set ".($server->secretNames()[0] ?? $server->name).'`.';
    }

    /**
     * @return list<stdClass>
     */
    private function listTools(string $name): array
    {
        try {
            return $this->client($name)->listTools();
        } catch (AuthorizationRequiredException $exception) {
            throw_if($this->server($name)?->authKind() !== 'oauth', $exception);
            // A 401 with a token that looked valid: one refresh, one retry.
            $this->tokenFailed($name);

            return $this->client($name)->listTools();
        }
    }

    /**
     * @param  list<stdClass>  $tools
     */
    private static function toolsJson(array $tools): string
    {
        return (string) json_encode($tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Whether the server runs in a new process since it was last seen (it crashed, timed out or was stopped, and
     * laravel/mcp started it again); records the current one.
     */
    public function restarted(string $name): bool
    {
        $pid = isset($this->clients[$name]) ? $this->clients[$name]->pid() : null;
        if ($pid === null) {
            return false;
        }
        $before = $this->pids[$name] ?? null;
        $this->pids[$name] = $pid;

        return $before !== null && $before !== $pid;
    }

    /** Reads what the connected upstreams sent while no call was running. */
    public function idle(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->idle();
            } catch (Throwable $exception) {
                fwrite(STDERR, "worker {$this->link->session}: reading an upstream failed: {$exception->getMessage()}\n");
            }
        }
    }

    public function isConnected(string $name): bool
    {
        return isset($this->clients[$name]);
    }

    /**
     * @return list<string>
     */
    public function connected(): array
    {
        return array_keys($this->clients);
    }

    public function disconnect(string $name): void
    {
        if (! isset($this->clients[$name])) {
            return;
        }
        try {
            $this->clients[$name]->disconnect();
        } catch (Throwable) {
            // already gone
        }
        unset($this->clients[$name]);
    }

    public function disconnectAll(): void
    {
        foreach (array_keys($this->clients) as $name) {
            $this->disconnect($name);
        }
    }

    public static function allows(ServerConfig $server, string $tool): bool
    {
        if ($server->toolsOnly !== null) {
            return in_array($tool, $server->toolsOnly, true);
        }

        return $server->toolsExcept === null || ! in_array($tool, $server->toolsExcept, true);
    }
}
