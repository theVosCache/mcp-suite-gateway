<?php

declare(strict_types=1);

use App\Gateway\Config\ServerConfig;
use App\Gateway\ConnectionState;
use App\Gateway\Server\Checks;
use App\Gateway\Server\Sessions;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\Timers;

it('stops a check at its deadline and says so', function (): void {
    $timers = new class implements Timers
    {
        public ?Closure $check = null;

        public function after(float $seconds, Closure $callback): Closure
        {
            return fn () => null;
        }

        public function every(float $seconds, Closure $callback): Closure
        {
            $this->check = $callback;

            return function (): void {
                $this->check = null;
            };
        }
    };
    $seen = [];
    $ended = false;
    $checks = new Checks(new Sessions([PHP_BINARY, '-r', 'sleep(60);', '--'], $this->home), 0.2);
    $checks->start(
        ServerConfig::fromArray('silent', ['type' => 'stdio', 'command' => 'x']),
        new Service(app(ServiceDefinition::class), $timers),
        function (ConnectionState $state, ?string $message) use (&$seen): void {
            $seen[] = [$state, $message];
        },
        function () use (&$ended): void {
            $ended = true;
        },
    );
    $until = microtime(true) + 5;
    while ($timers->check instanceof Closure && microtime(true) < $until) {
        ($timers->check)();
        usleep(20_000);
    }

    // The timer is gone: the process has ended and was collected.
    expect($timers->check)->toBeNull()
        ->and($seen)->toBe([[ConnectionState::Checking, null], [ConnectionState::Failed, 'silent did not answer within 0.2 s.']])
        ->and($ended)->toBeFalse();
});
