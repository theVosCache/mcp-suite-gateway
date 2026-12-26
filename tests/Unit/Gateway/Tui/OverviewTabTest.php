<?php

declare(strict_types=1);

use App\Gateway\Tui\Backend;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\Tabs\OverviewTab;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Testing\Render;

/**
 * The overview on a service with 200 calls and these servers (name => connection state, null: nothing known).
 *
 * @param  array<string, string|null>  $states
 */
function overview(array $states = []): OverviewTab
{
    $servers = array_map(fn (string $name, ?string $state): array => [
        'name' => $name, 'type' => 'stdio', 'connection' => $state === null ? null : ['state' => $state, 'message' => null, 'at' => '2026-12-23T10:00:00Z'],
    ], array_keys($states), $states);
    $backend = new class($servers) implements Backend
    {
        /** @param  list<array<string, mixed>>  $servers */
        public function __construct(private readonly array $servers) {}

        public function call(string $method, array $params = []): array
        {
            return match ($method) {
                'status' => ['pid' => 1, 'started_at' => 'now', 'home' => '/tmp/home'],
                'server.list' => ['servers' => $this->servers],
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

    return $tab;
}

it('fills the recent calls pane with the newest calls, whatever its height', function (int $height, array $states, int $serverLines): void {
    preg_match_all('/tool_\d{3}/', Render::text(overview($states)->build(), 120, $height), $shown);

    // the summary takes 7 lines, "Needs you" 3, the borders of the servers and the calls 2 each
    $fits = $height - 14 - $serverLines;
    expect($shown[0])->toBe(array_map(fn (int $call): string => sprintf('tool_%03d', $call), range(200, 201 - $fits)));
})->with([20, 50])->with([
    'no servers' => [[], 1],
    'ten servers' => [array_fill_keys(array_map(fn (int $server): string => "server-{$server}", range(10, 19)), 'connected'), 3],
]);

it('shows every server with its status between "Needs you" and the calls, problems first', function (): void {
    $text = Render::text(overview(['notes' => 'connected', 'idle' => null, 'crm' => 'login', 'busy' => 'checking', 'gone' => 'failed'])->build(), 80, 30);

    expect($text)->toMatch('/Needs you.*Servers─.*● gone +not connected.*● crm +needs a login or secret.*● notes +connected.*● idle +not checked yet.*● busy +checking….*Recent calls/s');
});

it('colours the problems, and not a server nothing is known of', function (): void {
    $buffer = Render::buffer(overview(['idle' => null, 'crm' => 'login', 'notes' => 'connected', 'gone' => 'failed'])->build(), 60, 30);
    $rows = explode("\n", $buffer->toString());
    $colors = [];
    foreach (['gone', 'crm', 'idle', 'notes'] as $name) {
        $row = (int) array_key_first(array_filter($rows, fn (string $row): bool => str_contains($row, "● {$name}")));
        $colors[$name] = [$buffer->get(Position::at(2, $row))->fg, $buffer->get(Position::at(4, $row))->fg];
    }

    expect($colors['gone'])->toBe([AnsiColor::LightRed, AnsiColor::LightRed])
        ->and($colors['crm'])->toBe([AnsiColor::LightYellow, AnsiColor::LightYellow])
        ->and($colors['idle'][0])->toBe(AnsiColor::DarkGray)
        ->and($colors['notes'][0])->toBe(AnsiColor::LightGreen)
        ->and($colors['idle'][1])->toBe($colors['notes'][1]);
});

it('counts by status the servers that do not fit, and leaves room for calls', function (): void {
    $states = array_fill_keys(array_map(fn (int $server): string => "server-{$server}", range(100, 159)), 'connected');
    $text = Render::text(overview([...$states, 'idle' => null, 'gone' => 'failed'])->build(), 120, 20);

    // 3 lines of 3 columns, and the line with the counts
    expect($text)->toContain('● gone')->toContain('… 53 more: 52 connected, 1 not checked yet')
        ->and(substr_count($text, '●'))->toBe(9)
        ->and(substr_count($text, 'tool_'))->toBe(2);
});

it('shows only the counts when there is one line for the servers', function (): void {
    $text = Render::text(overview(['notes' => 'connected', 'idle' => null, 'crm' => 'login', 'gone' => 'failed'])->build(), 80, 17);

    expect($text)->toContain('4 servers: 1 not connected, 1 needs a login or secret, 1 connected');
});

it('says there are no servers', function (): void {
    expect(Render::text(overview()->build(), 80, 24))->toContain('No servers yet.');
});

it('leaves the servers out when the screen is too low for them', function (): void {
    $text = Render::text(overview(['notes' => 'connected'])->build(), 80, 16);

    expect($text)->not->toContain('●')->toContain('Servers   1')->toContain('tool_200');
});

it('shortens a long name, not the status', function (): void {
    expect(Render::text(overview(['a-server-with-a-very-long-name' => 'failed'])->build(), 36, 24))->toMatch('/● a-server-with-…  not connected/');
});
