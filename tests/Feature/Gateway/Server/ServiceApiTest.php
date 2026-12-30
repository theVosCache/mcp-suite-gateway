<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Tests\Support\GatewayProcesses as Gateway;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function errorOf(callable $call): array
{
    try {
        $call();
    } catch (ServiceError $error) {
        return $error->toArray();
    }

    return [];
}

$aibus = ['name' => 'aibus', 'type' => 'stdio', 'command' => '/usr/local/bin/aibus', 'args' => ['mcp:start', 'bus']];

beforeEach(fn () => Gateway::serve($this->home));

it('wants hello first, with its API version and a known client kind', function (): void {
    [$before] = Gateway::raw($this->home, [['id' => 1, 'method' => 'status']]);
    [$api] = Gateway::raw($this->home, [['id' => 1, 'method' => 'hello', 'params' => ['api' => 2, 'client' => 'cli']]]);
    [$kind] = Gateway::raw($this->home, [['id' => 1, 'method' => 'hello', 'params' => ['api' => 1, 'client' => 'robot']]]);

    expect($before['error']['code'])->toBe('invalid')
        ->and($api['error']['message'])->toContain('API version 1')
        ->and($kind['error']['message'])->toContain("Unknown client kind 'robot'");
});

it('says who it is in hello', function (): void {
    $hello = Gateway::client($this->home)->hello();

    expect($hello['api'])->toBe(1)
        ->and($hello['service']['pid'])->toBeInt();
});

it('keeps the socket and the home private', function (): void {
    clearstatcache();

    expect(fileperms(Gateway::socket($this->home)) & 0077)->toBe(0)
        ->and(fileperms($this->home) & 0077)->toBe(0)
        ->and(fileperms($this->home.'/run') & 0077)->toBe(0);
});

it('adds, lists, updates and removes servers in config.yaml', function () use ($aibus): void {
    $cli = Gateway::client($this->home);

    $added = $cli->call('server.add', $aibus);
    $list = $cli->call('server.list');
    $cli->call('server.update', [...$aibus, 'args' => ['mcp:start']]);
    $yaml = Yaml::parseFile($this->home.'/config.yaml');
    $removed = $cli->call('server.remove', ['name' => 'aibus']);

    expect($added['server'])->toMatchArray(['name' => 'aibus', 'type' => 'stdio', 'command' => '/usr/local/bin/aibus', 'auth' => 'none'])
        ->and($list['servers'])->toHaveCount(1)
        ->and($list['servers'][0]['name'])->toBe('aibus')
        ->and($yaml['servers']['aibus']['args'])->toBe(['mcp:start'])
        ->and($removed['servers'])->toBe([]);
});

it('refuses a server that exists already, or one that does not', function () use ($aibus): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', $aibus);

    expect(errorOf(fn () => $cli->call('server.add', $aibus)))->toMatchArray(['code' => 'invalid'])
        ->and(errorOf(fn () => $cli->call('server.update', [...$aibus, 'name' => 'nope'])))->toMatchArray(['code' => 'not_found'])
        ->and(errorOf(fn () => $cli->call('server.remove', ['name' => 'nope'])))->toMatchArray(['code' => 'not_found']);
});

it('renames a server in place; its profiles and cached tools follow', function () use ($aibus): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', $aibus);
    $cli->call('profile.add', ['name' => 'both', 'servers' => ['fake', 'aibus']]);
    $cli->call('tools.refresh', ['server' => 'fake']);

    $renamed = $cli->call('server.update', [...fakeServer($this->home), 'new_name' => 'fake-dev']);
    $servers = $cli->call('server.list')['servers'];
    $yaml = Yaml::parseFile($this->home.'/config.yaml');

    expect($renamed['server']['name'])->toBe('fake-dev')
        ->and(array_column($servers, 'name'))->toBe(['fake-dev', 'aibus'])
        ->and($servers[0]['tool_names'])->toContain('echo')
        ->and($yaml['profiles']['both'])->toBe(['fake-dev', 'aibus'])
        ->and(errorOf(fn () => $cli->call('server.update', [...$aibus, 'new_name' => 'fake-dev'])))->toMatchArray(['code' => 'invalid'])
        ->and(errorOf(fn () => $cli->call('server.update', [...$aibus, 'new_name' => 'Bad Name'])))->toMatchArray(['code' => 'invalid'])
        ->and(errorOf(fn () => $cli->call('server.update', [...$aibus, 'name' => 'nope', 'new_name' => 'x'])))->toMatchArray(['code' => 'not_found'])
        ->and(array_column($cli->call('server.list')['servers'], 'name'))->toBe(['fake-dev', 'aibus']);
});

it('never takes a secret value into config.yaml', function (): void {
    $cli = Gateway::client($this->home);

    $error = errorOf(fn () => $cli->call('server.add', ['name' => 'tw', 'type' => 'http', 'url' => 'https://tw.example/mcp', 'auth' => ['bearer' => 'tw_live_abc123']]));

    expect($error['code'])->toBe('invalid')
        ->and($error['message'])->toContain('secret:<name>')
        ->and($error['message'])->not->toContain('tw_live_abc123')
        ->and(file_exists($this->home.'/config.yaml'))->toBeFalse();
});

