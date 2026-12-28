<?php

declare(strict_types=1);

use Tests\Support\FakeHttpUpstream;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $this->sessions = fn (): array => $cli->call('session.list')['sessions'];
});

it('asks for a name when a session starts', function (): void {
    $session = new McpSession($this->home);
    $instructions = $session->initialize()['instructions'];
    $use = array_column($session->tools(), null, 'name')['gateway_use']['inputSchema'];

    expect($instructions)->toContain('session_name')->toContain('gateway_name')
        ->and($use['properties'])->toHaveKey('session_name')
        ->and($use['required'])->toBe(['profile']);
});

it('names a session with its profile, and tells subscribers', function (): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe', ['events' => ['session.named']]);
    $session = new McpSession($this->home);
    $session->initialize();

    $answer = $session->text('gateway_use', ['profile' => 'personal', 'session_name' => " Gateway:\nsession cards "]);
    $named = ($this->sessions)()[0];

    expect($named)->toMatchArray(['name' => 'Gateway: session cards', 'profile' => 'personal'])
        ->and($answer)->not->toContain('no name yet')
        ->and($session->text('gateway_status'))->toContain('Name: Gateway: session cards')
        ->and($watcher->nextEvent(3))->toBe(['event' => 'session.named', 'data' => ['session' => $named['id'], 'name' => 'Gateway: session cards']]);
});

it('picks a profile without a name too, and then asks for one', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $answer = $session->text('gateway_use', ['profile' => 'personal']);

    expect($answer)->toContain('Using personal')->toContain('no name yet')->toContain('gateway_name')
        ->and(($this->sessions)()[0])->toMatchArray(['name' => null, 'profile' => 'personal'])
        ->and($session->text('gateway_status'))->toContain('Name: none yet');
});

it('keeps the name when a profile is picked again without one', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal', 'session_name' => 'Orders']);

    $again = $session->text('gateway_use', ['profile' => 'personal']);

    expect(($this->sessions)()[0]['name'])->toBe('Orders')->and($again)->not->toContain('no name yet');
});

it('changes nothing when gateway_use is refused', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $refused = $session->call('gateway_use', ['profile' => 'nope', 'session_name' => 'Orders']);

    expect($refused['isError'])->toBeTrue()->and(($this->sessions)()[0]['name'])->toBeNull();
});

it('renames a session with gateway_name, and refuses an empty name', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $before = $session->text('gateway_name', ['name' => 'Orders']);
    $empty = $session->call('gateway_name', ['name' => " \n"]);
    $kept = ($this->sessions)()[0]['name'];
    $session->call('gateway_name', ['name' => 'Invoices']);

    expect($before)->toContain('Orders')
        ->and($empty['isError'])->toBeTrue()
        ->and($kept)->toBe('Orders')
        ->and(($this->sessions)()[0]['name'])->toBe('Invoices');
});

it('knows the project folder of the client, but not a folder that says nothing', function (?string $project, ?string $workingFolder, ?string $folder): void {
    $session = new McpSession($this->home, [], ['CLAUDE_PROJECT_DIR' => $project ?? false, 'HOME' => $this->home], $workingFolder ?? $this->home);
    $session->initialize();

    expect(($this->sessions)()[0]['folder'])->toBe($folder);
})->with([
    'the project Claude Code gives' => ['/code/shop', null, '/code/shop'],
    'else the working folder' => [null, dirname(__DIR__, 3), dirname(__DIR__, 3)],
    'not the home folder' => [null, null, null],
    'not the root' => ['/', '/', null],
]);

it('opens a session that sends no folder, or something else', function (mixed $folder): void {
    $opened = Gateway::client($this->home, 'session')->call('session.open', ['folder' => $folder]);

    expect($opened['session'])->toStartWith('s-');
})->with([null, 5, 'relative/folder']);

it('writes the name and the folder in no log', function (): void {
    $session = new McpSession($this->home, [], ['CLAUDE_PROJECT_DIR' => '/code/marker-folder']);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal', 'session_name' => 'marker-name']);
    $session->call('gateway_name', ['name' => 'marker-other']);
    $session->call('fake__echo', ['text' => 'x']);
    $session->close();
    $logs = implode('', array_map(fn (string $file): string => (string) file_get_contents($file), (array) glob($this->home.'/log/*')));

    expect($logs)->toContain('"tool":"echo"')->not->toContain('marker-');
});

