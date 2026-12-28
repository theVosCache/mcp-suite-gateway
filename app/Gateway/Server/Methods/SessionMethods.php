<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Server\ServiceState;
use App\Gateway\Server\SessionRecord;
use App\Gateway\SessionName;
use Closure;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * session.open (the shim), worker.session (a worker reports its session), session.list and session.close (the user).
 */
final readonly class SessionMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['session.open', 'session.list', 'session.close', 'worker.session'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'session.open' => $this->open($call),
            'session.list' => ['sessions' => array_values(array_map(fn (SessionRecord $session): array => $session->toArray(), $this->state->sessions->all()))],
            'session.close' => $this->close($call),
            'worker.session' => $this->report($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * The shim's connection becomes the session: after this answer the service hands its socket to a new worker.
     *
     * @return array<string, mixed>
     */
    private function open(Call $call): array
    {
        $allow = $call->params['allow'] ?? null;
        $allow = is_string($allow) && trim($allow) !== '' ? array_values(array_filter(array_map(trim(...), explode(',', $allow)))) : null;
        $clientPid = is_int($call->params['client_pid'] ?? null) ? $call->params['client_pid'] : null;

        $folder = $call->params['folder'] ?? null;
        $folder = is_string($folder) && str_starts_with($folder, '/') ? SessionName::clean($folder, 1000) : null;

        $session = $this->state->sessions->open($allow, $clientPid, $folder);
        $sessions = $this->state->sessions;
        $service = $call->service;
        $call->connection->takeOverAfterAnswer(Closure::fromCallable(
            fn ($socket) => $sessions->startWorker($session, $socket, $service),
        ));

        return ['session' => $session->id];
    }

    /**
     * @return array<string, mixed>
     */
    private function close(Call $call): array
    {
        $session = $this->session($call);
        $this->state->sessions->close($session);

        return ['closed' => $session->id];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(Call $call): array
    {
        $session = $this->session($call);
        $service = $call->service;

        if (is_string($call->params['client'] ?? null)) {
            $session->client = SessionName::clean($call->params['client'], 60);
        }
        $name = SessionName::clean($call->params['name'] ?? null);
        if ($name !== null && $name !== $session->name) {
            $session->name = $name;
            $service->emit('session.named', ['session' => $session->id, 'name' => $name]);
        }
        if (array_key_exists('profile', $call->params) && $call->params['profile'] !== $session->profile) {
            $session->profile = is_string($call->params['profile']) ? $call->params['profile'] : null;
            $service->emit('session.profile', ['session' => $session->id, 'profile' => $session->profile]);
        }
        if (is_array($call->params['connected'] ?? null)) {
            $connected = array_values(array_map(strval(...), $call->params['connected']));
            foreach (array_diff($connected, $session->connected) as $server) {
                $service->emit('upstream.connected', ['session' => $session->id, 'server' => $server]);
            }
            foreach (array_diff($session->connected, $connected) as $server) {
                $service->emit('upstream.disconnected', ['session' => $session->id, 'server' => $server]);
            }
            $session->connected = $connected;
        }

        return ['session' => $session->toArray()];
    }

    private function session(Call $call): SessionRecord
    {
        $id = $call->string('session');

        return $this->state->sessions->get($id) ?? throw ServiceError::notFound("There is no session {$id}.");
    }
}
