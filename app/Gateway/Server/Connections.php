<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use App\Gateway\ConnectionState;

/**
 * How the last contact with each upstream server went. Every session has its own connections, so this is not one
 * open connection: it is what the workers (a session's, or a check's) last saw. Kept in memory only: after a start
 * of the service nothing is known until a server is used or checked.
 *
 * A worker works with the configuration and secrets it got earlier. So both have a version per server, handed out
 * with them (config.get, token.get); a report made with an older one says nothing about the server as it is now.
 */
final class Connections
{
    /** @var array<string, array{state: string, message: string|null, at: string}> */
    private array $servers = [];

    /** @var array<string, array{config: int, auth: int}> never dropped: a removed server may come back */
    private array $versions = [];

    /**
     * @return bool whether the state or its message changed
     */
    public function record(string $server, ConnectionState $state, ?string $message = null): bool
    {
        $before = $this->servers[$server] ?? null;
        $this->servers[$server] = ['state' => $state->value, 'message' => $message, 'at' => Sessions::now()];

        return $before === null || $before['state'] !== $state->value || $before['message'] !== $message;
    }

    /**
     * @return array{state: string, message: string|null, at: string}|null null when nothing is known yet
     */
    public function get(string $server): ?array
    {
        return $this->servers[$server] ?? null;
    }

    public function configChanged(string $server): void
    {
        $this->versions[$server] = ['config' => $this->version($server)['config'] + 1, 'auth' => $this->version($server)['auth']];
        unset($this->servers[$server]);
    }

    /** Another secret or login. */
    public function authChanged(string $server): void
    {
        $this->versions[$server] = ['config' => $this->version($server)['config'], 'auth' => $this->version($server)['auth'] + 1];
        unset($this->servers[$server]);
    }

    /**
     * @return array{config: int, auth: int}
     */
    public function version(string $server): array
    {
        return $this->versions[$server] ?? ['config' => 0, 'auth' => 0];
    }
}
