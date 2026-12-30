<?php

declare(strict_types=1);

namespace App\Commands;

/**
 * server:add and server:update: one server from options. Secrets are named, never given: --bearer=search means
 * secret:search in the token store.
 */
class ServerAddCommand extends GatewayCommand
{
    protected $signature = 'server:add {name : The server name, such as aibus}
        {--stdio= : A stdio server: the command to run}
        {--arg=* : An argument of the command (repeat for more)}
        {--env-var=* : NAME=value for the command (value may be secret:<name>)}
        {--http= : An HTTP server: its MCP url}
        {--oauth : The HTTP server logs in with OAuth}
        {--bearer= : The name of the secret that holds its bearer token}
        {--header=* : Header=secret name, such as X-Api-Key=search}
        {--only=* : Show only this tool (repeat for more)}
        {--except=* : Hide this tool (repeat for more)}
        {--group= : The group it is shown under, such as dev or production}
        {--timeout= : Seconds a call may take (default: none for stdio)}';

    protected $description = 'Add an upstream server';

    protected string $method = 'server.add';

    protected string $done = 'Added';

    public function handle(): int
    {
        $server = $this->serverFromOptions();
        if ($server === null) {
            return self::FAILURE;
        }
        $answer = $this->callService($this->method, $this->params($server));
        if ($answer === null) {
            return self::FAILURE;
        }
        $this->info("{$this->done} server {$answer['server']['name']} ({$answer['server']['type']}, auth {$answer['server']['auth']}).");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    protected function params(array $server): array
    {
        return $server;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serverFromOptions(): ?array
    {
        $stdio = $this->option('stdio');
        $http = $this->option('http');
        if (! is_string($stdio) && ! is_string($http) || is_string($stdio) && is_string($http)) {
            $this->sayError('Give one of --stdio=<command> or --http=<url>.');

            return null;
        }

        $server = ['name' => $this->argument('name')];
        if (is_string($stdio)) {
            $server += ['type' => 'stdio', 'command' => $stdio, 'args' => array_values((array) $this->option('arg'))];
        } else {
            $server += ['type' => 'http', 'url' => $http];
            $auth = $this->auth();
            if ($auth === false) {
                return null;
            }
            if ($auth !== null) {
                $server['auth'] = $auth;
            }
        }

        $env = $this->pairs((array) $this->option('env-var'), '--env-var');
        if ($env === null) {
            return null;
        }
        if ($env !== []) {
            $server['env'] = $env;
        }
        if ($this->option('only') !== []) {
            $server['tools'] = ['only' => array_values((array) $this->option('only'))];
        }
        if ($this->option('except') !== []) {
            $server['tools'] = ['except' => array_values((array) $this->option('except'))];
        }
        if (is_numeric($this->option('timeout'))) {
            $server['timeout'] = (float) $this->option('timeout');
        }

        if (is_string($this->option('group'))) {
            $server['group'] = $this->option('group');
        }

        return $server;
    }

    /**
     * @return string|array<string, mixed>|false|null false after an error
     */
    private function auth(): string|array|false|null
    {
        $bearer = $this->option('bearer');
        $headers = $this->pairs((array) $this->option('header'), '--header');
        if ($headers === null) {
            return false;
        }
        $given = (int) $this->option('oauth') + (int) is_string($bearer) + (int) ($headers !== []);
        if ($given > 1) {
            $this->sayError('Give one of --oauth, --bearer or --header.');

            return false;
        }

        return match (true) {
            (bool) $this->option('oauth') => 'oauth',
            is_string($bearer) => ['bearer' => self::secretReference($bearer)],
            $headers !== [] => ['headers' => array_map(self::secretReference(...), $headers)],
            default => null,
        };
    }

    private static function secretReference(string $name): string
    {
        return str_starts_with($name, 'secret:') ? $name : 'secret:'.$name;
    }

    /**
     * @param  array<mixed>  $values  NAME=value
     * @return array<string, string>|null
     */
    private function pairs(array $values, string $option): ?array
    {
        $pairs = [];
        foreach ($values as $value) {
            $parts = explode('=', (string) $value, 2);
            if (count($parts) !== 2 || $parts[0] === '') {
                $this->sayError("{$option} takes NAME=value, not {$value}.");

                return null;
            }
            $pairs[$parts[0]] = $parts[1];
        }

        return $pairs;
    }
}
