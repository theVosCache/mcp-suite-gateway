<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;
use TheVosCache\McpSuite\Service\Server\ServiceError;

beforeEach(function (): void {
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'tw', 'type' => 'http', 'url' => 'https://tw.example/mcp', 'auth' => ['bearer' => 'secret:traceway']]);
    $cli->call('server.add', ['name' => 'hd', 'type' => 'http', 'url' => 'https://hd.example/mcp', 'auth' => ['headers' => ['X-Api-Key' => 'secret:hd-key']]]);
    $cli->call('server.add', ['name' => 'st', 'type' => 'stdio', 'command' => '/bin/st', 'env' => ['TOKEN' => 'secret:st-token', 'PLAIN' => 'yes']]);
});

it('sets, lists and forgets secrets, and never answers with a value', function (): void {
    $cli = Gateway::client($this->home);

    $set = $cli->call('secret.set', ['name' => 'traceway', 'value' => 'tw_live_abc123']);
    $list = $cli->call('secret.list');
    $forget = $cli->call('secret.forget', ['name' => 'traceway']);

    expect(json_encode([$set, $list, $forget]))->not->toContain('tw_live')
        ->and($list['secrets'][0])->toMatchArray(['name' => 'traceway', 'last4' => '…c123', 'readable' => true])
        ->and($cli->call('secret.list')['secrets'])->toBe([]);
});

it('gives a worker the secrets of a server, and nobody else', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('secret.set', ['name' => 'traceway', 'value' => 'tw_live_abc123']);
    $cli->call('secret.set', ['name' => 'hd-key', 'value' => 'hd_value']);
    $cli->call('secret.set', ['name' => 'st-token', 'value' => 'st_value']);
    $worker = Gateway::client($this->home, 'worker', ['session' => 's-1']);

    expect($worker->call('token.get', ['server' => 'tw']))->toMatchArray(['token' => 'tw_live_abc123', 'headers' => [], 'env' => []])
        ->and($worker->call('token.get', ['server' => 'hd'])['headers'])->toBe(['X-Api-Key' => 'hd_value'])
        ->and($worker->call('token.get', ['server' => 'st'])['env'])->toBe(['TOKEN' => 'st_value'])
        ->and(fn () => $cli->call('token.get', ['server' => 'tw']))->toThrow(ServiceError::class, 'may not call token.get')
        ->and(fn () => Gateway::client($this->home, 'web')->call('secret.set', ['name' => 'x', 'value' => 'y']))->toThrow(ServiceError::class, 'may not call secret.set')
        ->and(fn () => $worker->call('secret.list'))->toThrow(ServiceError::class);
});

it('says plainly which secret is missing', function (): void {
    $worker = Gateway::client($this->home, 'worker', ['session' => 's-1']);

    expect(fn () => $worker->call('token.get', ['server' => 'tw']))->toThrow(ServiceError::class, 'The secret traceway is not set: run `mcp-gateway secret:set traceway`.');
});

it('sets a secret from the CLI with hidden input, or from stdin', function (): void {
    $set = Gateway::cli($this->home, ['secret:set', 'traceway', '--stdin'], [], "tw_live_abc123\n");
    $list = Gateway::cli($this->home, ['secret:list']);
    $forget = Gateway::cli($this->home, ['secret:forget', 'traceway']);

    expect($set->getExitCode())->toBe(0)
        ->and($set->getOutput().$set->getErrorOutput())->not->toContain('tw_live')
        ->and($list->getOutput())->toContain('traceway')->toContain('…c123')->not->toContain('tw_live')
        ->and($forget->getExitCode())->toBe(0);
});
