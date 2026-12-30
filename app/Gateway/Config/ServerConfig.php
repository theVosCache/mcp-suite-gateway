<?php

declare(strict_types=1);

namespace App\Gateway\Config;

/**
 * One upstream server as config.yaml has it. Never holds a secret: tokens and header values only name a secret in
 * the token store (`secret:<name>`).
 */
final readonly class ServerConfig
{
    /** The settings of a server, as config.yaml names them. */
    public const array KEYS = ['type', 'group', 'command', 'args', 'env', 'url', 'auth', 'tools', 'timeout'];

    /** What tells groups apart on a screen and in an answer to an AI: one short line. */
    private const string GROUP = '/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,29}$/uD';

    private const string SECRET = '/^secret:[A-Za-z0-9_.-]+$/';

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @param  string|array<string, mixed>|null  $auth  'oauth', ['bearer' => 'secret:x'], ['headers' => [...]], or
     *                                                  ['oauth' => ['scopes' => ..., 'client_id' => ...]]
     * @param  list<string>|null  $toolsOnly
     * @param  list<string>|null  $toolsExcept
     */
    private function __construct(
        public string $name,
        public string $type,
        public ?string $command = null,
        public array $args = [],
        public array $env = [],
        public ?string $url = null,
        public string|array|null $auth = null,
        public ?array $toolsOnly = null,
        public ?array $toolsExcept = null,
        public ?float $timeout = null,
        public ?string $group = null,
    ) {}

    public static function checkName(string $name): void
    {
        throw_if(preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1 || str_contains($name, '__'), ConfigProblem::class, "'{$name}' cannot be a server name: lowercase letters, digits, - and _ (no double _).");
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(string $name, array $data): self
    {
        self::checkName($name);

        $unknown = array_diff(array_map(strval(...), array_keys($data)), self::KEYS);
        if ($unknown !== []) {
            throw new ConfigProblem("Server '{$name}' has an unknown setting: ".implode(', ', $unknown).'.');
        }

        $type = $data['type'] ?? null;
        throw_unless(in_array($type, ['stdio', 'http'], true), ConfigProblem::class, "Server '{$name}' needs a type: stdio or http.");

        [$only, $except] = self::tools($name, $data['tools'] ?? null);
        $timeout = isset($data['timeout']) && is_numeric($data['timeout']) ? (float) $data['timeout'] : null;
        $env = self::stringMap($name, 'env', $data['env'] ?? []);
        $group = self::group($name, $data['group'] ?? null);

        if ($type === 'stdio') {
            $command = $data['command'] ?? null;
            throw_if(! is_string($command) || trim($command) === '', ConfigProblem::class, "Server '{$name}' (stdio) needs a command.");
            $args = $data['args'] ?? [];
            throw_if(! is_array($args) || ! array_is_list($args), ConfigProblem::class, "Server '{$name}' has args that are not a list.");

            return new self($name, 'stdio', trim($command), array_map(strval(...), $args), $env, toolsOnly: $only, toolsExcept: $except, timeout: $timeout, group: $group);
        }

        $url = $data['url'] ?? null;
        throw_if(! is_string($url) || trim($url) === '', ConfigProblem::class, "Server '{$name}' (http) needs a url.");
        $scheme = parse_url($url, PHP_URL_SCHEME);
        throw_unless(in_array($scheme, ['http', 'https'], true), ConfigProblem::class, "Server '{$name}' needs an http or https url, not {$url}.");

        return new self($name, 'http', url: $url, auth: self::auth($name, $data['auth'] ?? null), toolsOnly: $only, toolsExcept: $except, timeout: $timeout, group: $group);
    }

    /** The same server in another group, or in none. */
    public function inGroup(?string $group): self
    {
        return self::fromArray($this->name, [...$this->toArray(), 'group' => $group]);
    }

    /** none, oauth, bearer or headers. */
    public function authKind(): string
    {
        return match (true) {
            $this->auth === null => 'none',
            $this->auth === 'oauth', is_array($this->auth) && isset($this->auth['oauth']) => 'oauth',
            is_array($this->auth) && isset($this->auth['bearer']) => 'bearer',
            default => 'headers',
        };
    }

    /**
     * The names of the secrets this server uses (bearer, headers and env values that are `secret:<name>`).
     *
     * @return list<string>
     */
    public function secretNames(): array
    {
        $values = [...array_values($this->env)];
        if (is_array($this->auth)) {
            if (isset($this->auth['bearer']) && is_string($this->auth['bearer'])) {
                $values[] = $this->auth['bearer'];
            }
            if (isset($this->auth['headers']) && is_array($this->auth['headers'])) {
                $values = [...$values, ...array_map(strval(...), array_values($this->auth['headers']))];
            }
        }

        return array_values(array_unique(array_map(
            fn (string $value): string => substr($value, 7),
            array_filter($values, fn (string $value): bool => preg_match(self::SECRET, $value) === 1),
        )));
    }

    /**
     * @return array<string, mixed> as config.yaml has it
     */
    public function toArray(): array
    {
        $data = ['type' => $this->type];
        if ($this->group !== null) {
            $data['group'] = $this->group;
        }
        if ($this->type === 'stdio') {
            $data['command'] = $this->command;
            if ($this->args !== []) {
                $data['args'] = $this->args;
            }
        } else {
            $data['url'] = $this->url;
            if ($this->auth !== null) {
                $data['auth'] = $this->auth;
            }
        }
        if ($this->env !== []) {
            $data['env'] = $this->env;
        }
        if ($this->toolsOnly !== null) {
            $data['tools'] = ['only' => $this->toolsOnly];
        }
        if ($this->toolsExcept !== null) {
            $data['tools'] = ['except' => $this->toolsExcept];
        }
        if ($this->timeout !== null) {
            $data['timeout'] = $this->timeout;
        }

        return $data;
    }

    private static function group(string $name, mixed $group): ?string
    {
        if ($group === null) {
            return null;
        }
        $label = is_string($group) || is_int($group) ? trim((string) $group) : null;
        if ($label === '') {
            return null;
        }
        throw_if($label === null || preg_match(self::GROUP, $label) !== 1, ConfigProblem::class, "Server '{$name}' has a group that is not a short name: letters, digits, spaces, . - and _, 30 at most.");

        return $label;
    }

    /**
     * @return string|array<string, mixed>|null
     */
    private static function auth(string $name, mixed $auth): string|array|null
    {
        if ($auth === null || $auth === 'none') {
            return null;
        }
        if ($auth === 'oauth') {
            return 'oauth';
        }
        throw_if(! is_array($auth) || count($auth) !== 1, ConfigProblem::class, "Server '{$name}' has an auth that is not oauth, {bearer: secret:<name>} or {headers: {...}}.");
        if (array_key_exists('oauth', $auth)) {
            $oauth = is_array($auth['oauth']) ? $auth['oauth'] : [];
            $unknown = array_diff(array_map(strval(...), array_keys($oauth)), ['scopes', 'client_id']);
            if ($unknown !== []) {
                throw new ConfigProblem("Server '{$name}' has an unknown oauth setting: ".implode(', ', $unknown).'.');
            }

            return ['oauth' => $oauth];
        }
        if (array_key_exists('bearer', $auth)) {
            self::secretReference($name, 'bearer token', $auth['bearer']);

            return ['bearer' => $auth['bearer']];
        }
        if (array_key_exists('headers', $auth) && is_array($auth['headers']) && $auth['headers'] !== []) {
            $headers = [];
            foreach ($auth['headers'] as $header => $value) {
                self::secretReference($name, "header {$header}", $value);
                $headers[(string) $header] = (string) $value;
            }

            return ['headers' => $headers];
        }

        throw new ConfigProblem("Server '{$name}' has an auth that is not oauth, {bearer: secret:<name>} or {headers: {...}}.");
    }

    private static function secretReference(string $name, string $what, mixed $value): void
    {
        throw_if(! is_string($value) || preg_match(self::SECRET, $value) !== 1, ConfigProblem::class, "Server '{$name}': the {$what} must name a secret in the token store (secret:<name>), never hold the value. Set it with `mcp-gateway secret:set <name>`.");
    }

    /**
     * @return array{0: list<string>|null, 1: list<string>|null}
     */
    private static function tools(string $name, mixed $tools): array
    {
        if ($tools === null) {
            return [null, null];
        }
        throw_unless(is_array($tools), ConfigProblem::class, "Server '{$name}' has tools that are not {only: [...]} or {except: [...]}.");
        throw_if(isset($tools['only'], $tools['except']), ConfigProblem::class, "Server '{$name}' has tools.only and tools.except; use one.");
        $only = isset($tools['only']) ? array_values(array_map(strval(...), (array) $tools['only'])) : null;
        $except = isset($tools['except']) ? array_values(array_map(strval(...), (array) $tools['except'])) : null;

        return [$only, $except];
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(string $name, string $key, mixed $value): array
    {
        throw_unless(is_array($value), ConfigProblem::class, "Server '{$name}' has {$key} that is not a map of names to values.");
        $map = [];
        foreach ($value as $k => $v) {
            throw_unless(is_scalar($v), ConfigProblem::class, "Server '{$name}' has {$key}.{$k} that is not a single value.");
            $map[(string) $k] = (string) $v;
        }

        return $map;
    }
}
