<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Config\ServerConfig;
use App\Gateway\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The tool cache and the full config for workers (config.get, cache.tools, cache.store, refresh.failed), and
 * tools.refresh for the user: a one-off worker connects to the server once and fills the cache.
 */
final class CacheMethods implements Handler
{
    /** @var array<string, list<Deferred>> refreshes waiting for a server's cache.store */
    private array $waiting = [];

    public function __construct(private readonly ServiceState $state) {}

    public function methods(): array
    {
        return ['config.get', 'cache.tools', 'cache.store', 'refresh.failed', 'tools.refresh'];
    }

    public function handle(Call $call): array|Deferred
    {
        return match ($call->method) {
            'config.get' => $this->config($call),
            'cache.tools' => $this->state->tools->get($call->string('server')) ?? ['tools_json' => null, 'names' => null, 'instructions' => null, 'cached_at' => null],
            'cache.store' => $this->store($call),
            'refresh.failed' => $this->failed($call),
            'tools.refresh' => $this->refresh($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function config(Call $call): array
    {
        $config = $this->state->config($call->service);

        return [
            ...$config->toArray(),
            'problem' => $this->state->config->problem(),
            'versions' => array_map(fn (ServerConfig $server): array => $this->state->connections->version($server->name), $config->servers),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function store(Call $call): array
    {
        $server = $call->string('server');
        $toolsJson = $call->params['tools_json'] ?? null;
        if (! is_string($toolsJson) || ! is_array(json_decode($toolsJson))) {
            throw ServiceError::invalid("cache.store needs 'tools_json': the server's tools as a JSON list.");
        }
        $instructions = is_string($call->params['instructions'] ?? null) ? $call->params['instructions'] : null;

        $changed = $this->state->tools->store($server, $toolsJson, $instructions);
        if ($changed) {
            $call->service->emit('tools.changed', ['server' => $server]);
        }
        $names = $this->state->tools->get($server)['names'] ?? [];
        foreach ($this->waiting[$server] ?? [] as $deferred) {
            $deferred->resolve(['server' => $server, 'tools' => $names]);
        }
        unset($this->waiting[$server]);

        return ['changed' => $changed];
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(Call $call): array
    {
        $server = $call->string('server');
        $message = is_string($call->params['message'] ?? null) ? $call->params['message'] : "{$server} could not be reached.";
        foreach ($this->waiting[$server] ?? [] as $deferred) {
            $deferred->reject(new ServiceError('upstream', $message));
        }
        unset($this->waiting[$server]);

        return ['ok' => true];
    }

    private function refresh(Call $call): Deferred
    {
        $name = $call->string('server');
        $config = $this->state->config($call->service);
        if (! ($config->servers[$name] ?? null) instanceof ServerConfig) {
            throw ServiceError::notFound("There is no server named {$name}.");
        }

        $deferred = new Deferred;
        $this->waiting[$name][] = $deferred;
        $process = $this->state->sessions->spawn(['worker', "--refresh={$name}"]);
        $timers = $call->service->timers();

        $stop = $timers->every(0.1, function () use (&$stop, $process, $deferred, $name): void {
            if (proc_get_status($process)['running']) {
                return;
            }
            $stop();
            proc_close($process);
            // A worker that ended without cache.store or refresh.failed: say so.
            $deferred->reject(new ServiceError('upstream', "The refresh of {$name} ended without an answer; see log/workers.log."));
        });
        $deferred->onCancel(function () use (&$stop): void {
            $stop();
        });

        return $deferred;
    }
}
