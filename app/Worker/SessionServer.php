<?php

declare(strict_types=1);

namespace App\Worker;

use App\Config\ServerConfig;
use Laravel\Mcp\Exceptions\JsonRpcException;
use stdClass;
use Throwable;

/**
 * The MCP server one session talks to: initialize, tools/list (the gateway tools + the profile's tools from the
 * cache) and tools/call (a gateway tool, or `<server>__<tool>` routed to the upstream). Messages in, messages out:
 * the worker moves the lines.
 */
final class SessionServer
{
    public const array PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const string SEPARATOR = '__';

    private ?string $client = null;

    /** @var list<string> the picked profiles */
    private array $profiles = [];

    /** @var list<string> the servers of the picked profiles */
    private array $servers = [];

    /**
     * @param  list<string>|null  $allow  the profiles this session may use (null: all)
     */
    public function __construct(
        private readonly string $session,
        private readonly ?array $allow,
        private readonly Upstreams $upstreams,
        private readonly ServiceLink $link,
        private readonly string $version,
    ) {}

    /**
     * @param  array<string, mixed>  $message  one JSON-RPC message from the client
     * @param  stdClass|null  $raw  the same message with JSON objects kept as objects (for tool arguments)
     * @return list<array<string, mixed>> what goes back: the answer, then notifications
     */
    public function handle(array $message, ?stdClass $raw = null): array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        if (! is_string($method) || $id === null) {
            return []; // a notification, or the client's answer to a request of ours
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            [$result, $notifications] = match ($method) {
                'initialize' => [$this->initialize($params), []],
                'ping' => [new stdClass, []],
                'tools/list' => [['tools' => $this->toolList()], []],
                'tools/call' => $this->callTool($params, $raw?->params->arguments ?? null),
                default => throw new UpstreamError("Method not found: {$method}", -32601),
            };
        } catch (UpstreamError $error) {
            return [self::error($id, $error->getCode(), $error->getMessage())];
        }

