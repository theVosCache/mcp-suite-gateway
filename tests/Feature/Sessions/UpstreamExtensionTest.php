<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', [...fakeServer($this->home, 'quick'), 'timeout' => 1]);
    $cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake', 'quick']]);
});

function usingPersonal(string $home, array $capabilities = []): McpSession
{
    $session = new McpSession($home);
    $session->initialize('claude-code', $capabilities);
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->notification('notifications/tools/list_changed');

    return $session;
}

it('passes an upstream list_changed on, and the new tool shows in the next tools/list', function (): void {
    $session = usingPersonal($this->home);

    $session->call('fake__notify');
    $changed = $session->notification('notifications/tools/list_changed', 5);
    $names = array_column($session->tools(), 'name');

    expect($changed)->not->toBeNull()
        ->and($names)->toContain('fake__extra');
});

it('tells the other sessions using that server too', function (): void {
    $a = usingPersonal($this->home);
    $b = usingPersonal($this->home);

    $a->call('fake__notify');
    $changed = $b->notification('notifications/tools/list_changed', 5);

    expect($changed)->not->toBeNull()
        ->and(array_column($b->tools(), 'name'))->toContain('fake__extra');
});

it('passes on a notification that comes while nothing is called, within a second', function (): void {
    $session = usingPersonal($this->home);

    $session->call('fake__later', ['seconds' => 2]);
    $sent = microtime(true) + 2;
    $changed = $session->notification('notifications/tools/list_changed', 6);

    expect($changed)->not->toBeNull()
        ->and(microtime(true) - $sent)->toBeLessThan(1.0);
});

it('passes upstream log messages to a session that asked for logging, and to the gateway log', function (): void {
    $session = usingPersonal($this->home);
    $session->request('logging/setLevel', ['level' => 'info']);

    $session->call('fake__notify');
    $message = $session->notification('notifications/message', 5);

    expect($message['params'])->toMatchArray(['level' => 'info', 'logger' => 'fake', 'data' => 'hello from upstream'])
        ->and(Gateway::waitFor(fn (): bool => str_contains((string) @file_get_contents($this->home.'/log/gateway.log'), 'fake (info): hello from upstream'), 3))->toBeTrue();
});

it('passes progress of a running call on to the session', function (): void {
    $session = usingPersonal($this->home);

    $answer = $session->request('tools/call', ['name' => 'fake__progress', 'arguments' => new stdClass, '_meta' => ['progressToken' => 'p-1']]);
    $progress = array_values(array_filter($session->notifications, fn (array $m): bool => ($m['method'] ?? null) === 'notifications/progress'));

    expect($answer['result']['content'][0]['text'])->toBe('progressed')
        ->and(array_column(array_column($progress, 'params'), 'progress'))->toBe([1, 2])
        ->and($progress[0]['params']['progressToken'])->toBe('p-1');
});

it('says when an upstream died, starts it again on the next call and says it lost its state', function (): void {
    $watcher = Gateway::client($this->home, 'cli');
    $watcher->call('subscribe', ['events' => ['upstream.restarted']]);
    $session = usingPersonal($this->home);
    $before = $session->text('fake__pid');

    $died = $session->call('fake__die');
    $next = $session->call('fake__pid');
    $after = $session->call('fake__pid');

    expect($died['isError'])->toBeTrue()
        ->and($died['content'][0]['text'])->toContain('fake stopped')
        ->and($next['content'][0]['text'])->toContain('fake was restarted')
        ->and($next['content'][1]['text'])->not->toBe($before)
        ->and($after['content'])->toHaveCount(1)
        ->and($watcher->nextEvent(5))->toMatchArray(['event' => 'upstream.restarted', 'data' => ['session' => $watcher->call('session.list')['sessions'][0]['id'], 'server' => 'fake']]);
});

it('ends only that call when an upstream times out', function (): void {
    $session = usingPersonal($this->home);

    $slow = $session->call('quick__slow', ['seconds' => 3]);
    $next = $session->call('quick__echo', ['text' => 'again']);

    expect($slow['isError'])->toBeTrue()
        ->and($slow['content'][0]['text'])->toContain('did not answer within 1 s')
        ->and($next['content'][array_key_last($next['content'])]['text'])->toBe('again');
});

it('forwards an elicitation to a client that can answer it, and the answer back', function (): void {
    $session = usingPersonal($this->home, ['elicitation' => new stdClass]);

    $session->send(['jsonrpc' => '2.0', 'id' => 77, 'method' => 'tools/call', 'params' => ['name' => 'fake__elicit', 'arguments' => new stdClass]]);
    $request = $session->receive(5);
    $session->send(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['action' => 'accept', 'content' => ['sure' => true]]]);
    $answer = $session->receive(5);
    $after = $session->text('fake__echo', ['text' => 'still there']);

    expect($request)->toMatchArray(['method' => 'elicitation/create'])
        ->and($request['params']['message'])->toBe('Sure?')
        ->and($request['params']['requestedSchema'])->toBe(['type' => 'object', 'properties' => []])
        ->and($answer['id'])->toBe(77)
        ->and($answer['result']['content'][0]['text'])->toContain('"action":"accept"')->toContain('"sure":true')
        ->and($after)->toBe('still there');
});

it('refuses an elicitation clearly when the client cannot answer one, and keeps working', function (): void {
    $session = usingPersonal($this->home);

    $answer = $session->call('fake__elicit');
    $after = $session->text('fake__echo', ['text' => 'still there']);

    expect($answer['content'][0]['text'])->toContain('client answered')->toContain('cannot answer elicitation')
        ->and($after)->toBe('still there');
});

it('forwards a sampling request to a client that can answer it', function (): void {
    $session = usingPersonal($this->home, ['sampling' => new stdClass]);

    $session->send(['jsonrpc' => '2.0', 'id' => 78, 'method' => 'tools/call', 'params' => ['name' => 'fake__sample', 'arguments' => new stdClass]]);
    $request = $session->receive(5);
    $session->send(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['role' => 'assistant', 'content' => ['type' => 'text', 'text' => 'Hello'], 'model' => 'test']]);
    $answer = $session->receive(5);

    expect($request['method'])->toBe('sampling/createMessage')
        ->and($answer['result']['content'][0]['text'])->toContain('Hello');
});
