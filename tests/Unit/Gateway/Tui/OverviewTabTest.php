<?php

declare(strict_types=1);

use App\Gateway\Tui\Backend;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\Tabs\OverviewTab;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Testing\Render;

it('fills the recent calls pane with the newest calls, whatever its height', function (int $height): void {
    $backend = new class implements Backend
    {
        public function call(string $method, array $params = []): array
        {
            return match ($method) {
                'status' => ['pid' => 1, 'started_at' => 'now', 'home' => '/tmp/home'],
                'log.tail' => ['lines' => $params['kind'] === 'calls'
                    ? array_map(fn (int $call): string => (string) json_encode(['at' => '2026-12-23T10:00:00Z', 'tool' => sprintf('tool_%03d', $call), 'ok' => true]), range(1, 200))
                    : []],
                default => [],
            };
        }

        public function events(): array
        {
            return [];
        }

        public function openBrowser(string $link): void {}
    };
    $tab = new OverviewTab(new GatewayData($backend, new StatusMessage));
    $tab->tick();
    preg_match_all('/tool_\d{3}/', Render::text($tab->build(), 120, $height), $shown);

    // the summary takes 7 lines, "Needs you" 3, and the border of the calls 2
    $fits = $height - 12;
    expect($shown[0])->toBe(array_map(fn (int $call): string => sprintf('tool_%03d', $call), range(200, 201 - $fits)));
})->with([20, 50]);
