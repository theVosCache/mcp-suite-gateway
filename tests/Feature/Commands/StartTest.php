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
