<?php

declare(strict_types=1);

use App\Gateway\Config\ServerConfig;
use App\Gateway\Mcp\Upstream\UpstreamFactory;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Protocol;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Laravel\Mcp\Client\Transport\StdioTransport;

/*
 * The gateway extends laravel/mcp's client through protected members. If an update moves them, these tests fail
 * before the gateway breaks quietly.
 */

it('finds the protected methods of Protocol it overrides', function (string $method, array $parameters): void {
    $reflection = new ReflectionMethod(Protocol::class, $method);

    expect($reflection->isProtected())->toBeTrue()
        ->and(array_map(fn (ReflectionParameter $p): string => $p->getName(), $reflection->getParameters()))->toBe($parameters);
})->with([
    'handleServerRequest' => ['handleServerRequest', ['frame']],
    'initialize' => ['initialize', ['protocolVersion', 'pinned']],
    'params' => ['params', ['method', 'protocolVersion']],
]);

it('finds the protected members of the client and the stdio transport it reads', function (): void {
    expect((new ReflectionProperty(Client::class, 'protocol'))->isProtected())->toBeTrue()
        ->and((new ReflectionProperty(Protocol::class, 'transport'))->isProtected())->toBeTrue()
        ->and((new ReflectionProperty(Protocol::class, 'clientInfo'))->isProtected())->toBeTrue()
        ->and((new ReflectionProperty(StdioTransport::class, 'process'))->isProtected())->toBeTrue()
        ->and((new ReflectionProperty(StdioTransport::class, 'buffer'))->isProtected())->toBeTrue()
        ->and((new ReflectionMethod(StdioTransport::class, 'popLine'))->isProtected())->toBeTrue()
        ->and((new ReflectionProperty(HttpTransport::class, 'token'))->isProtected())->toBeTrue()
        ->and((new ReflectionMethod(HttpTransport::class, 'headers'))->isProtected())->toBeTrue()
        ->and(array_map(fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(HttpTransport::class, 'queueSseEvent'))->getParameters()))->toBe(['data']);
});

it('gives HTTP servers 60 seconds by default', function (): void {
    $client = (new UpstreamFactory('test'))->make(ServerConfig::fromArray('h', ['type' => 'http', 'url' => 'https://h.example/mcp']));

    expect($client->transport()->recipe()['timeoutSeconds'])->toBe(60.0);
});

it('gives stdio servers no timeout by default, and the configured one otherwise', function (): void {
    $factory = new UpstreamFactory('test');
    $default = $factory->make(ServerConfig::fromArray('a', ['type' => 'stdio', 'command' => 'x']));
    $timed = $factory->make(ServerConfig::fromArray('b', ['type' => 'stdio', 'command' => 'x', 'timeout' => 5]));

    expect($default->transport()->recipe()['timeoutSeconds'])->toBe(0.0)
        ->and($timed->transport()->recipe()['timeoutSeconds'])->toBe(5.0);
});
