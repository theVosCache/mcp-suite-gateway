<?php

declare(strict_types=1);

use App\Gateway\Config\ConfigProblem;
use App\Gateway\Config\ServerConfig;

it('reads a stdio server', function (): void {
    $server = ServerConfig::fromArray('aibus', ['type' => 'stdio', 'command' => '/usr/local/bin/aibus', 'args' => ['mcp:start', 'bus'], 'env' => ['AIBUS_PERSON' => 'matthijs', 'TOKEN' => 'secret:aibus']]);

    expect($server->type)->toBe('stdio')
        ->and($server->command)->toBe('/usr/local/bin/aibus')
        ->and($server->args)->toBe(['mcp:start', 'bus'])
        ->and($server->env)->toBe(['AIBUS_PERSON' => 'matthijs', 'TOKEN' => 'secret:aibus'])
        ->and($server->authKind())->toBe('none')
        ->and($server->toArray())->toBe(['type' => 'stdio', 'command' => '/usr/local/bin/aibus', 'args' => ['mcp:start', 'bus'], 'env' => ['AIBUS_PERSON' => 'matthijs', 'TOKEN' => 'secret:aibus']]);
});

it('reads HTTP servers with OAuth, a bearer or headers from the token store', function (): void {
    $oauth = ServerConfig::fromArray('crm', ['type' => 'http', 'url' => 'https://cc.example/mcp', 'auth' => 'oauth']);
    $bearer = ServerConfig::fromArray('search', ['type' => 'http', 'url' => 'https://tw.example/mcp', 'auth' => ['bearer' => 'secret:search'], 'tools' => ['except' => ['write_thing']]]);
    $headers = ServerConfig::fromArray('other', ['type' => 'http', 'url' => 'https://o.example/mcp', 'auth' => ['headers' => ['X-Api-Key' => 'secret:other']]]);

    expect($oauth->authKind())->toBe('oauth')
        ->and($oauth->toArray())->toBe(['type' => 'http', 'url' => 'https://cc.example/mcp', 'auth' => 'oauth'])
        ->and($bearer->authKind())->toBe('bearer')
        ->and($bearer->toolsExcept)->toBe(['write_thing'])
        ->and($bearer->toArray()['auth'])->toBe(['bearer' => 'secret:search'])
        ->and($headers->authKind())->toBe('headers');
});

it('refuses a secret value: tokens and headers only name a secret in the token store', function (array $auth): void {
    ServerConfig::fromArray('search', ['type' => 'http', 'url' => 'https://tw.example/mcp', 'auth' => $auth]);
})->with([
    'a bearer token' => [['bearer' => 'tw_live_abc123']],
    'a header value' => [['headers' => ['X-Api-Key' => 'abc123']]],
])->throws(ConfigProblem::class, 'secret:<name>');

it('says plainly what is wrong with a server', function (string $name, array $data, string $message): void {
    expect(fn () => ServerConfig::fromArray($name, $data))->toThrow(ConfigProblem::class, $message);
})->with([
    'no type' => ['aibus', ['command' => 'aibus'], "Server 'aibus' needs a type: stdio or http."],
    'stdio without command' => ['aibus', ['type' => 'stdio'], "Server 'aibus' (stdio) needs a command."],
    'http without url' => ['tw', ['type' => 'http'], "Server 'tw' (http) needs a url."],
    'a url that is not http' => ['tw', ['type' => 'http', 'url' => 'ftp://x'], "Server 'tw' needs an http or https url, not ftp://x."],
    'a bad name' => ['Bad Name', ['type' => 'stdio', 'command' => 'x'], "'Bad Name' cannot be a server name: lowercase letters, digits, - and _"],
    'both only and except' => ['a', ['type' => 'stdio', 'command' => 'x', 'tools' => ['only' => ['a'], 'except' => ['b']]], "Server 'a' has tools.only and tools.except; use one."],
    'an unknown key' => ['a', ['type' => 'stdio', 'command' => 'x', 'comand' => 'y'], "Server 'a' has an unknown setting: comand."],
    'a name with a double underscore' => ['a__b', ['type' => 'stdio', 'command' => 'x'], "'a__b' cannot be a server name"],
]);

it('keeps the group of a server, and writes none when it has none', function (): void {
    $server = ServerConfig::fromArray('a', ['type' => 'stdio', 'command' => 'x', 'group' => ' Dev tools ']);

    expect($server->group)->toBe('Dev tools')
        ->and($server->toArray())->toBe(['type' => 'stdio', 'group' => 'Dev tools', 'command' => 'x'])
        ->and($server->inGroup('')->toArray())->toBe(['type' => 'stdio', 'command' => 'x'])
        ->and(ServerConfig::fromArray('a', ['type' => 'http', 'url' => 'http://a', 'group' => 2027])->group)->toBe('2027');
});

it('refuses a group that is not a short name', function (mixed $group): void {
    ServerConfig::fromArray('a', ['type' => 'stdio', 'command' => 'x', 'group' => $group]);
})->with([[['dev']], [true], ["dev\nprod"], ["dev\e[2J"], [str_repeat('a', 31)], ['-dev']])->throws(ConfigProblem::class, "Server 'a' has a group that is not a short name");