it('tells a stdio server the name of the session with each call, also a new one', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);
    $unnamed = $session->text('fake__meta');
    $session->call('gateway_name', ['name' => 'Bestellingen België']);
    $named = $session->text('fake__meta');
    $session->call('gateway_name', ['name' => 'Invoices']);
    $renamed = $session->text('gateway_call', ['server' => 'fake', 'tool' => 'meta']);
    $progress = $session->request('tools/call', ['name' => 'fake__meta', 'arguments' => new stdClass, '_meta' => ['progressToken' => 0]])['result']['content'][0]['text'];

    expect($unnamed)->toBe('null')
        ->and($named)->toBe('{"mcp-gateway/session-name":"Bestellingen België"}')
        ->and($renamed)->toBe('{"mcp-gateway/session-name":"Invoices"}')
        ->and($progress)->toBe('{"progressToken":0,"mcp-gateway/session-name":"Invoices"}');
});

it('gives a server on the newest protocol the name and the progress token next to its other _meta', function (): void {
    $cli = Gateway::client($this->home);
    $server = fakeServer($this->home, 'new');
    $cli->call('server.add', [...$server, 'args' => [...$server['args'], '--discover']]);
    $cli->call('profile.add', ['name' => 'new', 'servers' => ['new']]);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'new', 'session_name' => 'Orders']);
    $meta = json_decode($session->request('tools/call', ['name' => 'new__meta', 'arguments' => new stdClass, '_meta' => ['progressToken' => 'p-1']])['result']['content'][0]['text'], true);
    $session->notifications = [];
    $session->request('tools/call', ['name' => 'new__progress', 'arguments' => new stdClass, '_meta' => ['progressToken' => 'p-2']]);

    expect($meta)->toMatchArray(['mcp-gateway/session-name' => 'Orders', 'progressToken' => 'p-1', 'io.modelcontextprotocol/protocolVersion' => '2026-07-28'])
        ->and($meta)->not->toHaveKey('0')
        ->and($session->notification('notifications/progress')['params']['progressToken'])->toBe('p-2');
});

it('cleans in the service what a worker reports, and what a client says of its folder', function (): void {
    $session = new McpSession($this->home, [], ['CLAUDE_PROJECT_DIR' => "/code/a\e[31m\nb"]);
    $session->initialize("cl\e]0;x\x07ient\n");
    $id = ($this->sessions)()[0]['id'];
    $worker = Gateway::client($this->home, 'worker', ['session' => $id]);
    $worker->call('worker.session', ['session' => $id, 'name' => "Or\e[2Jders\n"]);
    $worker->call('call.started', ['session' => $id, 'server' => 'fake', 'tool' => "to\e[2Jol\nx"]);
    $running = ($this->sessions)()[0];
    $worker->call('call.log', ['session' => $id, 'server' => 'fake', 'tool' => "to\e[2Jol\nx", 'ok' => true, 'duration_ms' => 1]);
    $ended = ($this->sessions)()[0];

    expect($running)->toMatchArray(['name' => 'Orders', 'folder' => '/code/a b', 'client' => 'client'])
        ->and($running['running']['tool'])->toBe('tool x')
        ->and($ended['recent_calls'][0]['tool'])->toBe('tool x')
        ->and((string) file_get_contents($this->home.'/log/calls.jsonl'))->toContain('"tool":"tool x"');
});

it('opens a session in a folder that is not valid UTF-8', function (): void {
    $session = new McpSession($this->home, [], ['CLAUDE_PROJECT_DIR' => "/code/caf\xE9"]);
    $session->initialize();

    expect(($this->sessions)()[0]['folder'])->toBe('/code/caf?');
});

it('shows a name with tags as it is on the command line', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_name', ['name' => 'Fix <info> <href=http://x>it</>']);
    $table = Gateway::cli($this->home, ['session:list', '--ansi'])->getOutput();
    $json = Gateway::cli($this->home, ['session:list', '--json', '--ansi'])->getOutput();

    expect($table)->toContain('Fix <info> <href=http://x>it</>')
        ->and(json_decode($json, true)['sessions'][0]['name'])->toBe('Fix <info> <href=http://x>it</>');
});

it('does not tell an HTTP server the name', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web']]);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'web', 'session_name' => 'Orders']);

    expect($session->text('web__meta'))->toBe('null');
});

it('lists the names on the command line', function (): void {
    $session = new McpSession($this->home, [], ['CLAUDE_PROJECT_DIR' => '/code/shop']);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal', 'session_name' => 'Orders']);

    $table = Gateway::cli($this->home, ['session:list'])->getOutput();
    $json = json_decode(Gateway::cli($this->home, ['session:list', '--json'])->getOutput(), true)['sessions'][0];

    expect($table)->toContain('Orders')->toContain('shop')
        ->and($json)->toMatchArray(['name' => 'Orders', 'folder' => '/code/shop']);
});
