<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Tool;

it('is the mcp-gateway tool, with its settings under MCP_GATEWAY_', function (): void {
    $tool = app(Tool::class);

    expect($tool->name)->toBe('mcp-gateway')
        ->and($tool->env('HOME'))->toBe('MCP_GATEWAY_HOME')
        ->and($tool->repository)->toBe('theVosCache/mcp-suite-gateway')
        ->and($tool->asset)->toBe('mcp-gateway');
});

it('runs every test in a temporary home and leaves the real one alone', function (): void {
    $real = getenv('HOME').'/.mcp-gateway';
    $realExisted = file_exists($real);
    $realModified = $realExisted ? filemtime($real) : null;

    $home = app(HomeFolder::class);
    $home->ensure();
    file_put_contents($home->in('probe.txt'), 'x');

    clearstatcache();
    expect($home->path)->toBe($this->home)
        ->and(str_starts_with($home->path, (string) getenv('HOME')))->toBeFalse()
        ->and(is_file($home->in('probe.txt')))->toBeTrue()
        ->and(file_exists($real))->toBe($realExisted)
        ->and($realExisted ? filemtime($real) : null)->toBe($realModified);
});

it('refuses HTTP requests that no test faked', function (): void {
    expect(fn () => Http::get('https://example.com'))->toThrow(RuntimeException::class);
});
