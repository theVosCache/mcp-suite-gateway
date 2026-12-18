<?php

declare(strict_types=1);

use App\Gateway\Config\ConfigProblem;
use App\Gateway\Config\GatewayConfig;
use App\Gateway\Config\ServerConfig;

function stdioServer(string $name): ServerConfig
{
    return ServerConfig::fromArray($name, ['type' => 'stdio', 'command' => "/bin/{$name}"]);
}

it('reads servers and profiles, and writes them back the same', function (): void {
    $data = [
        'servers' => ['aibus' => ['type' => 'stdio', 'command' => '/bin/aibus'], 'mdvrc' => ['type' => 'stdio', 'command' => '/bin/mdvrc']],
        'profiles' => ['personal' => ['aibus', 'mdvrc']],
    ];
    $config = GatewayConfig::fromArray($data);

    expect(array_keys($config->servers))->toBe(['aibus', 'mdvrc'])
        ->and($config->profiles)->toBe(['personal' => ['aibus', 'mdvrc']])
        ->and($config->toArray())->toBe($data);
});

it('is empty without a file', function (): void {
    $config = GatewayConfig::fromArray([]);

    expect($config->servers)->toBe([])->and($config->profiles)->toBe([]);
});

it('refuses a profile with a server that does not exist', function (): void {
    GatewayConfig::fromArray(['servers' => [], 'profiles' => ['personal' => ['aibus']]]);
})->throws(ConfigProblem::class, "Profile 'personal' names a server that does not exist: aibus.");

it('adds, replaces and removes servers; a removed server leaves its profiles', function (): void {
    $config = (new GatewayConfig)
        ->withServer(stdioServer('aibus'))
        ->withServer(stdioServer('mdvrc'))
        ->withProfile('personal', ['aibus', 'mdvrc']);

    $without = $config->withoutServer('aibus');

    expect($without->servers)->toHaveKeys(['mdvrc'])->not->toHaveKey('aibus')
        ->and($without->profiles)->toBe(['personal' => ['mdvrc']])
        ->and($config->servers)->toHaveKey('aibus');
});

it('refuses a profile name that is not a plain name, or an empty profile', function (string $name, array $servers, string $message): void {
    expect(fn () => (new GatewayConfig)->withServer(stdioServer('aibus'))->withProfile($name, $servers))
        ->toThrow(ConfigProblem::class, $message);
})->with([
    'bad name' => ['My Profile', ['aibus'], "'My Profile' cannot be a profile name"],
    'no servers' => ['personal', [], "Profile 'personal' needs at least one server."],
]);
