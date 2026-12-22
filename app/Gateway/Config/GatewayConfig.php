<?php

declare(strict_types=1);

namespace App\Gateway\Config;

/**
 * The whole configuration: the upstream servers and the profiles (named sets of servers). Immutable: every change
 * returns a new config, checked as a whole.
 */
final readonly class GatewayConfig
{
    /**
     * @param  array<string, ServerConfig>  $servers
     * @param  array<string, list<string>>  $profiles
     */
    public function __construct(
        public array $servers = [],
        public array $profiles = [],
    ) {
        foreach ($profiles as $profile => $names) {
            $missing = array_values(array_diff($names, array_keys($servers)));
            if ($missing !== []) {
                throw new ConfigProblem("Profile '{$profile}' names a server that does not exist: ".implode(', ', $missing).'.');
            }
        }
    }

    /**
     * @param  array<mixed>  $data  config.yaml as parsed
     */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_map(strval(...), array_keys($data)), ['servers', 'profiles']);
        if ($unknown !== []) {
            throw new ConfigProblem('config.yaml has an unknown setting: '.implode(', ', $unknown).'. It holds servers and profiles.');
        }

        $servers = [];
        foreach (self::map($data['servers'] ?? [], 'servers') as $name => $server) {
            throw_unless(is_array($server), ConfigProblem::class, "Server '{$name}' is not a map of settings.");
            $servers[(string) $name] = ServerConfig::fromArray((string) $name, $server);
        }

        $profiles = [];
        foreach (self::map($data['profiles'] ?? [], 'profiles') as $name => $names) {
            $profiles[(string) $name] = self::profileServers((string) $name, $names);
        }

        return new self($servers, $profiles);
    }

    /**
     * @return array{servers: array<string, array<string, mixed>>, profiles: array<string, list<string>>}
     */
    public function toArray(): array
    {
        return [
            'servers' => array_map(fn (ServerConfig $server): array => $server->toArray(), $this->servers),
            'profiles' => $this->profiles,
        ];
    }

    public function withServer(ServerConfig $server): self
    {
        return new self([...$this->servers, $server->name => $server], $this->profiles);
    }

    /** The server $from under its new name (and settings), in the same place; its profiles follow. */
    public function withRenamedServer(string $from, ServerConfig $server): self
    {
        $servers = [];
        foreach ($this->servers as $name => $existing) {
            $servers[$name === $from ? $server->name : $name] = $name === $from ? $server : $existing;
        }

        return new self($servers, array_map(
            fn (array $names): array => array_map(fn (string $name): string => $name === $from ? $server->name : $name, $names),
            $this->profiles,
        ));
    }

    /** Without the server; profiles that named it no longer do (a profile left empty is removed). */
    public function withoutServer(string $name): self
    {
        $servers = $this->servers;
        unset($servers[$name]);
        $profiles = [];
        foreach ($this->profiles as $profile => $names) {
            $left = array_values(array_filter($names, fn (string $server): bool => $server !== $name));
            if ($left !== []) {
                $profiles[$profile] = $left;
            }
        }

        return new self($servers, $profiles);
    }

    /**
     * @param  list<string>  $servers
     */
    public function withProfile(string $name, array $servers): self
    {
        return new self($this->servers, [...$this->profiles, $name => self::profileServers($name, $servers)]);
    }

    public function withoutProfile(string $name): self
    {
        $profiles = $this->profiles;
        unset($profiles[$name]);

        return new self($this->servers, $profiles);
    }

    /**
     * @return list<string>
     */
    private static function profileServers(string $name, mixed $servers): array
    {
        throw_if(preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1, ConfigProblem::class, "'{$name}' cannot be a profile name: lowercase letters, digits, - and _.");
        throw_if(! is_array($servers) || ! array_is_list($servers), ConfigProblem::class, "Profile '{$name}' is not a list of servers.");
        $names = array_values(array_unique(array_map(strval(...), $servers)));
        throw_if($names === [], ConfigProblem::class, "Profile '{$name}' needs at least one server.");

        return $names;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value, string $key): array
    {
        if ($value === null) {
            return [];
        }
        throw_if(! is_array($value) || ($value !== [] && array_is_list($value)), ConfigProblem::class, "config.yaml has {$key} that is not a map by name.");

        return $value;
    }
}