it('manages profiles of existing servers', function () use ($aibus): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', $aibus);

    $added = $cli->call('profile.add', ['name' => 'personal', 'servers' => ['aibus']]);
    $unknown = errorOf(fn () => $cli->call('profile.add', ['name' => 'ops', 'servers' => ['crm']]));
    $twice = errorOf(fn () => $cli->call('profile.add', ['name' => 'personal', 'servers' => ['aibus']]));
    $list = $cli->call('profile.list');
    $removed = $cli->call('profile.remove', ['name' => 'personal']);

    expect($added['profiles'])->toBe([['name' => 'personal', 'servers' => ['aibus']]])
        ->and($unknown['message'])->toContain('crm')
        ->and($twice['code'])->toBe('invalid')
        ->and($list['profiles'])->toBe([['name' => 'personal', 'servers' => ['aibus']]])
        ->and($removed['profiles'])->toBe([]);
});

it('lets a worker read the config but not change it', function () use ($aibus): void {
    $worker = Gateway::client($this->home, 'worker', ['session' => 's-1']);

    expect($worker->call('server.list')['servers'])->toBe([])
        ->and(errorOf(fn () => $worker->call('server.add', $aibus))['code'])->toBe('refused');
});

it('tells subscribers when the config changed, from another client or by hand', function () use ($aibus): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe', ['events' => ['config.changed']]);

    Gateway::client($this->home)->call('server.add', $aibus);
    $fromClient = $watcher->nextEvent(5);

    file_put_contents($this->home.'/config.yaml', "servers:\n  mdvrc:\n    type: stdio\n    command: /bin/mdvrc\n");
    touch($this->home.'/config.yaml', time() + 2);
    $byHand = $watcher->nextEvent(5);

    expect($fromClient)->toBe(['event' => 'config.changed', 'data' => ['by' => 'test']])
        ->and($byHand)->toBe(['event' => 'config.changed', 'data' => ['by' => 'hand']]);
});

it('picks up a hand edit, and keeps the last good config when one is broken', function () use ($aibus): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', $aibus);

    file_put_contents($this->home.'/config.yaml', "servers:\n  aibus:\n    type: stdio\n    command: /bin/aibus2\n");
    touch($this->home.'/config.yaml', time() + 2);
    $edited = $cli->call('server.list')['servers'][0]['command'];

    file_put_contents($this->home.'/config.yaml', "servers:\n  aibus:\n    type: nope\n");
    touch($this->home.'/config.yaml', time() + 4);
    $status = $cli->call('status');
    $kept = $cli->call('server.list')['servers'][0]['command'];

    expect($edited)->toBe('/bin/aibus2')
        ->and($status['config']['problem'])->toContain("Server 'aibus' needs a type")
        ->and($kept)->toBe('/bin/aibus2');
});

it('shows its state in status', function () use ($aibus): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', $aibus);

    $status = $cli->call('status');

    expect($status)->toHaveKeys(['version', 'pid', 'started_at', 'home', 'config', 'servers', 'sessions', 'logins_needed'])
        ->and($status['home'])->toBe($this->home)
        ->and($status['config'])->toBe(['path' => $this->home.'/config.yaml', 'problem' => null])
        ->and($status['servers'])->toBe([['name' => 'aibus', 'type' => 'stdio', 'auth' => 'none']])
        ->and($status['sessions'])->toBe(0)
        ->and($status['logins_needed'])->toBe([]);
});

it('stops on service.stop and removes its socket', function (): void {
    Gateway::client($this->home)->call('service.stop');

    expect(Gateway::waitFor(fn (): bool => ! file_exists(Gateway::socket($this->home)), 5))->toBeTrue();
});

it('writes a log without secrets', function (): void {
    Gateway::client($this->home)->call('service.stop');
    Gateway::waitFor(fn (): bool => ! file_exists(Gateway::socket($this->home)), 5);

    $log = (string) file_get_contents($this->home.'/log/gateway.log');

    expect($log)->toContain('service started')->toContain('service stopped');
});

it('changes only what is given of the settings to keep', function (): void {
    $cli = Gateway::client($this->home);
    $crm = ['name' => 'crm', 'type' => 'http', 'url' => 'https://crm.example/mcp', 'auth' => ['oauth' => ['client_id' => 'abc', 'scopes' => 'x y']], 'timeout' => 9, 'tools' => ['only' => ['a']], 'group' => 'dev'];
    $cli->call('server.add', $crm);
    $server = fn (string $name = 'crm'): array => Yaml::parseFile($this->home.'/config.yaml')['servers'][$name];

    $listed = $cli->call('server.list')['servers'][0];
    $cli->call('server.update', ['name' => 'crm', 'type' => 'http', 'url' => 'https://new.example/mcp', 'group' => 'production', 'keep' => ['auth', 'timeout', 'group', 'env']]);
    $kept = $server();
    $cli->call('server.update', ['name' => 'crm', 'new_name' => 'shop', 'type' => 'http', 'url' => 'https://new.example/mcp', 'keep' => ['auth']]);

    expect($listed)->toMatchArray(['group' => 'dev', 'filter' => ['only' => ['a']]])
        ->and($kept)->toEqual(['type' => 'http', 'group' => 'production', 'url' => 'https://new.example/mcp', 'auth' => ['oauth' => ['client_id' => 'abc', 'scopes' => 'x y']], 'timeout' => 9])
        ->and($server('shop'))->toEqual(['type' => 'http', 'url' => 'https://new.example/mcp', 'auth' => ['oauth' => ['client_id' => 'abc', 'scopes' => 'x y']]])
        ->and(fn () => $cli->call('server.update', ['name' => 'shop', 'type' => 'http', 'url' => 'https://new.example/mcp', 'keep' => ['nope']]))->toThrow(ServiceError::class, "'keep' is a list of settings");
});
