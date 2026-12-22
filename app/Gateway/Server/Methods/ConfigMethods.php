<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Config\ConfigProblem;
use App\Gateway\Config\GatewayConfig;
use App\Gateway\Config\ServerConfig;
use App\Gateway\ConnectionState;
use App\Gateway\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * server.* and profile.*: the configuration through the API. Every change is checked as a whole before it is
 * written; a secret value never gets in (only `secret:<name>`).
 */
final readonly class ConfigMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    /**
     * @return array<string, mixed>
     */
    public static function serverWithCache(ServerConfig $server, ServiceState $state): array
    {
        $cached = $state->tools->get($server->name);
        $login = $server->authKind() === 'oauth' ? $state->tokens->status($server->name)['state'] : null;

        return [
            ...self::server($server),
            'tools' => $cached === null ? null : count($cached['names']),
            'tool_names' => $cached['names'] ?? null,
            'login' => $login,
            'connection' => $login === 'needed'
                ? ['state' => ConnectionState::Login->value, 'message' => "{$server->name} needs a login.", 'at' => null]
                : $state->connections->get($server->name),
        ];
    }

    public function methods(): array
    {
        return [
            'server.list', 'server.add', 'server.update', 'server.remove',
            'profile.list', 'profile.add', 'profile.update', 'profile.remove',
        ];
    }

    public function handle(Call $call): array
    {
        $config = $this->state->config($call->service);

        try {
            return match ($call->method) {
                'server.list' => ['servers' => array_values(array_map(fn (ServerConfig $server): array => self::serverWithCache($server, $this->state), $config->servers))],
                'server.add' => $this->addServer($call, $config, false),
                'server.update' => isset($call->params['new_name']) && $call->params['new_name'] !== $call->params['name']
                    ? $this->renameServer($call, $config)
                    : $this->addServer($call, $config, true),
                'server.remove' => $this->removeServer($call, $config),
                'profile.list' => ['profiles' => self::profiles($config)],
                'profile.add' => $this->addProfile($call, $config, false),
                'profile.update' => $this->addProfile($call, $config, true),
                'profile.remove' => $this->removeProfile($call, $config),
                default => throw ServiceError::notFound("No method {$call->method}."),
            };
        } catch (ConfigProblem $problem) {
            throw ServiceError::invalid($problem->getMessage());
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function servers(GatewayConfig $config): array
    {
        return array_values(array_map(self::server(...), $config->servers));
    }

    /**
     * @return array<string, mixed> what a client may see of a server (never a secret value: there is none)
     */
    public static function server(ServerConfig $server): array
    {
        return [
            'name' => $server->name,
            'type' => $server->type,
            ...($server->type === 'stdio' ? ['command' => $server->command, 'args' => $server->args] : ['url' => $server->url]),
            'auth' => $server->authKind(),
            'secrets' => $server->secretNames(),
            'login' => null,
            'tools' => null,
            'tool_names' => null,
            'connection' => null,
        ];
    }

    /**
     * @return list<array{name: string, servers: list<string>}>
     */
    public static function profiles(GatewayConfig $config): array
    {
        $profiles = [];
        foreach ($config->profiles as $name => $servers) {
            $profiles[] = ['name' => (string) $name, 'servers' => $servers];
        }

        return $profiles;
    }

    /**
     * @return array<string, mixed>
     */
    private function addServer(Call $call, GatewayConfig $config, bool $update): array
    {
        $name = $call->string('name');
        $data = $call->params;
        unset($data['name'], $data['new_name']);
        $server = ServerConfig::fromArray($name, $data);

        $exists = isset($config->servers[$name]);
        if ($update && ! $exists) {
            throw ServiceError::notFound("There is no server named {$name}.");
        }
        if (! $update && $exists) {
            throw ServiceError::invalid("There is a server named {$name} already; change it with server.update.");
        }

        $this->state->save($call->service, $config->withServer($server), $this->by($call));

        return ['server' => self::server($server)];
    }

    /**
     * server.update with `new_name`: the settings and the name change together; its profiles, cached tools and login
     * follow.
     *
     * @return array<string, mixed>
     */
    private function renameServer(Call $call, GatewayConfig $config): array
    {
        $from = $call->string('name');
        $to = $call->string('new_name');
        $data = $call->params;
        unset($data['name'], $data['new_name']);
        $old = $config->servers[$from] ?? throw ServiceError::notFound("There is no server named {$from}.");
        $server = ServerConfig::fromArray($to, $data);
        if (isset($config->servers[$to])) {
            throw ServiceError::invalid("There is a server named {$to} already.");
        }
        if (isset($this->state->loginLinks[$from])) {
            throw ServiceError::invalid("A login to {$from} is running: finish it first, then rename the server.");
        }

        // A login belongs to the address it was made for: it does not go along to another one.
        $login = $old->authKind() === 'oauth' && $server->authKind() === 'oauth' && $old->url === $server->url
            ? $this->state->oauth->get($from)
            : null;
        if ($login !== null) {
            $this->state->oauth->save($to, $login);
        }
        $this->state->tools->rename($from, $to);
        $this->state->loginNeeded = array_values(array_diff($this->state->loginNeeded, [$from, $to]));
        $this->state->save($call->service, $config->withRenamedServer($from, $server), $this->by($call));
        if ($login !== null) {
            $this->state->oauth->forget($from);
        }
        $this->state->log->write("The server {$from} was renamed to {$to} by {$this->by($call)}.");

        return ['server' => self::server($server)];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeServer(Call $call, GatewayConfig $config): array
    {
        $name = $call->string('name');
        if (! isset($config->servers[$name])) {
            throw ServiceError::notFound("There is no server named {$name}.");
        }
        $config = $config->withoutServer($name);
        $this->state->save($call->service, $config, $this->by($call));

        return ['servers' => self::servers($config)];
    }

    /**
     * @return array<string, mixed>
     */
    private function addProfile(Call $call, GatewayConfig $config, bool $update): array
    {
        $name = $call->string('name');
        $servers = $call->params['servers'] ?? null;
        if (! is_array($servers)) {
            throw ServiceError::invalid("{$call->method} needs 'servers': a list of server names.");
        }

        $exists = isset($config->profiles[$name]);
        if ($update && ! $exists) {
            throw ServiceError::notFound("There is no profile named {$name}.");
        }
        if (! $update && $exists) {
            throw ServiceError::invalid("There is a profile named {$name} already; change it with profile.update.");
        }

        $config = $config->withProfile($name, array_values(array_map(strval(...), $servers)));
        $this->state->save($call->service, $config, $this->by($call));

        return ['profiles' => self::profiles($config)];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeProfile(Call $call, GatewayConfig $config): array
    {
        $name = $call->string('name');
        if (! isset($config->profiles[$name])) {
            throw ServiceError::notFound("There is no profile named {$name}.");
        }
        $config = $config->withoutProfile($name);
        $this->state->save($call->service, $config, $this->by($call));

        return ['profiles' => self::profiles($config)];
    }

    private function by(Call $call): string
    {
        return $call->connection->name ?? (string) $call->connection->kind;
    }
}
