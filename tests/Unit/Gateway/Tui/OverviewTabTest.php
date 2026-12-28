<?php

declare(strict_types=1);

use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\GatewayScreen;
use App\Gateway\Tui\Tabs\OverviewTab;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use Tests\Support\FakeBackend;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Testing\Render;

/**
 * The overview on a service with these servers (name => connection state, null: nothing known) and sessions.
 *
 * @param  array<string, string|null>  $states
 * @param  list<array<string, mixed>>  $sessions
 */
function overview(array $states = [], array $sessions = []): OverviewTab
{
    $servers = array_map(fn (string $name, ?string $state): array => [
        'name' => $name, 'type' => 'stdio', 'connection' => $state === null ? null : ['state' => $state, 'message' => null, 'at' => '2026-12-23T10:00:00Z'],
    ], array_keys($states), $states);
    $tab = new OverviewTab(new GatewayData(new FakeBackend($sessions, $servers), new StatusMessage, fn (): int => TUI_NOW));
    $tab->tick();

    return $tab;
}

it('shows a card for each session under the servers, and how many work', function (): void {
    $sessions = [listedSession(1), listedSession(2, ['running' => ['server' => 'fake', 'tool' => 'slow', 'at' => secondsAgo(3)]])];
    $text = Render::text(overview(['notes' => 'connected'], $sessions)->build(), 100, 30);

    expect($text)->toMatch('/Sessions  2 open, 1 working.*Needs you.*Servers─.*╭Session 1─+╮╭Session 2─+╮/su')->not->toContain('Recent calls');
});

it('keeps the whole screen in order at every size', function (int $width, int $height, int $sessions, int $servers): void {
    $list = $sessions === 0 ? [] : array_map(listedSession(...), range(1, $sessions));
    $upstreams = array_map(fn (int $number): array => ['name' => "server-{$number}", 'type' => 'stdio', 'connection' => ['state' => 'connected']], range(1, $servers));
    $viewer = GatewayScreen::viewer(new FakeBackend($list, $upstreams), clock: fn (): int => TUI_NOW);
    $viewer->tick();
    $text = Render::text($viewer->build(), $width, $height);
    preg_match_all('/Session \d+/', $text, $names);
    $more = preg_match('/… (\d+) more \(Sessions tab\)/', $text, $rest) === 1 ? (int) $rest[1] : 0;
    $lines = explode("\n", $text);

    expect(count($names[0]) + $more)->toBe($sessions)
        ->and($text)->toContain('Needs you')->toContain('╭Servers')
        ->and($lines)->toHaveCount($height)
        ->and($lines[$height - 3])->toStartWith('╭Status')
        ->and($lines[$height - 2])->toContain('l log in')
        ->and(substr_count($text, '╭'))->toBe(substr_count($text, '╰'));
})->with([[200, 60], [120, 40], [120, 30], [80, 24], [60, 24]])->with([0, 1, 4, 10, 30])->with([1, 10]);

it('shows every server with its status between "Needs you" and the calls, problems first', function (): void {
    $text = Render::text(overview(['notes' => 'connected', 'idle' => null, 'crm' => 'login', 'busy' => 'checking', 'gone' => 'failed'])->build(), 80, 30);

    expect($text)->toMatch('/Needs you.*Servers─.*● gone +not connected.*● crm +needs a login or secret.*● notes +connected.*● idle +not checked yet.*● busy +checking….*╭Sessions/su');
});

it('shows every server at every width', function (): void {
    $names = ['conneqt-cli', 'conneqt', 'conneqt-monitoring', 'traceway', 'open-design', 'ai-bus-dev', 'toggl-multi-timer-dev', 'ai-bus', 'toggle-multi-timer', 'gh-runner'];
    $tab = overview(array_fill_keys($names, 'connected'));
    $wrong = array_filter(range(60, 220), fn (int $width): bool => substr_count(Render::text($tab->build(), $width, 40), '●') !== 10);

    expect($wrong)->toBe([]);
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

it('counts by status the servers that do not fit, and leaves room for the sessions', function (): void {
    $states = array_fill_keys(array_map(fn (int $server): string => "server-{$server}", range(100, 159)), 'connected');
    $text = Render::text(overview([...$states, 'idle' => null, 'gone' => 'failed'])->build(), 120, 20);

    // 3 lines of 3 columns, and the line with the counts
    expect($text)->toContain('● gone')->toContain('… 53 more: 52 connected, 1 not checked yet')
        ->and(substr_count($text, '●'))->toBe(9)
        ->and($text)->toContain('No sessions.');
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

    expect($text)->not->toContain('●')->toContain('Servers   1')->toContain('No sessions.');
});

it('shortens a long name, not the status', function (): void {
    expect(Render::text(overview(['a-server-with-a-very-long-name' => 'failed'])->build(), 36, 24))->toMatch('/● a-server-with-…  not connected/u');
});
