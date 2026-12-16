<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;

beforeEach(fn () => Gateway::serve($this->home));

it('adds a stdio server and lists it', function (): void {
    $add = Gateway::cli($this->home, ['server:add', 'aibus', '--stdio=/usr/local/bin/aibus', '--arg=mcp:start', '--arg=bus', '--env-var=AIBUS_PERSON=matthijs']);
    $list = Gateway::cli($this->home, ['server:list']);
    $json = json_decode(Gateway::cli($this->home, ['server:list', '--json'])->getOutput(), true);

    expect($add->getExitCode())->toBe(0)
        ->and($add->getOutput())->toContain('Added server aibus')
        ->and($list->getOutput())->toContain('aibus')->toContain('/usr/local/bin/aibus mcp:start bus')
        ->and($json['servers'][0])->toMatchArray(['name' => 'aibus', 'args' => ['mcp:start', 'bus']]);
});

it('adds HTTP servers with OAuth or a secret, and updates and removes them', function (): void {
    $oauth = Gateway::cli($this->home, ['server:add', 'conneqt', '--http=https://cc.example/mcp', '--oauth']);
    $bearer = Gateway::cli($this->home, ['server:add', 'traceway', '--http=https://tw.example/mcp', '--bearer=traceway', '--except=write_thing']);
    $update = Gateway::cli($this->home, ['server:update', 'traceway', '--http=https://tw2.example/mcp', '--header=X-Api-Key=traceway']);
    $list = json_decode(Gateway::cli($this->home, ['server:list', '--json'])->getOutput(), true);
    $remove = Gateway::cli($this->home, ['server:remove', 'conneqt']);

    expect($oauth->getExitCode())->toBe(0)
        ->and($bearer->getExitCode())->toBe(0)
        ->and($update->getExitCode())->toBe(0)
        ->and(array_column($list['servers'], 'auth', 'name'))->toBe(['conneqt' => 'oauth', 'traceway' => 'headers'])
        ->and($list['servers'][1]['url'])->toBe('https://tw2.example/mcp')
        ->and($list['servers'][1]['secrets'])->toBe(['traceway'])
        ->and($remove->getExitCode())->toBe(0)
        ->and(file_get_contents($this->home.'/config.yaml'))->toContain('secret:traceway')->not->toContain('conneqt');
});

it('says plainly what is wrong, on stderr, with exit code 1', function (): void {
    $neither = Gateway::cli($this->home, ['server:add', 'aibus']);
    $missing = Gateway::cli($this->home, ['server:remove', 'nope']);

    expect($neither->getExitCode())->toBe(1)
        ->and($neither->getErrorOutput())->toContain('--stdio')
        ->and($missing->getExitCode())->toBe(1)
        ->and($missing->getErrorOutput())->toContain('There is no server named nope.');
});

it('manages profiles', function (): void {
    Gateway::cli($this->home, ['server:add', 'aibus', '--stdio=/bin/aibus']);
    Gateway::cli($this->home, ['server:add', 'mdvrc', '--stdio=/bin/mdvrc']);

    $add = Gateway::cli($this->home, ['profile:add', 'personal', 'aibus']);
    $update = Gateway::cli($this->home, ['profile:update', 'personal', 'aibus', 'mdvrc']);
    $list = Gateway::cli($this->home, ['profile:list']);
    $remove = Gateway::cli($this->home, ['profile:remove', 'personal']);
    $empty = Gateway::cli($this->home, ['profile:list']);

    expect($add->getExitCode())->toBe(0)
        ->and($update->getExitCode())->toBe(0)
        ->and($list->getOutput())->toContain('personal')->toContain('aibus, mdvrc')
        ->and($remove->getExitCode())->toBe(0)
        ->and($empty->getOutput())->toContain('No profiles');
});

it('shows the status, also as JSON', function (): void {
    Gateway::cli($this->home, ['server:add', 'aibus', '--stdio=/bin/aibus']);

    $status = Gateway::cli($this->home, ['status']);
    $json = json_decode(Gateway::cli($this->home, ['status', '--json'])->getOutput(), true);

    expect($status->getExitCode())->toBe(0)
        ->and($status->getOutput())->toContain('mcp-gateway')->toContain('Servers: 1')->toContain('Sessions: 0')
        ->and($json['home'])->toBe($this->home)
        ->and($json['servers'])->toBe([['name' => 'aibus', 'type' => 'stdio', 'auth' => 'none']]);
});
