<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Runs the real mcp-gateway binary in a temporary home, as a user would.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function gateway(array $arguments, string $home, array $environment = []): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/mcp-gateway', ...$arguments], null, [
        'MCP_GATEWAY_HOME' => $home,
        ...$environment,
    ]);
    $process->run();

    return $process;
}

it('says its name and version', function (): void {
    $process = gateway(['--version'], $this->home);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('mcp-gateway');
});

it('refuses commands until setup ran, and runs them after', function (): void {
    $before = gateway(['app:rename', '--help'], $this->home, ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);
    $after = gateway(['app:rename', '--help'], $this->home, ['MCP_GATEWAY_SETUP_EXECUTED' => 'true']);

    expect($before->getExitCode())->toBe(1)
        ->and($before->getOutput())->toBe('')
        ->and($before->getErrorOutput())->toContain('mcp-gateway setup')
        ->and($after->getExitCode())->toBe(0);
});

it('allows setup, list and build before setup', function (): void {
    $list = gateway(['list'], $this->home, ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);

    expect($list->getExitCode())->toBe(0)
        ->and($list->getOutput())->toContain('setup')
        ->and($list->getOutput())->toContain('build')
        ->and($list->getOutput())->toContain('self-update');
});

it('runs the service before setup, as launchd starts it while setup is still running', function (): void {
    $stop = gateway(['serve:stop'], $this->home, ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);
    $status = gateway(['status'], $this->home, ['MCP_GATEWAY_SETUP_EXECUTED' => 'false']);

    expect($stop->getExitCode())->toBe(0)
        ->and($stop->getErrorOutput())->not->toContain('not set up')
        ->and($status->getExitCode())->toBe(1)
        ->and($status->getErrorOutput())->toContain('not set up');
});
