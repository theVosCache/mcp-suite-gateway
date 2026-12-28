<?php

declare(strict_types=1);

use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\GatewayScreen;
use App\Gateway\Tui\Tabs\SessionsTab;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use Tests\Support\FakeBackend;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

function sessionsTab(FakeBackend $backend): SessionsTab
{
    $tab = new SessionsTab(new GatewayData($backend, new StatusMessage, fn (): int => TUI_NOW));
    $tab->tick();

    return $tab;
}

function press(SessionsTab $tab, KeyCode $code, int $times = 1): void
{
    for ($press = 0; $press < $times; $press++) {
        $tab->handle(CodedKeyEvent::new($code));
    }
}

/** The service tells that its sessions changed. */
function nowOpen(FakeBackend $backend, SessionsTab $tab, array $sessions): void
{
    $backend->sessions = $sessions;
    $backend->events = [['event' => 'session.opened', 'data' => []]];
    $tab->tick();
}

it('shows the sessions as cards and all of the chosen one next to them', function (): void {
    $running = listedSession(2, ['name' => 'Orders', 'folder' => '/code/shop/orders', 'running' => ['server' => 'fake', 'tool' => 'slow', 'at' => secondsAgo(9)]]);
    $tab = sessionsTab(new FakeBackend([listedSession(1), $running]));
    press($tab, KeyCode::Down);
    $text = Render::text($tab->build(), 120, 24);

    expect($text)->toMatch('/╭Session 1─.*╭> Orders─/su')
        ->toMatch('/╮╭Orders─/u')
        ->toMatch('/Session +s-000002/')->toMatch('/Client +claude-code \(pid 11\)/')->toMatch('#Folder +/code/shop/orders#')
        ->toMatch('/Profile +mdv/')->toMatch('/Connected +fake/')->toMatch('/Opened +1 h ago/')->toMatch('/Calls +2 calls · 1 error/u')
        ->toMatch('/● fake +slow +0:09 │.*✓ fake +echo +5 ms · 2 min ago │.*✗ other +search +5 ms · 1 h ago │/su')
        ->not->toContain('Allowed');
});

it('keeps a long name inside its pane', function (string $name, int $width): void {
    $lines = explode("\n", Render::text(sessionsTab(new FakeBackend([listedSession(1, ['name' => $name])]))->build(), $width, 20));

    expect(array_unique(array_map(mb_strwidth(...), $lines)))->toBe([$width])
        ->and($lines[0])->toEndWith('╮');
})->with(['long' => [str_repeat('n', 40), 72], 'wide' => [str_repeat('界', 20), 61]]);

it('says which profiles are allowed only when the session is limited', function (): void {
    expect(Render::text(sessionsTab(new FakeBackend([listedSession(1, ['allow' => ['mdv', 'ops']])]))->build(), 120, 24))->toMatch('/Allowed +mdv, ops/');
});

it('wraps a long folder', function (): void {
    $text = Render::text(sessionsTab(new FakeBackend([listedSession(1, ['folder' => '/'.str_repeat('x', 100).'/end-of-it'])]))->build(), 100, 24);

    expect($text)->toContain('end-of-it');
});

it('scrolls, with the chosen session always whole on screen', function (int $width, int $height): void {
    $tab = sessionsTab(new FakeBackend(array_map(listedSession(...), range(1, 30))));
    $check = function (int $chosen) use ($tab, $width, $height): void {
        $text = Render::text($tab->build(), $width, $height);
        preg_match_all('/> (?:[●○] )?Session (\d+)/u', $text, $marked);

        expect($marked[1])->toBe([(string) $chosen])
            ->and($text)->toMatch('/\d+-\d+ of 30/')
            ->and(substr_count($text, '╭'))->toBe(substr_count($text, '╰'));
    };
    foreach (range(1, 30) as $chosen) {
        $check($chosen);
        press($tab, KeyCode::Down);
    }
    foreach (range(30, 1) as $chosen) {
        $check($chosen);
        press($tab, KeyCode::Up);
    }
})->with(['cards' => [120, 24], 'low' => [120, 7], 'lines' => [80, 14]]);

it('stays on the same session when others open or close', function (): void {
    $backend = new FakeBackend([listedSession(1), listedSession(2), listedSession(3)]);
    $tab = sessionsTab($backend);
    press($tab, KeyCode::Down);
    $chosen = fn (): string => preg_match('/> Session (\d)/', Render::text($tab->build(), 120, 24), $match) === 1 ? $match[1] : 'none';

    $first = $chosen();
    nowOpen($backend, $tab, [listedSession(2), listedSession(3), listedSession(4)]);
    $moved = $chosen();
    nowOpen($backend, $tab, [listedSession(3), listedSession(4)]);
    $next = $chosen();
    nowOpen($backend, $tab, []);

    expect([$first, $moved, $next, $chosen()])->toBe(['2', '2', '3', 'none'])
        ->and(Render::text($tab->build(), 120, 24))->toContain('No sessions.');
});

it('closes the session it asked about, also when the list changed meanwhile', function (): void {
    $backend = new FakeBackend([listedSession(1), listedSession(2)]);
    $tab = sessionsTab($backend);
    press($tab, KeyCode::Down);
    $tab->handle(CharKeyEvent::new('x'));
    $asked = Render::text($tab->build(), 120, 24);
    nowOpen($backend, $tab, [listedSession(3)]);
    press($tab, KeyCode::Right);
    press($tab, KeyCode::Enter);

    expect($asked)->toContain('Close session Session 2?')
        ->and(array_values(array_filter($backend->called, fn (array $call): bool => $call[0] === 'session.close')))->toBe([['session.close', ['session' => 's-000002']]]);
});

it('keeps the status bar at the bottom, also while it asks', function (int $width, int $height): void {
    $viewer = GatewayScreen::viewer(new FakeBackend(array_map(listedSession(...), range(1, 9))));
    $viewer->tick();
    Keys::press($viewer, KeyCode::Tab);
    $lines = explode("\n", Render::text($viewer->build(), $width, $height));
    Keys::type($viewer, 'x');
    $asking = explode("\n", Render::text($viewer->build(), $width, $height));

    expect($lines[$height - 3])->toStartWith('╭Status')->and($lines[$height - 2])->toContain('↑↓ choose')
        ->and($asking[$height - 3])->toStartWith('╭Status')->and($asking[$height - 2])->toContain('Enter confirms');
})->with([[120, 40], [80, 24]]);
