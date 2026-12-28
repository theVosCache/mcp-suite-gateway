<?php

declare(strict_types=1);

use Tests\Support\FakeLaunchctl;
use TheVosCache\McpSuite\Service\Launchd\Launchctl;

it('saves the settings and installs the launchd agent that keeps the service running', function (): void {
    $launchctl = new FakeLaunchctl;
    $this->app->instance(Launchctl::class, $launchctl);
    $this->app->instance('mcp-suite-service.agents_folder', $this->home.'/LaunchAgents');

    $this->artisan('setup', ['--timezone' => 'Europe/Amsterdam', '--no-interaction' => true])->assertExitCode(0);

    $plist = (string) file_get_contents($this->home.'/LaunchAgents/nl.thevoscache.mcp-gateway.plist');

    expect(file_get_contents($this->home.'/.env'))->toContain('MCP_GATEWAY_TIMEZONE=Europe/Amsterdam')->toContain('MCP_GATEWAY_SETUP_EXECUTED=true')
        ->and($plist)->toContain('<string>serve:start</string>')->toContain('<key>KeepAlive</key>')->toContain($this->home)
        ->and($launchctl->calls)->toContain(['bootstrap', 'gui/501', $this->home.'/LaunchAgents/nl.thevoscache.mcp-gateway.plist']);
})->skip(PHP_OS_FAMILY !== 'Darwin', 'launchd is macOS only');

it('refuses a time zone that does not exist', function (): void {
    $this->artisan('setup', ['--timezone' => 'Mars/Olympus', '--no-interaction' => true])->assertExitCode(1);
});
