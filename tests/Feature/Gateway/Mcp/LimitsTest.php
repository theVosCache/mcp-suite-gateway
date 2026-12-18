<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', [...fakeServer($this->home, 'other'), 'tools' => ['except' => ['echo']]]);
    $cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $cli->call('profile.add', ['name' => 'ops', 'servers' => ['other']]);
});

it('keeps an entry with --allow out of other profiles, also through gateway_call', function (): void {
    $session = new McpSession($this->home, ['--allow=personal']);
    $session->initialize();

    $use = $session->call('gateway_use', ['profile' => 'ops']);
    $session->call('gateway_use', ['profile' => 'personal']);
    $call = $session->call('gateway_call', ['server' => 'other', 'tool' => 'pid']);
    $direct = $session->call('other__pid');
    $names = array_column($session->tools(), 'name');

    expect($use['isError'])->toBeTrue()
        ->and($call['isError'])->toBeTrue()
        ->and($call['content'][0]['text'])->toContain("not in this session's profile")
        ->and($direct['isError'])->toBeTrue()
        ->and(array_filter($names, fn (string $name): bool => str_starts_with($name, 'other__')))->toBe([]);
});

it('never lists or runs a tool its server hides with tools.except', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'ops']);

    $names = array_column($session->tools(), 'name');
    $direct = $session->call('other__echo', ['text' => 'x']);
    $through = $session->call('gateway_call', ['server' => 'other', 'tool' => 'echo', 'arguments' => ['text' => 'x']]);

    expect($names)->toContain('other__pid')->not->toContain('other__echo')
        ->and($direct['isError'])->toBeTrue()
        ->and($through['isError'])->toBeTrue()
        ->and($direct['content'][0]['text'])->toContain('other has no tool echo');
});

it('shortens a name that would pass 128 characters in Claude Code, and routes the short name', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal']);

    $long = array_values(array_filter($session->tools(), fn (array $tool): bool => ($tool['description'] ?? '') === 'A tool with a 120-character name.'))[0];
    $answer = $session->call($long['name']);
    $through = $session->call('gateway_call', ['server' => 'fake', 'tool' => FAKE_LONG_TOOL_NAME]);

    expect(strlen('mcp__mcp-gateway__'.$long['name']))->toBeLessThanOrEqual(128)
        ->and($long['name'])->toStartWith('fake__a_tool_whose_name')->toMatch('/_[0-9a-f]{6}$/')
        ->and($answer['content'][0]['text'])->toBe('long name works')
        ->and($through['content'][0]['text'])->toBe('long name works');
});
