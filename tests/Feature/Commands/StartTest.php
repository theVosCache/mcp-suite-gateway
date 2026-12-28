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

it('still runs the service under its old name, for the launchd agent of an older version', function (): void {
    $process = Gateway::startCli($this->home, ['serve'], ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);
    Gateway::waitFor(fn (): bool => file_exists(Gateway::socket($this->home)) || ! $process->isRunning(), 10.0);

    expect(Gateway::client($this->home)->call('status')['pid'])->toBe($process->getPid())
        ->and(Gateway::cli($this->home, ['list'])->getOutput())->toContain('serve:start')->not->toContain('old name');

    $process->signal(SIGTERM);

    expect(Gateway::waitFor(fn (): bool => ! $process->isRunning(), 5.0))->toBeTrue()
        ->and(file_exists(Gateway::socket($this->home)))->toBeFalse();
});
