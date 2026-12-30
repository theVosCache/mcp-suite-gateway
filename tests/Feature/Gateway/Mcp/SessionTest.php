<?php

declare(strict_types=1);

use App\Gateway\Mcp\Session\SessionServer;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', fakeServer($this->home, 'other'));
    $cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $cli->call('profile.add', ['name' => 'ops', 'servers' => ['other']]);
});

it('answers initialize as an MCP server, and refuses server/discover', function (): void {
    $session = new McpSession($this->home);

    $discover = $session->request('server/discover');
    $result = $session->initialize();

    expect($discover['error']['code'])->toBe(-32601)
        ->and($result['protocolVersion'])->toBe('2025-11-25')
        ->and($result['serverInfo']['name'])->toBe('mcp-gateway')
        ->and($result['capabilities']['tools']['listChanged'])->toBeTrue()
        ->and($result['instructions'])->toContain('gateway_use')->toContain('personal (fake)')->toContain('ops (other)');
});

it('lists only the gateway tools until a profile is picked, always loaded', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $tools = $session->tools();

    expect(array_column($tools, 'name'))->toBe(['gateway_profiles', 'gateway_use', 'gateway_name', 'gateway_status', 'gateway_login', 'gateway_call'])
        ->and($tools[0]['_meta']['anthropic/alwaysLoad'])->toBeTrue()
        ->and($tools[0]['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tools[1]['annotations']['readOnlyHint'])->toBeFalse()
        ->and($tools[2]['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => false]);
});

it('gives the profile tools after gateway_use, unchanged, and tells the client the list changed', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $use = $session->call('gateway_use', ['profile' => 'personal']);
    $changed = $session->notification('notifications/tools/list_changed');
    $tools = $session->tools();
    $upstream = array_values(array_filter($tools, fn (array $tool): bool => str_starts_with($tool['name'], 'fake__')));

    $expected = array_map(fn (array $tool): array => [...$tool, 'name' => SessionServer::exposed('fake', $tool['name'])], fakeToolsDirect());

    expect($use['isError'] ?? false)->toBeFalse()
        ->and($use['content'][0]['text'])->toContain('fake__echo')->toContain('Fake upstream for the gateway tests.')
        ->and($changed)->not->toBeNull()
        ->and($upstream)->toBe($expected);
});

it('calls a stdio tool, and gateway_call reaches the same tool with the same result', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);

    $direct = $session->call('fake__echo', ['text' => 'hello']);
    $through = $session->call('gateway_call', ['server' => 'fake', 'tool' => 'echo', 'arguments' => ['text' => 'hello']]);

    expect($direct)->toBe(['content' => [['type' => 'text', 'text' => 'hello']], 'structuredContent' => ['text' => 'hello'], '_meta' => ['fake/seen' => true]])
        ->and($through)->toBe($direct);
});

it('refuses a tool outside the profile, or of an unknown server, with the profile hint', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $none = $session->call('fake__echo', ['text' => 'x']);
    $session->call('gateway_use', ['profile' => 'personal']);
    $outside = $session->call('other__echo', ['text' => 'x']);
    $unknown = $session->call('gateway_call', ['server' => 'nope', 'tool' => 'echo']);
    $noTool = $session->call('fake__nope');

    expect($none['isError'])->toBeTrue()
        ->and($none['content'][0]['text'])->toContain('gateway_use')
        ->and($outside['isError'])->toBeTrue()
        ->and($outside['content'][0]['text'])->toContain("not in this session's profile (personal: fake)")
        ->and($unknown['isError'])->toBeTrue()
        ->and($noTool['isError'])->toBeTrue()
        ->and($noTool['content'][0]['text'])->toContain('fake has no tool nope');
});

it('refuses a profile outside --allow, and lists only the allowed ones', function (): void {
    $session = new McpSession($this->home, ['--allow=ops']);
    $session->initialize();

    $profiles = $session->text('gateway_profiles');
    $use = $session->call('gateway_use', ['profile' => 'personal']);

    expect($profiles)->toContain('ops')->not->toContain('personal')
        ->and($use['isError'])->toBeTrue()
        ->and($use['content'][0]['text'])->toContain('may not use profile personal');
});

it('starts no upstream before the first call when the tools are cached, then exactly one per session', function (): void {
    $first = new McpSession($this->home);
    $first->initialize();
    $first->call('gateway_use', ['profile' => 'personal']);
    $first->close();
    Gateway::waitFor(fn (): bool => fakeProcesses($this->home) === 0, 5);

    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);
    $before = fakeProcesses($this->home);
    $session->call('fake__echo', ['text' => 'a']);
    $session->call('fake__echo', ['text' => 'b']);

    expect($before)->toBe(0)->and(fakeProcesses($this->home))->toBe(1);
});

it('gives every session its own stdio process and state', function (): void {
    $a = new McpSession($this->home);
    $b = new McpSession($this->home);
    foreach ([$a, $b] as $session) {
        $session->initialize();
        $session->call('gateway_use', ['profile' => 'personal']);
    }

    $a->call('fake__remember', ['value' => 'from a']);
    $b->call('fake__remember', ['value' => 'from b']);

    expect($a->text('fake__recall'))->toBe('from a')
        ->and($b->text('fake__recall'))->toBe('from b')
        ->and($a->text('fake__pid'))->not->toBe($b->text('fake__pid'))
        ->and(fakeProcesses($this->home))->toBe(2);
});

it('ends the worker and its stdio processes within a second when the session closes; the service keeps running', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->call('fake__echo', ['text' => 'x']);
    $workers = fn (): int => count(array_filter(Gateway::client($this->home)->call('session.list')['sessions']));

    $session->close();
    $closed = microtime(true);
    $gone = Gateway::waitFor(fn (): bool => fakeProcesses($this->home) === 0 && $workers() === 0, 3);

    expect($gone)->toBeTrue()
        ->and(microtime(true) - $closed)->toBeLessThan(1.5)
        ->and(Gateway::client($this->home)->call('status')['pid'])->toBeInt();
});

