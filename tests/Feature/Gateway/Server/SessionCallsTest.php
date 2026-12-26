<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $this->cli = Gateway::client($this->home);
    $this->cli->call('server.add', fakeServer($this->home));
    $this->cli->call('server.add', ['name' => 'gone', 'type' => 'stdio', 'command' => '/nonexistent/server']);
    $this->cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake', 'gone']]);
    $this->open = function (): McpSession {
        $session = new McpSession($this->home);
        $session->initialize();
        $session->call('gateway_use', ['profile' => 'personal']);

        return $session;
    };
    $this->sessions = fn (): array => $this->cli->call('session.list')['sessions'];
});

/** Sends a call without waiting for its answer. */
function sendCall(McpSession $session, string $tool, array $arguments = []): void
{
    $session->send(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]);
    for ($look = 0; $look < 10; $look++) {
        $session->isRunning(); // Symfony writes the input only while it looks at the process
        usleep(5_000);
    }
}

it('shows the call that runs now, and then as the last one', function (): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe', ['events' => ['call.started']]);
    $session = ($this->open)();
    $before = ($this->sessions)()[0];

    sendCall($session, 'fake__slow', ['seconds' => 1]);
    $event = $watcher->nextEvent(5);
    $during = ($this->sessions)()[0];
    Gateway::waitFor(fn (): bool => ($this->sessions)()[0]['running'] === null, 5);
    $after = ($this->sessions)()[0];

    expect($before)->toMatchArray(['running' => null, 'calls' => 0, 'errors' => 0, 'recent_calls' => []])
        ->and($event)->toBe(['event' => 'call.started', 'data' => ['session' => $before['id'], 'server' => 'fake', 'tool' => 'slow']])
        ->and($during['running'])->toMatchArray(['server' => 'fake', 'tool' => 'slow'])
        ->and(strtotime($during['running']['at']))->toBeGreaterThan(time() - 10)
        ->and($during['calls'])->toBe(0)
        ->and($after)->toMatchArray(['running' => null, 'calls' => 1, 'errors' => 0])
        ->and($after['recent_calls'][0])->toMatchArray(['server' => 'fake', 'tool' => 'slow', 'ok' => true])
        ->and(array_keys($after['recent_calls'][0]))->toBe(['at', 'server', 'tool', 'ok', 'duration_ms']);
});

it('leaves nothing running after an upstream that stops halfway or does not answer in time', function (string $tool, array $arguments): void {
    $this->cli->call('server.update', [...fakeServer($this->home), 'timeout' => 1.0]);
    $session = ($this->open)();

    $session->call($tool, $arguments);

    expect(($this->sessions)()[0])->toMatchArray(['running' => null, 'calls' => 1, 'errors' => 1])
        ->and(($this->sessions)()[0]['recent_calls'][0]['ok'])->toBeFalse();
})->with([
    'stops' => ['fake__die', []],
    'too late' => ['fake__slow', ['seconds' => 3]],
]);

it('does not count a call that never goes to an upstream', function (string $tool): void {
    $session = ($this->open)();

    $refused = $session->call($tool);

    expect($refused['isError'])->toBeTrue()
        ->and(($this->sessions)()[0])->toMatchArray(['running' => null, 'calls' => 0, 'recent_calls' => []]);
})->with(['another profile' => 'other__echo', 'no such tool' => 'fake__nope', 'a server that is not there' => 'gone__x']);

it('counts every call and keeps the last twenty, newest first', function (): void {
    $session = ($this->open)();
    foreach (range(1, 21) as $ignored) {
        $session->call('fake__echo', ['text' => 'x']);
    }
    $session->call('fake__pid');
    $shown = ($this->sessions)()[0];

    expect($shown['calls'])->toBe(22)
        ->and($shown['recent_calls'])->toHaveCount(20)
        ->and($shown['recent_calls'][0]['tool'])->toBe('pid')
        ->and($shown['recent_calls'][19]['tool'])->toBe('echo');
});

it('keeps sessions apart, and never shows arguments or results', function (): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe');
    $a = ($this->open)();
    $b = ($this->open)();

    sendCall($a, 'fake__slow', ['seconds' => 1, 'note' => 'marker-text']);
    $b->call('fake__echo', ['text' => 'marker-text']);
    Gateway::waitFor(fn (): bool => ($this->sessions)()[0]['running'] !== null, 3);
    $during = ($this->sessions)();
    Gateway::waitFor(fn (): bool => ($this->sessions)()[0]['running'] === null, 5);
    $events = [];
    while (($event = $watcher->nextEvent(0.2)) !== null) {
        $events[] = $event;
    }

    expect($during[0]['running']['tool'])->toBe('slow')
        ->and($during[0]['calls'])->toBe(0)
        ->and($during[1])->toMatchArray(['running' => null, 'calls' => 1])
        ->and(json_encode([$during, ($this->sessions)(), $events]))->toContain('call.started')->not->toContain('marker-text');
});
