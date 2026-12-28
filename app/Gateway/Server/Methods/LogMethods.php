<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\ConnectionState;
use App\Gateway\Server\Logs\Tail;
use App\Gateway\Server\ServiceState;
use App\Gateway\Server\SessionRecord;
use App\Gateway\Server\Sessions;
use App\Gateway\SessionName;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * call.started and call.log (a worker reports the start and the end of an upstream call, never its arguments or result) and log.tail (the user reads a log).
 */
final readonly class LogMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['call.started', 'call.log', 'log.tail', 'upstream.log', 'upstream.restarted'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'call.started' => $this->started($call),
            'call.log' => $this->log($call),
            'log.tail' => $this->tail($call),
            'upstream.log' => $this->upstreamLog($call),
            'upstream.restarted' => $this->restarted($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /** The tool's name comes from the upstream server, and goes to a log and the screen. */
    private static function tool(Call $call): string
    {
        return SessionName::clean($call->string('tool'), 200) ?? '?';
    }

    /**
     * @return array<string, mixed>
     */
    private function started(Call $call): array
    {
        $id = $call->string('session');
        $server = $call->string('server');
        $tool = self::tool($call);
        $this->state->sessions->get($id)?->callStarted($server, $tool, Sessions::now());
        $call->service->emit('call.started', ['session' => $id, 'server' => $server, 'tool' => $tool]);

        return ['ok' => true];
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
            'tool' => self::tool($call),
            'ok' => (bool) ($call->params['ok'] ?? false),
            'duration_ms' => (int) ($call->params['duration_ms'] ?? 0),
        ];
        $this->state->calls->write($entry);
        if ($session instanceof SessionRecord) {
            $session->callEnded($entry['server'], $entry['tool'], $entry['at'], $entry['ok'], $entry['duration_ms']);
        }
        if (($call->params['answered'] ?? false) === true) {
            $this->state->reported($call, ConnectionState::Connected);
        }
        $call->service->emit('call', $entry);

        return ['ok' => true];
    }

    /**
     * An upstream's log message (notifications/message) goes to the gateway log.
     *
     * @return array<string, mixed>
     */
    private function upstreamLog(Call $call): array
    {
        $level = is_string($call->params['level'] ?? null) ? $call->params['level'] : 'info';
        $text = is_string($call->params['text'] ?? null) ? mb_substr($call->params['text'], 0, 500) : '';
        $this->state->log->write("{$call->string('server')} ({$level}): ".str_replace("\n", ' ', $text));

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function restarted(Call $call): array
    {
        $server = $call->string('server');
        $session = $call->string('session');
        $this->state->log->write("{$server} was restarted in session {$session}.");
        $call->service->emit('upstream.restarted', ['session' => $session, 'server' => $server]);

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
            'refresh' => $this->state->home.'/log/refresh.jsonl',
            default => throw ServiceError::invalid("log.tail takes kind calls, refresh or gateway, not {$kind}."),
        };
        $lines = max(1, min(1000, (int) ($call->params['lines'] ?? 50)));

        return ['kind' => $kind, 'lines' => Tail::lines($path, $lines)];
    }
}
