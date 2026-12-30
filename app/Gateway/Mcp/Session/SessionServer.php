<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Session;

use App\Gateway\Config\ServerConfig;
use App\Gateway\Mcp\Upstream\UpstreamError;
use App\Gateway\Mcp\Upstream\UpstreamFactory;
use App\Gateway\Mcp\Upstream\UpstreamHandler;
use App\Gateway\Mcp\Upstream\Upstreams;
use App\Gateway\SessionName;
use Closure;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Exceptions\TimeoutException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use stdClass;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * The MCP server one session talks to: initialize, tools/list (the gateway tools + the profile's tools from the
 * cache) and tools/call (a gateway tool, or `<server>__<tool>` routed to the upstream). Messages in, messages out:
 * the worker moves the lines. It also handles what upstreams send on their own (UpstreamHandler): list changes,
 * log messages and progress are passed on, elicitation and sampling requests go to the session's client.
 */
final class SessionServer implements UpstreamHandler
{
    /** Which client capability a server request needs. */
    private const array REQUESTS = ['elicitation/create' => 'elicitation', 'sampling/createMessage' => 'sampling', 'roots/list' => 'roots'];

    private stdClass $capabilities;

    private bool $logging = false;

    /** @var array<string, true> servers whose tool list changed, refreshed at the next tick */
    private array $changed = [];

    private bool $listChanged = false;

    /** The progress token of the call that runs now, passed to the upstream. */
    private string|int|null $progressToken = null;

    /** @var (Closure(array<string, mixed>|stdClass): void)|null writes one message to the session */
    private ?Closure $emit = null;

    /** @var (Closure(string, stdClass): stdClass)|null sends a request to the session's client and waits for its answer */
    private ?Closure $ask = null;

    public const array PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const string SEPARATOR = '__';

    /** In the `_meta` of a call: what the AI named its session, so a server can show the user which one it is. */
    private const string SESSION_NAME = 'mcp-gateway/session-name';

    /** Claude Code names a tool mcp__<entry>__<tool> and leaves out names over 128 characters. */
    private const string ENTRY_PREFIX = 'mcp__mcp-gateway__';

    private const int MAX_NAME = 128;

    private ?string $client = null;

