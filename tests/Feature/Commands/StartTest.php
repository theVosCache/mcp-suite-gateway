<?php

declare(strict_types=1);

use Tests\Support\GatewayProcesses as Gateway;

it('starts the service when it does not run', function (): void {
    $status = Gateway::cli($this->home, ['status', '--json']);

    expect($status->getExitCode())->toBe(0)
        ->and(json_decode($status->getOutput(), true)['pid'])->toBeInt()
        ->and(file_exists(Gateway::socket($this->home)))->toBeTrue();
});

it('starts exactly one service when two clients find none at the same moment', function (): void {
    $first = Gateway::startCli($this->home, ['status', '--json']);
    $second = Gateway::startCli($this->home, ['status', '--json']);
    $first->wait();
    $second->wait();

    $pids = [json_decode($first->getOutput(), true)['pid'] ?? null, json_decode($second->getOutput(), true)['pid'] ?? null];

    expect($pids[0])->toBeInt()
        ->and($pids[1])->toBe($pids[0]);
});

it('leaves the terminal of the command that started the service, so closing it does not stop the service', function (): void {
    $pid = json_decode(Gateway::cli($this->home, ['status', '--json'])->getOutput(), true)['pid'];

    expect(posix_getsid($pid))->toBe($pid)->not->toBe(posix_getsid(posix_getpid()));
});

it('runs the service before setup, under its old name too, as launchd starts it while setup is still running', function (string $name): void {
    $process = Gateway::startCli($this->home, [$name], ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);
    Gateway::waitFor(fn (): bool => file_exists(Gateway::socket($this->home)) || ! $process->isRunning(), 10.0);

    expect(Gateway::client($this->home)->call('status')['pid'])->toBe($process->getPid())
        ->and(Gateway::cli($this->home, ['list'])->getOutput())->toContain('serve:start')->not->toContain('old name');

    $process->signal(SIGTERM);

    expect(Gateway::waitFor(fn (): bool => ! $process->isRunning(), 5.0))->toBeTrue()
        ->and(file_exists(Gateway::socket($this->home)))->toBeFalse();
})->with(['serve:start', 'serve']);

it('stops the service before setup, under its old name too', function (string $name): void {
    $service = Gateway::serve($this->home);

    $stop = Gateway::cli($this->home, [$name], ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);

    expect($stop->getExitCode())->toBe(0)
        ->and($stop->getOutput())->toContain('Stopped the mcp-gateway service.')
        ->and(Gateway::waitFor(fn (): bool => ! $service->isRunning(), 5.0))->toBeTrue();
})->with(['serve:stop', 'stop']);

it('has nothing to stop when no service runs, also before setup, as Homebrew stops it before every upgrade', function (string $name): void {
    $stop = Gateway::cli($this->home, [$name], ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);

    expect($stop->getExitCode())->toBe(0)
        ->and($stop->getOutput())->toContain('is not running')
        ->and(file_exists(Gateway::socket($this->home)))->toBeFalse();
})->with(['serve:stop', 'stop']);
