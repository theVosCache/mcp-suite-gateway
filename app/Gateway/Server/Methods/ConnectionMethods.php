<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Config\ServerConfig;
use App\Gateway\ConnectionState;
use App\Gateway\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * upstream.status (a worker says how its contact with a server went) and server.check (the user: try the servers
 * nothing is known of, or that were not there a while ago, each in a one-off worker). server.check answers at once; the results come as server.status
 * events.
 */
final readonly class ConnectionMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['upstream.status', 'server.check'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'upstream.status' => $this->report($call),
            'server.check' => $this->check($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function report(Call $call): array
    {
        $state = ConnectionState::tryFrom($call->string('state'));
        if ($state === null || $state === ConnectionState::Checking) {
            throw ServiceError::invalid('upstream.status needs a state: connected, login or failed.');
        }
        $message = is_string($call->params['message'] ?? null) ? mb_substr($call->params['message'], 0, 500) : null;
        $this->state->reported($call, $state, $message);

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function check(Call $call): array
    {
        $checking = [];
        foreach ($this->state->config($call->service)->servers as $server) {
            if (! $this->isDue($server) || $this->needsLogin($server)) {
                continue;
            }
            $this->start($server, $call->service);
            $checking[] = $server->name;
        }

        return ['checking' => $checking];
    }

    private function start(ServerConfig $server, Service $service): void
    {
        $name = $server->name;
        $this->state->checks->start(
            $server,
            $service,
            fn (ConnectionState $state, ?string $message) => $this->state->connection($service, $name, $state, $message),
            function () use ($name, $service): void {
                if (($this->state->connections->get($name)['state'] ?? null) === ConnectionState::Checking->value) {
                    $this->state->connection($service, $name, ConnectionState::Failed, "The check of {$name} ended without an answer; see log/workers.log.");
                }
            },
        );
    }

    /** Nothing is known of it, or it was not there a while ago. */
    private function isDue(ServerConfig $server): bool
    {
        $connection = $this->state->connections->get($server->name);

        return $connection === null
            || ($connection['state'] === ConnectionState::Failed->value && time() - (int) strtotime($connection['at']) >= ConnectionState::RETRY_SECONDS);
    }

    private function needsLogin(ServerConfig $server): bool
    {
        return $server->authKind() === 'oauth' && $this->state->tokens->status($server->name)['state'] === 'needed';
    }
}
