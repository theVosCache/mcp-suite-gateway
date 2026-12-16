<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Tail;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * call.log (a worker reports one upstream call, never its arguments or result) and log.tail (the user reads a log).
 */
final readonly class LogMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['call.log', 'log.tail'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'call.log' => $this->log($call),
            'log.tail' => $this->tail($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function log(Call $call): array
    {
        $id = $call->string('session');
        $session = $this->state->sessions->get($id);
        $entry = [
            'at' => Sessions::now(),
            'session' => $id,
            'client' => $session?->client,
            'profile' => $session?->profile,
            'server' => $call->string('server'),
            'tool' => $call->string('tool'),
            'ok' => (bool) ($call->params['ok'] ?? false),
            'duration_ms' => (int) ($call->params['duration_ms'] ?? 0),
        ];
        $this->state->calls->write($entry);
        if ($session instanceof SessionRecord) {
            $session->lastCallAt = $entry['at'];
        }
        $call->service->emit('call', $entry);

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function tail(Call $call): array
    {
        $kind = (string) ($call->params['kind'] ?? 'calls');
        $path = match ($kind) {
            'calls' => $this->state->calls->path,
            'gateway' => $this->state->log->path,
            default => throw ServiceError::invalid("log.tail takes kind calls or gateway, not {$kind}."),
        };
        $lines = max(1, min(1000, (int) ($call->params['lines'] ?? 50)));

        return ['kind' => $kind, 'lines' => Tail::lines($path, $lines)];
    }
}