    private ?string $name = null;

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
    ) {
        $this->capabilities = new stdClass;
        $this->upstreams->handleWith($this);
    }

    /**
     * @param  Closure(array<string, mixed>|stdClass): void  $emit
     * @param  Closure(string, stdClass): stdClass  $ask
     */
    public function connect(Closure $emit, Closure $ask): void
    {
        $this->emit = $emit;
        $this->ask = $ask;
    }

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
                'initialize' => [$this->initialize($params, $raw?->params->capabilities ?? null), []],
                'ping' => [new stdClass, []],
                'logging/setLevel' => [$this->startLogging(), []],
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
    private function initialize(array $params, mixed $capabilities): array
    {
        $this->capabilities = $capabilities instanceof stdClass ? $capabilities : new stdClass;
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::PROTOCOLS[0];
        $clientName = $params['clientInfo']['name'] ?? null;
        $this->client = is_string($clientName) ? $clientName : null;
        $this->upstreams->reload();
        $this->link->tell('worker.session', ['client' => $this->client]);

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOLS, true) ? $requested : self::PROTOCOLS[0],
            'capabilities' => ['tools' => ['listChanged' => true], 'logging' => new stdClass],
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
            .'session, and gateway_call runs any tool of the profile by name. The user runs several sessions side by '
            .'side: always give gateway_use a session_name that says what this session works on, and call gateway_name '
            .'when that changes.';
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
                    $named->name = self::exposed($server, (string) $tool->name);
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
        $token = $params['_meta']['progressToken'] ?? null;
        $this->progressToken = is_string($token) || is_int($token) ? $token : null;
        $objectArguments = $rawArguments instanceof stdClass ? $rawArguments : (object) $arguments;

        return match ($name) {
            'gateway_profiles' => [self::text($this->profilesText()), []],
            'gateway_status' => [self::text($this->statusText()), []],
            'gateway_use' => $this->use($arguments['profile'] ?? null, $arguments['session_name'] ?? null),
            'gateway_name' => [$this->rename($arguments['name'] ?? null), []],
            'gateway_call' => [$this->gatewayCall($arguments, $objectArguments->arguments ?? null), []],
            'gateway_login' => [$this->login((string) ($arguments['server'] ?? '')), []],
            default => [$this->routed($name, $objectArguments), []],
        };
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function use(mixed $profile, mixed $sessionName): array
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
        $this->name = SessionName::clean($sessionName) ?? $this->name;
        $this->servers = array_values(array_unique($servers));

        $lines = ['Using '.implode(' + ', $names).': '.implode(', ', $this->servers).'.'];
        foreach ($this->servers as $server) {
            try {
                $tools = $this->upstreams->tools($server);
            } catch (Throwable $exception) {
                $config = $this->upstreams->server($server);
                $lines[] = "{$server}: its tools are not known yet. ".($config instanceof ServerConfig ? self::why($config, $exception) : $exception->getMessage());

                continue;
            }
            $lines[] = '';
            $lines[] = "{$server} tools: ".implode(', ', array_map(fn (stdClass $tool): string => self::exposed($server, (string) $tool->name), $tools['tools']));
            if ($tools['instructions'] !== null && trim($tools['instructions']) !== '') {
                $lines[] = "{$server} says: ".trim($tools['instructions']);
            }
        }
        if ($this->name === null) {
            $lines[] = '';
            $lines[] = 'This session has no name yet, so the user cannot tell it from their other sessions: call gateway_name with a few words that say what it works on, as soon as that is clear.';
        }
        $this->report();

        return [self::text(implode("\n", $lines)), [['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function rename(mixed $name): array
    {
        $name = SessionName::clean($name);
        if ($name === null) {
            return self::failure('gateway_name needs name: a few words that say what this session works on.');
        }
        $this->name = $name;
        $this->report();

        return self::text("This session is now called \"{$name}\".");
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
            return self::failure(self::why($config, $exception));
        }
        if (! in_array($tool, $known, true)) {
            // A shortened name: the mapping follows from the cached list.
            $matching = array_values(array_filter($known, fn (string $name): bool => self::exposed($server, $name) === $server.self::SEPARATOR.$tool));
            if ($matching === []) {
                return self::failure("{$server} has no tool {$tool}. Its tools: ".implode(', ', $known).'.');
            }
            $tool = $matching[0];
        }

        $wasConnected = $this->upstreams->isConnected($server);
        $this->link->tell('call.started', ['server' => $server, 'tool' => $tool]);
        $started = microtime(true);
        $ok = false;
        $answered = false;
        $request = ['name' => $tool, 'arguments' => $arguments];
        $meta = array_filter([
            'progressToken' => $this->progressToken,
            // Only to a server on this computer: the name says what the user works on.
            self::SESSION_NAME => $config->type === 'stdio' ? $this->name : null,
        ], fn (string|int|null $value): bool => $value !== null);
        if ($meta !== []) {
            $request['_meta'] = $meta; // an array: laravel/mcp adds its own keys to it for newer servers
        }
        try {
            try {
                $result = $this->upstreams->client($server)->request('tools/call', $request);
            } catch (AuthorizationRequiredException $exception) {
                throw_if($config->authKind() !== 'oauth', $exception);
                // A 401 with a token that looked valid: one refresh, one retry.
                $this->upstreams->tokenFailed($server);
                $result = $this->upstreams->client($server)->request('tools/call', $request);
            }
            $answered = true;
            $ok = ($result->isError ?? false) !== true;
            if ($this->upstreams->restarted($server)) {
                $this->link->tell('upstream.restarted', ['server' => $server]);
                $note = (object) ['type' => 'text', 'text' => "Note: {$server} was restarted (a new process) and lost what it kept in memory. Set up again what this session set up before (for aibus: call bus_session again)."];
                $result->content = [$note, ...(is_array($result->content ?? null) ? $result->content : [])];
            }

            return $result;
        } catch (JsonRpcException $exception) {
            $answered = $this->upstreams->isConnected($server);
            throw new UpstreamError($exception->getMessage(), $exception->getCode());
        } catch (TimeoutException $exception) {
            $this->upstreams->restarted($server);
            // One slow tool does not mean the server is gone; no answer to the connect itself does.
            if (! $this->upstreams->isConnected($server)) {
                $this->upstreams->failed($server, $exception);
            }
            $seconds = rtrim(rtrim(number_format($config->timeout ?? ($config->type === 'http' ? UpstreamFactory::HTTP_TIMEOUT : 0), 1, '.', ''), '0'), '.');

            if ($config->type === 'http') {
                return self::failure("{$server} did not answer within {$seconds} s; the call was stopped.");
            }

            return self::failure("{$server} did not answer within {$seconds} s; the call was stopped, and {$server} starts again on the next call, without what it kept in memory.");
        } catch (Throwable $exception) {
            $this->upstreams->restarted($server);
            $this->upstreams->failed($server, $exception);

            return self::failure(self::why($config, $exception));
        } finally {
            $this->link->tell('call.log', ['server' => $server, 'tool' => $tool, 'ok' => $ok, 'answered' => $answered, 'version' => $this->upstreams->version($server), 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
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
            'name' => $this->name,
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
        $groups = $this->serverGroups();
        foreach ($profiles as $name => $servers) {
            $lines[] = "{$name}:";
            foreach ($servers as $server) {
                $config = $this->upstreams->server($server);
                $kind = $config instanceof ServerConfig ? $config->type.($config->authKind() === 'none' ? '' : ", {$config->authKind()}") : 'unknown';
                $state = $this->upstreams->isConnected($server) ? 'connected' : 'not connected';
                $group = isset($groups[$server]) ? "group {$groups[$server]}, " : '';
                $lines[] = "  {$server} ({$group}{$kind}, {$state})";
            }
        }

        return implode("\n", $lines);
    }

    private function statusText(): string
    {
        $connected = $this->upstreams->connected();

        return implode("\n", [
            "Session {$this->session}.",
            'Name: '.($this->name === null ? 'none yet (give one with gateway_name).' : "{$this->name}."),
            'Profile: '.($this->profiles === [] ? 'none picked (use gateway_use).' : $this->profileLabel().'.'),
            ...$this->groupLines(),
            'Connected: '.($connected === [] ? 'nothing yet (servers start on their first call).' : implode(', ', $connected).'.'),
            'Logins needed: '.$this->loginsNeeded(),
        ]);
    }

    /**
     * The groups as they are now: the session's own configuration is as old as its last gateway_use.
     *
     * @return array<string, string|null>
     */
    private function serverGroups(): array
    {
        try {
            return array_column($this->link->call('server.list')['servers'], 'group', 'name');
        } catch (Throwable) {
            return array_map(fn (ServerConfig $server): ?string => $server->group, $this->upstreams->config()->servers);
        }
    }

    /**
     * Which of the session's servers are production, dev, or what else the user calls it; nothing without groups.
     *
     * @return list<string>
     */
    private function groupLines(): array
    {
        $groups = [];
        $groupOf = $this->serverGroups();
        foreach ($this->servers as $server) {
            if (isset($groupOf[$server])) {
                $groups[$groupOf[$server]][] = $server;
            }
        }

        return $groups === [] ? [] : ['Groups: '.implode('; ', array_map(
            fn (int|string $group, array $servers): string => "{$group}: ".implode(', ', $servers),
            array_keys($groups),
            $groups,
        )).'.'];
    }

    private function loginsNeeded(): string
    {
        $needed = [];
        foreach ($this->servers as $server) {
            $config = $this->upstreams->server($server);
            if (! $config instanceof ServerConfig || $config->authKind() !== 'oauth') {
                continue;
            }
            try {
                if ($this->link->call('login.status', ['server' => $server])['state'] !== 'ok') {
                    $needed[] = $server;
                }
            } catch (Throwable) {
                $needed[] = $server;
            }
        }

        return $needed === [] ? 'none.' : implode(', ', $needed).' (use gateway_login, or the user runs `mcp-gateway login <server>`).';
    }

    /**
     * @return array<string, mixed>
     */
    private function login(string $server): array
    {
        if ($server === '') {
            return self::failure('gateway_login needs server.');
        }
        try {
            $link = (string) $this->link->call('login.start', ['server' => $server])['link'];
        } catch (Throwable $exception) {
            return self::failure($exception->getMessage());
        }

        return self::text("Open this link to log in to {$server}: {$link}\nThe login finishes in the browser (within five minutes); then {$server}'s tools work.");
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
     * The name a session sees: `<server>__<tool>`, or, when Claude Code's full name would pass 128 characters, the
     * start of it with a short hash of the real name (the same every time, so it needs no stored mapping).
     */
    public static function exposed(string $server, string $tool): string
    {
        $name = $server.self::SEPARATOR.$tool;
        if (strlen(self::ENTRY_PREFIX.$name) <= self::MAX_NAME) {
            return $name;
        }
        $hash = substr(hash('sha256', $server.'/'.$tool), 0, 6);
        $keep = self::MAX_NAME - strlen(self::ENTRY_PREFIX) - strlen($server) - strlen(self::SEPARATOR) - 7;

        return $server.self::SEPARATOR.substr($tool, 0, max(1, $keep)).'_'.$hash;
    }

    /**
     * Why an upstream failed, in a sentence the AI and the user can act on.
     */
    private static function why(ServerConfig $server, Throwable $exception): string
    {
        $name = $server->name;
        if ($exception instanceof ServiceError) {
            return $exception->getMessage();
        }
        if ($exception instanceof AuthorizationRequiredException) {
            return Upstreams::refused($server);
        }
        if ($server->type === 'http') {
            return "{$name} could not be reached: {$exception->getMessage()}";
        }

        return "{$name} stopped during the call ({$exception->getMessage()}). It starts again on the next call, without what it kept in memory.";
    }

    /**
     * @return array<string, mixed>
     */
    private function startLogging(): array
    {
        $this->logging = true;

        return [];
    }

    public function notification(string $server, stdClass $frame): void
    {
        $params = $frame->params ?? new stdClass;
        switch ($frame->method ?? null) {
            case 'notifications/tools/list_changed':
                $this->changed[$server] = true;
                break;
            case 'notifications/message':
                $data = $params->data ?? '';
                $text = is_string($data) ? $data : (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $level = is_string($params->level ?? null) ? $params->level : 'info';
                $this->link->tell('upstream.log', ['server' => $server, 'level' => $level, 'text' => mb_substr($text, 0, 500)]);
                if ($this->logging && $this->emit instanceof Closure) {
                    $forward = $params instanceof stdClass ? clone $params : new stdClass;
                    $forward->logger = $server;
                    ($this->emit)(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => $forward]);
                }
                break;
            case 'notifications/progress':
                if ($this->emit instanceof Closure) {
                    ($this->emit)($frame);
                }
                break;
        }
    }

    public function request(string $server, stdClass $frame): stdClass
    {
        $method = is_string($frame->method ?? null) ? $frame->method : '';
        $capability = self::REQUESTS[$method] ?? null;
        if ($capability === null || ! property_exists($this->capabilities, $capability) || ! $this->ask instanceof Closure) {
            return (object) ['error' => (object) [
                'code' => -32601,
                'message' => "The client of this mcp-gateway session cannot answer {$method}: mcp-gateway passes it on only when the client supports it.",
            ]];
        }
        $params = ($frame->params ?? null) instanceof stdClass ? $frame->params : new stdClass;

        return ($this->ask)($method, $params);
    }

    public function clientCapabilities(): stdClass
    {
        $capabilities = new stdClass;
        foreach (array_unique(self::REQUESTS) as $capability) {
            if (property_exists($this->capabilities, $capability)) {
                $capabilities->{$capability} = $this->capabilities->{$capability};
            }
        }

        return $capabilities;
    }

    /**
     * Work between messages: read the tool lists that changed (of an HTTP server, the service then tells every session
     * using it), and go back to the cached list of a server that was started again.
     */
    public function tick(): void
    {
        $this->upstreams->idle();
        foreach ($this->upstreams->dropOutdatedTools() as $server) {
            if (in_array($server, $this->servers, true)) {
                $this->listChanged = true;
            }
        }
        foreach (array_keys($this->changed) as $server) {
            unset($this->changed[$server]);
            try {
                // The upstream said its list changed: this session hears of it; other sessions only when the cached
                // list really differs (the service's tools.changed).
                $this->upstreams->toolsChanged($server);
                if (in_array($server, $this->servers, true)) {
                    $this->listChanged = true;
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, "worker {$this->session}: refreshing the tools of {$server} failed: {$exception->getMessage()}\n");
            }
        }
    }

    /**
     * An event from the service.
     *
     * @param  array<string, mixed>  $event
     */
    public function serviceEvent(array $event): void
    {
        if (($event['event'] ?? null) !== 'tools.changed') {
            return;
        }
        $server = (string) ($event['data']['server'] ?? '');
        if (! $this->upstreams->ownChange($server) && ! $this->upstreams->hasOwnTools($server) && in_array($server, $this->servers, true)) {
            $this->listChanged = true;
        }
    }

    /**
     * Sends tools/list_changed once when one of the session's servers changed its tools.
     */
    public function flush(): void
    {
        if ($this->listChanged && $this->emit instanceof Closure) {
            $this->listChanged = false;
            ($this->emit)(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']);
        }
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