        return [['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], ...$notifications];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::PROTOCOLS[0];
        $clientName = $params['clientInfo']['name'] ?? null;
        $this->client = is_string($clientName) ? $clientName : null;
        $this->upstreams->reload();
        $this->link->tell('worker.session', ['client' => $this->client]);

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOLS, true) ? $requested : self::PROTOCOLS[0],
            'capabilities' => ['tools' => ['listChanged' => true]],
            'serverInfo' => ['name' => 'mcp-gateway', 'version' => $this->version],
            'instructions' => $this->instructions(),
        ];
    }

    private function instructions(): string
    {
        $profiles = array_map(
            fn (string $name, array $servers): string => "{$name} (".implode(', ', $servers).')',
            array_keys($this->allowedProfiles()),
            $this->allowedProfiles(),
        );
        $text = 'mcp-gateway puts many MCP servers behind this one entry. Pick a profile with gateway_use to get its '
            .'servers\' tools (named <server>__<tool>); gateway_profiles lists the profiles, gateway_status shows this '
            .'session, and gateway_call runs any tool of the profile by name.';
        $list = $profiles === [] ? ' There are no profiles yet.' : ' Profiles: '.implode(', ', $profiles).'.';

        return mb_substr($text.$list, 0, 4000);
    }

    /**
     * @return list<array<string, mixed>|stdClass>
     */
    private function toolList(): array
    {
        $tools = GatewayTools::definitions();
        foreach ($this->servers as $server) {
            try {
                foreach ($this->upstreams->tools($server)['tools'] as $tool) {
                    $named = clone $tool;
                    $named->name = $server.self::SEPARATOR.$tool->name;
                    $tools[] = $named;
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, "worker {$this->session}: the tools of {$server} are not known: {$exception->getMessage()}\n");
            }
        }

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  mixed  $rawArguments  the arguments with JSON objects kept as objects
     * @return array{0: array<string, mixed>|stdClass, 1: list<array<string, mixed>>}
     */
    private function callTool(array $params, mixed $rawArguments): array
    {
        $name = (string) ($params['name'] ?? '');
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $objectArguments = $rawArguments instanceof stdClass ? $rawArguments : (object) $arguments;

        return match ($name) {
            'gateway_profiles' => [self::text($this->profilesText()), []],
            'gateway_status' => [self::text($this->statusText()), []],
            'gateway_use' => $this->use($arguments['profile'] ?? null),
            'gateway_call' => [$this->gatewayCall($arguments, $objectArguments->arguments ?? null), []],
            default => [$this->routed($name, $objectArguments), []],
        };
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function use(mixed $profile): array
    {
        $names = is_array($profile) ? array_values(array_map(strval(...), $profile)) : (is_string($profile) && $profile !== '' ? [$profile] : []);
        if ($names === []) {
            return [self::failure('gateway_use needs profile: one profile name, or a list.'), []];
        }

        $this->upstreams->reload();
        $allowed = $this->allowedProfiles();
        foreach ($names as $name) {
            if (! isset($this->upstreams->config()->profiles[$name])) {
                return [self::failure("There is no profile {$name}. ".$this->profilesHint()), []];
            }
            if (! isset($allowed[$name])) {
                return [self::failure("This session may not use profile {$name}. ".$this->profilesHint()), []];
            }
        }

        $servers = [];
        foreach ($names as $name) {
            $servers = [...$servers, ...$allowed[$name]];
        }
        $this->profiles = $names;
        $this->servers = array_values(array_unique($servers));

        $lines = ['Using '.implode(' + ', $names).': '.implode(', ', $this->servers).'.'];
        foreach ($this->servers as $server) {
            try {
                $tools = $this->upstreams->tools($server);
            } catch (Throwable $exception) {
                $lines[] = "{$server}: its tools are not known yet ({$exception->getMessage()}).";

                continue;
            }
            $lines[] = '';
            $lines[] = "{$server} tools: ".implode(', ', array_map(fn (stdClass $tool): string => $server.self::SEPARATOR.$tool->name, $tools['tools']));
            if ($tools['instructions'] !== null && trim($tools['instructions']) !== '') {
                $lines[] = "{$server} says: ".trim($tools['instructions']);
            }
        }
        $this->report();

        return [self::text(implode("\n", $lines)), [['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|stdClass
     */
    private function gatewayCall(array $arguments, mixed $rawToolArguments): array|stdClass
    {
        $server = (string) ($arguments['server'] ?? '');
        $tool = (string) ($arguments['tool'] ?? '');
        if ($server === '' || $tool === '') {
            return self::failure('gateway_call needs server and tool (and arguments, an object).');
        }
        $toolArguments = $rawToolArguments instanceof stdClass ? $rawToolArguments : new stdClass;

        try {
            return $this->callUpstream($server, $tool, $toolArguments);
        } catch (UpstreamError $error) {
            return self::failure("{$server} answered with an error: {$error->getMessage()}");
        }
    }

    /**
     * @return array<string, mixed>|stdClass
     */
    private function routed(string $name, stdClass $arguments): array|stdClass
    {
        $position = strpos($name, self::SEPARATOR);
        if ($position === false) {
            return self::failure("There is no tool {$name}. ".$this->toolsHint());
        }

        return $this->callUpstream(substr($name, 0, $position), substr($name, $position + strlen(self::SEPARATOR)), $arguments);
    }

    /**
     * @return array<string, mixed>|stdClass the upstream's result as it sent it, or the gateway's refusal
     */
    private function callUpstream(string $server, string $tool, stdClass $arguments): array|stdClass
    {
        if ($this->servers === []) {
            return self::failure('This session has no profile yet: pick one with gateway_use first. '.$this->profilesHint());
        }
        if (! in_array($server, $this->servers, true)) {
            return self::failure("{$server} is not in this session's profile ({$this->profileLabel()}). ".$this->profilesHint());
        }
        $config = $this->upstreams->server($server);
        if (! $config instanceof ServerConfig) {
            return self::failure("There is no server named {$server} any more.");
        }
        try {
            $known = array_map(fn (stdClass $tool): string => (string) $tool->name, $this->upstreams->tools($server)['tools']);
        } catch (Throwable $exception) {
            return self::failure("{$server} could not be reached: {$exception->getMessage()}");
        }
        if (! in_array($tool, $known, true)) {
            return self::failure("{$server} has no tool {$tool}. Its tools: ".implode(', ', $known).'.');
        }

        $wasConnected = $this->upstreams->isConnected($server);
        $started = microtime(true);
        $ok = false;
        try {
            $result = $this->upstreams->client($server)->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);
            $ok = ($result->isError ?? false) !== true;

            return $result;
        } catch (JsonRpcException $exception) {
            throw new UpstreamError($exception->getMessage(), $exception->getCode());
        } catch (Throwable $exception) {
            $this->upstreams->disconnect($server);

            return self::failure("{$server} failed: {$exception->getMessage()}");
        } finally {
            $this->link->tell('call.log', ['server' => $server, 'tool' => $tool, 'ok' => $ok, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
            if ($wasConnected !== $this->upstreams->isConnected($server)) {
                $this->report();
            }
        }
    }

    private function report(): void
    {
        $this->link->tell('worker.session', [
            'profile' => $this->profiles === [] ? null : implode('+', $this->profiles),
            'connected' => $this->upstreams->connected(),
        ]);
    }

    /**
     * The profiles this session may use, with their servers.
     *
     * @return array<string, list<string>>
     */
    private function allowedProfiles(): array
    {
        $profiles = $this->upstreams->config()->profiles;
        if ($this->allow === null) {
            return $profiles;
        }

        return array_intersect_key($profiles, array_flip($this->allow));
    }

    private function profilesText(): string
    {
        $profiles = $this->allowedProfiles();
        if ($profiles === []) {
            return 'There are no profiles this session may use. The user adds them with `mcp-gateway profile:add`.';
        }
        $lines = [];
        foreach ($profiles as $name => $servers) {
            $lines[] = "{$name}:";
            foreach ($servers as $server) {
                $config = $this->upstreams->server($server);
                $kind = $config instanceof ServerConfig ? $config->type.($config->authKind() === 'none' ? '' : ", {$config->authKind()}") : 'unknown';
                $state = $this->upstreams->isConnected($server) ? 'connected' : 'not connected';
                $lines[] = "  {$server} ({$kind}, {$state})";
            }
        }

        return implode("\n", $lines);
    }

    private function statusText(): string
    {
        $connected = $this->upstreams->connected();

        return implode("\n", [
            "Session {$this->session}.",
            'Profile: '.($this->profiles === [] ? 'none picked (use gateway_use).' : $this->profileLabel().'.'),
            'Connected: '.($connected === [] ? 'nothing yet (servers start on their first call).' : implode(', ', $connected).'.'),
            'Logins needed: none.',
        ]);
    }

    private function profileLabel(): string
    {
        return implode(' + ', $this->profiles).': '.implode(', ', $this->servers);
    }

    private function profilesHint(): string
    {
        $names = array_keys($this->allowedProfiles());

        return $names === [] ? 'This session may use no profile.' : 'Profiles you may use: '.implode(', ', $names).' (see gateway_profiles).';
    }

    private function toolsHint(): string
    {
        return $this->servers === [] ? 'Pick a profile with gateway_use first.' : 'Upstream tools are named <server>__<tool>; see tools/list or gateway_use.';
    }

    /**
     * @return array<string, mixed>
     */
    public static function text(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @return array<string, mixed>
     */
    public static function failure(string $text): array
    {
        return [...self::text($text), 'isError' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
