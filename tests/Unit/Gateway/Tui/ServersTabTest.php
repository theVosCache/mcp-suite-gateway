<?php

declare(strict_types=1);

use App\Gateway\Tui\Backend;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\Tabs\ServersTab;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * Runs the tab as TerminalRunner does: it is built only after a redraw, and only while it is on screen.
 *
 * @param  array<string, mixed>|null  $connection
 * @return array{checks: int, redraws: int}
 */
function runServersTab(?array $connection, bool $onScreen, bool $supported = true): array
{
    $backend = new class($connection, $supported) implements Backend
    {
        public int $checks = 0;

        /** @param  array<string, mixed>|null  $connection */
        public function __construct(private ?array $connection, private readonly bool $supported) {}

        public function call(string $method, array $params = []): array
        {
            if ($method === 'server.check') {
                $this->checks++;
                throw_unless($this->supported, RuntimeException::class, 'no such method');
                $this->connection = ['state' => 'checking', 'message' => null, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
            }

            return $method === 'server.list'
                ? ['servers' => [['name' => 'a', 'type' => 'http', 'url' => 'http://a', 'auth' => 'none', 'tools' => null, 'connection' => $this->connection]]]
                : [];
        }

        public function events(): array
        {
            return [];
        }

        public function openBrowser(string $link): void {}
    };
    $tab = new ServersTab(new GatewayData($backend, new StatusMessage));
    $redraws = 0;
    for ($tick = 0; $tick < 100; $tick++) {
        if ($tab->tick() === TickResult::Redraw) {
            $redraws++;
            if ($onScreen) {
                $tab->build();
            }
        }
    }

    return ['checks' => $backend->checks, 'redraws' => $redraws];
}

function failedAgo(int $seconds): array
{
    return ['state' => 'failed', 'message' => 'gone', 'at' => gmdate('Y-m-d\TH:i:s\Z', time() - $seconds)];
}

it('tries a server that was not there again after a minute, also when nothing else happens', function (): void {
    expect(runServersTab(failedAgo(61), true)['checks'])->toBe(1)
        ->and(runServersTab(failedAgo(20), true)['checks'])->toBe(0);
});

it('checks nothing while another tab is on screen', function (): void {
    expect(runServersTab(failedAgo(61), false)['checks'])->toBe(0)
        ->and(runServersTab(null, false)['checks'])->toBe(0);
});

it('does not keep asking an older service that has no check', function (): void {
    $run = runServersTab(null, true, false);

    expect($run['checks'])->toBeLessThanOrEqual(2)
        ->and($run['redraws'])->toBeLessThanOrEqual(3);
});
