<?php

declare(strict_types=1);

namespace App\Worker;

use App\Config\GatewayConfig;
use App\Config\ServerConfig;
use App\Upstream\UpstreamClient;
use App\Upstream\UpstreamFactory;
use App\Upstream\UpstreamHandler;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * A session's upstream servers: their clients (started on the first call, one per session, never shared) and their
 * tools (from the service's cache; a server without a cache is connected once to fill it).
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
        unset($data['problem']);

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
        $cached = $this->link->call('cache.tools', ['server' => $name]);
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
     * Connects (when needed), lists the tools and stores them in the service's cache.
     *
     * @return array{tools_json: string, instructions: string|null, changed: bool}
     */
    public function refresh(string $name): array
    {
        $client = $this->client($name);
        $toolsJson = (string) json_encode($client->listTools(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        $client = $this->factory->make($server, $this->handler, function (string $server): array {
            $answer = $this->link->call('token.get', ['server' => $server]);

            return [
                'token' => is_string($answer['token'] ?? null) ? $answer['token'] : null,
                'headers' => array_map(strval(...), is_array($answer['headers'] ?? null) ? $answer['headers'] : []),
                'env' => array_map(strval(...), is_array($answer['env'] ?? null) ? $answer['env'] : []),
            ];
        });
        $client->connect();

        return $this->clients[$name] = $client;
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
