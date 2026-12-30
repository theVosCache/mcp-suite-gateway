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

    expect($text)->toMatch('/Needs you.*Sessions  2 open, 1 working.*Servers─.*╭Session 1─+╮╭Session 2─+╮/su')->not->toContain('Recent calls');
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

it('shows every server with its status above the sessions, each in its own place whatever its status is', function (): void {
    $text = Render::text(overview(['notes' => 'connected', 'idle' => null, 'crm' => 'login', 'busy' => 'checking', 'gone' => 'failed'])->build(), 80, 30);

    expect($text)->toMatch('/Needs you.*Servers─.*● notes +connected.*● idle +not checked yet.*● crm +needs a login or secret.*● busy +checking….*● gone +not connected.*╭Sessions/su');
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
    $text = Render::text(overview([...$states, 'idle' => null, 'gone' => 'failed'])->build(), 120, 17);

    // 3 lines of 3 columns, and the line with the counts
    expect($text)->toContain('● gone')->toContain('… 53 more: 52 connected, 1 not checked yet')
        ->and(substr_count($text, '●'))->toBe(9)
        ->and($text)->toContain('No sessions.');
});

it('shows only the counts when there is one line for the servers', function (): void {
    $text = Render::text(overview(['notes' => 'connected', 'idle' => null, 'crm' => 'login', 'gone' => 'failed'])->build(), 80, 14);

    expect($text)->toContain('4 servers: 1 not connected, 1 needs a login or secret, 1 connected');
});

it('says there are no servers', function (): void {
    expect(Render::text(overview()->build(), 80, 24))->toContain('No servers yet.');
});

it('leaves the servers out when the screen is too low for them', function (): void {
    $text = Render::text(overview(['notes' => 'connected'])->build(), 80, 13);

    expect($text)->not->toContain('●')->toContain('Servers   1')->toContain('No sessions.');
});

it('shortens a long name, not the status', function (): void {
    expect(Render::text(overview(['a-server-with-a-very-long-name' => 'failed'])->build(), 36, 24))->toMatch('/● a-server-wit…  not connected/u');
});

/**
 * @param  array<string, string|null>  $groups  server name => group
 * @param  array<string, string>  $states
 */
function groupedOverview(array $groups, array $states = []): OverviewTab
{
    $servers = array_map(fn (string $name, ?string $group): array => ['name' => $name, 'type' => 'stdio', 'group' => $group, 'connection' => ['state' => $states[$name] ?? 'connected', 'at' => gmdate('Y-m-d\TH:i:s\Z')]], array_keys($groups), $groups);
    $tab = new OverviewTab(new GatewayData(new FakeBackend([], $servers), new StatusMessage));
    $tab->tick();

    return $tab;
}

it('shows the servers per group, those without one last', function (): void {
    $text = Render::text(groupedOverview(['runner' => null, 'shop' => 'production', 'bus-dev' => 'dev', 'crm' => 'production', 'notes-dev' => 'Dev tools'])->build(), 100, 30);

    expect($text)->toMatch('/│ dev +│\s+│ ● bus-dev [^│]+│\s+│ Dev tools +│\s+│ ● notes-dev [^│]+│\s+│ production +│\s+│ ● shop .*● crm [^│]+│\s+│ no group +│\s+│ ● runner /u');
});

it('drops the headings, not a problem, when the groups do not fit', function (): void {
    $text = Render::text(groupedOverview(['a' => 'one', 'b' => 'two', 'c' => 'three', 'd' => null], ['c' => 'failed'])->build(), 100, 15);

    expect($text)->not->toContain('three')->toMatch('/Servers─.*● c +not connected.*● a .*● b .*● d /su');
});

it('puts what needs the user beside the service, and under it on a narrow screen', function (): void {
    $tab = new OverviewTab(new GatewayData(new FakeBackend(status: ['logins_needed' => [['server' => 'crm', 'link' => null]]]), new StatusMessage));
    $tab->tick();

    expect(Render::text($tab->build(), 80, 24))->toMatch('/^╭mcp-gateway.*╮╭Needs you─+╮$/mu')->toMatch('/│ crm needs a login +│$/mu')->toContain('[l] log in to crm')
        ->and(Render::text($tab->build(), 79, 24))->toMatch('/^╭Needs you─+╮$/mu')->toContain('crm needs a login')->toContain('[l] log in to crm');
});

it('counts the logins that do not fit', function (): void {
    $logins = array_map(fn (int $number): array => ['server' => "server-{$number}", 'link' => null], range(1, 7));
    $tab = new OverviewTab(new GatewayData(new FakeBackend(status: ['logins_needed' => $logins]), new StatusMessage));
    $tab->tick();

    expect(Render::text($tab->build(), 120, 24))->toContain('server-3 needs a login')->not->toContain('server-4')->toContain('… 4 more')->toContain('[l] log in to server-1');
});

it('shows a long problem of config.yaml whole beside what needs the user', function (): void {
    $tab = new OverviewTab(new GatewayData(new FakeBackend(status: ['config' => ['problem' => "Server 'a-server-with-a-long-name' has an unknown setting: something, and this is the end."]]), new StatusMessage));
    $tab->tick();

    expect(Render::text($tab->build(), 80, 24))->toContain('end.')->toContain('╭Sessions');
});

it('has the servers checked while it is on screen, and not when they were just seen', function (?array $connection, int $checks): void {
    $backend = new FakeBackend([], [['name' => 'a', 'type' => 'stdio', 'connection' => $connection]]);
    $tab = new OverviewTab(new GatewayData($backend, new StatusMessage));
    foreach (range(1, 20) as $tick) {
        $tab->tick();
        $tab->build();
    }

    expect(count(array_filter($backend->called, fn (array $call): bool => $call[0] === 'server.check')))->toBe($checks);
})->with([
    'nothing known' => [null, 1],
    'seen just now' => [fn (): array => ['state' => 'connected', 'at' => gmdate('Y-m-d\TH:i:s\Z', time() - 200)], 0],
    'seen long ago' => [fn (): array => ['state' => 'connected', 'at' => gmdate('Y-m-d\TH:i:s\Z', time() - 301)], 1],
    'needs a login' => [['state' => 'login', 'at' => null], 0],
]);

it('keeps every server in its place while one is checked', function (int $width): void {
    $names = array_fill_keys(array_map(fn (int $number): string => "server-{$number}", range(1, 7)), 'dev');
    $places = array_map(function (string $state) use ($names, $width): array {
        $rows = explode("\n", Render::text(groupedOverview($names, ['server-3' => $state])->build(), $width, 40));

        return array_map(fn (string $name): array => array_filter(array_map(fn (string $row): int|false => mb_strpos($row, "● {$name} "), $rows), is_int(...)), array_keys($names));
    }, ['connected', 'checking', 'failed', '']);

    expect(array_unique($places, SORT_REGULAR))->toHaveCount(1);
})->with(range(60, 200, 5));

it('shortens a long group on a narrow screen', function (): void {
    expect(Render::text(groupedOverview(['a' => 'a-group-with-a-name-of-thirty-c'])->build(), 26, 30))->toContain('a-group-with-a-name-o…')->toContain('● a');
});
