<?php

declare(strict_types=1);

use App\Gateway\Lifecycle\StopServiceAfterUpdate;
use Tests\Support\GatewayProcesses as Gateway;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;

it('stops the running service after the swap, so launchd (or the next client) starts the new version', function (): void {
    Gateway::serve($this->home);
    $after = app(AfterUpdate::class);

    $after->prepare();
    $after->afterSwap();

    expect($after)->toBeInstanceOf(StopServiceAfterUpdate::class)
        ->and(Gateway::waitFor(fn (): bool => ! file_exists(Gateway::socket($this->home)), 5))->toBeTrue()
        ->and($after->message())->toContain('Stopped the mcp-gateway service');
});

it('does nothing when no service runs', function (): void {
    $after = app(AfterUpdate::class);

    $after->prepare();
    $after->afterSwap();

    expect($after->message())->toBe('')
        ->and(file_exists(Gateway::socket($this->home)))->toBeFalse();
});