it('does not hold up session B while session A waits on a slow call', function (): void {
    $a = new McpSession($this->home);
    $b = new McpSession($this->home);
    foreach ([$a, $b] as $session) {
        $session->initialize();
        $session->call('gateway_use', ['profile' => 'personal']);
        $session->call('fake__echo', ['text' => 'warm']);
    }

    $a->send(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['name' => 'fake__slow', 'arguments' => ['seconds' => 3]]]);
    usleep(200_000);
    $started = microtime(true);
    $b->call('fake__echo', ['text' => 'quick']);
    $took = microtime(true) - $started;

    expect($took)->toBeLessThan(1.0)
        ->and($a->receive(6)['result']['content'][0]['text'] ?? null)->toBe('slept');
});

it('shows sessions and their calls to the CLI, and logs calls without arguments', function (): void {
    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->call('fake__echo', ['text' => 'a secret note']);

    $sessions = json_decode(Gateway::cli($this->home, ['session:list', '--json'])->getOutput(), true)['sessions'];
    $calls = Gateway::cli($this->home, ['log:tail', 'calls']);
    $log = (string) file_get_contents($this->home.'/log/calls.jsonl');

    expect($sessions)->toHaveCount(1)
        ->and($sessions[0])->toMatchArray(['client' => 'claude-code', 'profile' => 'personal', 'connected' => ['fake']])
        ->and($calls->getOutput())->toContain('fake')->toContain('echo')
        ->and($log)->toContain('"tool":"echo"')->not->toContain('a secret note');
});

it('tells subscribers about sessions, profiles, upstreams and calls', function (): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe');

    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->call('fake__echo', ['text' => 'x']);
    $session->close();

    $events = [];
    while (($event = $watcher->nextEvent(3)) !== null) {
        $events[] = $event['event'];
        if ($event['event'] === 'session.closed') {
            break;
        }
    }

    expect($events)->toContain('session.opened', 'session.profile', 'upstream.connected', 'call', 'session.closed');
});

it('closes a session from the CLI', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $id = Gateway::client($this->home)->call('session.list')['sessions'][0]['id'];

    $close = Gateway::cli($this->home, ['session:close', $id]);

    expect($close->getExitCode())->toBe(0)
        ->and(Gateway::waitFor(fn (): bool => ! $session->isRunning(), 3))->toBeTrue();
});

it('ends at once when it is closed during a call, with its upstream process', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->send(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['name' => 'fake__slow', 'arguments' => ['seconds' => 20]]]);
    $cli = Gateway::client($this->home);
    $working = Gateway::waitFor(fn (): bool => $session->isRunning() && ($cli->call('session.list')['sessions'][0]['running'] ?? null) !== null && fakeProcesses($this->home) === 1, 5);

    $cli->call('session.close', ['session' => $cli->call('session.list')['sessions'][0]['id']]);
    $gone = Gateway::waitFor(fn (): bool => ! $session->isRunning() && $cli->call('session.list')['sessions'] === [] && fakeProcesses($this->home) === 0, 3);

    expect($working)->toBeTrue()->and($gone)->toBeTrue();
});

it('fills the tool cache on request', function (): void {
    $refresh = Gateway::cli($this->home, ['tools', 'fake', '--refresh']);
    $cache = json_decode((string) file_get_contents($this->home.'/cache/tools/fake.json'), true);
    $listed = Gateway::cli($this->home, ['tools', 'fake']);
    $server = Gateway::client($this->home)->call('server.list')['servers'][0];

    expect($refresh->getExitCode())->toBe(0)
        ->and($listed->getOutput())->toContain('tools cached')->toContain('  echo')
        ->and($server['tool_names'])->toContain('echo', 'slow', 'pid')
        ->and($server['tools'])->toBe(count($server['tool_names']))
        ->and($refresh->getOutput())->toContain('echo')
        ->and(array_column($cache['tools'], 'name'))->toContain('echo', 'slow', 'pid')
        ->and(fakeProcesses($this->home))->toBe(0);
});

it('keeps empty JSON objects as objects in tool lists, arguments and results', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);

    $tools = $session->rawRequest('tools/list');
    $args = json_decode($session->rawRequest('tools/call', json_decode('{"name":"fake__args","arguments":{"filter":{},"list":[]}}')), true);
    $nested = $session->rawRequest('tools/call', ['name' => 'fake__nested', 'arguments' => new stdClass]);

    expect($tools)->not->toContain('"properties":[]')->toContain('"name":"fake__notify","description":"Sends notifications first.","inputSchema":{"type":"object","properties":{}}')
        ->and($tools)->toContain('"_meta":{}')
        ->and($args['result']['content'][0]['text'])->toBe('{"filter":{},"list":[]}')
        ->and($nested)->toContain('"structuredContent":{"empty":{},"list":[]},"_meta":{}');
});

it('tells the AI in which group each server is', function (): void {
    Gateway::client($this->home)->call('server.group', ['name' => 'fake', 'group' => 'production']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);

    expect($session->text('gateway_profiles'))->toContain('fake (group production, stdio, connected)')
        ->and($session->text('gateway_status'))->toContain('Groups: production: fake.');

    Gateway::client($this->home)->call('server.group', ['name' => 'fake', 'group' => 'dev']);

    expect($session->text('gateway_profiles'))->toContain('fake (group dev, stdio, connected)')
        ->and($session->text('gateway_status'))->toContain('Groups: dev: fake.');
});
