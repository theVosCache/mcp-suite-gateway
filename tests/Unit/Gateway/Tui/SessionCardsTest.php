<?php

declare(strict_types=1);

use App\Gateway\Tui\Elapsed;
use App\Gateway\Tui\LiveTimes;
use App\Gateway\Tui\SessionCards;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use TheVosCache\McpSuite\Tui\Testing\Render;

/** @param  list<array<string, mixed>>  $sessions */
function cards(array $sessions, int $width = 100, int $height = 20): string
{
    return Render::text(SessionCards::widget($sessions, TUI_NOW), $width, $height);
}

it('shows who a session is and what it did', function (): void {
    $text = cards([listedSession(1, ['name' => 'Orders'])], 60, 8);

    expect($text)->toMatch('/╭Orders─+╮/u')
        ->toMatch('/│ claude-code · mdv +○ Idle │/u')
        ->toMatch('/│ s-000001 · shop +2 calls · 1 error │/u')
        ->toMatch('/│ ✓ fake   echo +2 min ago │/u')
        ->toMatch('/│ ✗ other  search +1 h ago │/u');
});

it('shows the call that runs first, with how long it takes', function (): void {
    $text = cards([listedSession(1, ['running' => ['server' => 'gh-runner', 'tool' => 'job_wait', 'at' => secondsAgo(42)]])], 60, 8);

    expect($text)->toMatch('/● Working │/u')->toMatch('/● gh-runner  job_wait +0:42 │.*✓ fake/su');
});

it('shows a session without a name, a profile or calls', function (): void {
    $text = cards([listedSession(1, ['name' => null, 'profile' => null, 'calls' => 0, 'errors' => 0, 'last_call_at' => null, 'recent_calls' => [], 'started_at' => secondsAgo(200)])], 60, 8);

    expect($text)->toMatch('/╭shop · s-000001─/u')->toMatch('/claude-code · no profile/u')->toMatch('/no name yet +no calls │/u')->toContain('No calls yet, opened 3 min ago.');
});

it('shows a session of an older service', function (): void {
    expect(cards([['id' => 's-1', 'client' => 'codex', 'profile' => null, 'connected' => [], 'started_at' => secondsAgo(5), 'last_call_at' => null]], 60, 8))->toContain('codex · s-1');
});

it('shortens what is long, not the state and the times', function (): void {
    $long = str_repeat('long-', 30);
    $text = cards([listedSession(1, ['name' => str_repeat('n', 40), 'folder' => "/{$long}", 'client' => $long, 'recent_calls' => [['at' => secondsAgo(1), 'server' => $long, 'tool' => $long, 'ok' => true, 'duration_ms' => 1]]])], 44, 6);
    $lines = explode("\n", $text);

    expect(array_unique(array_map(mb_strwidth(...), $lines)))->toBe([44])
        ->and($lines[1])->toEndWith('… ○ Idle │')
        ->and($lines[2])->toStartWith('│ s-000001 · long-')->toEndWith(' 2 calls · 1 error │')
        ->and($lines[3])->toEndWith('… just now │');
});

it('shows more calls when there is room, eight at most', function (): void {
    $calls = array_fill(0, 20, ['at' => secondsAgo(1), 'server' => 'fake', 'tool' => 'echo', 'ok' => true, 'duration_ms' => 1]);

    expect(substr_count(cards([listedSession(1, ['recent_calls' => $calls])], 60, 5), '✓'))->toBe(1)
        ->and(substr_count(cards([listedSession(1, ['recent_calls' => $calls])], 60, 9), '✓'))->toBe(5)
        ->and(substr_count(cards([listedSession(1, ['recent_calls' => $calls])], 60, 40), '✓'))->toBe(8);
});

it('shows or counts every session, and never half a card', function (int $width, int $height, int $count): void {
    $text = cards(array_map(listedSession(...), range(1, $count)), $width, $height);
    preg_match_all('/Session \d+/', $text, $names);
    $more = preg_match('/… (\d+) more on the Sessions tab/', $text, $rest) === 1 ? (int) $rest[1] : 0;

    expect(count($names[0]) + $more)->toBe($count)
        ->and(count(array_unique($names[0])))->toBe(count($names[0]))
        ->and(substr_count($text, '╭'))->toBe(substr_count($text, '╰'))
        ->and(substr_count($text, '╮'))->toBe(substr_count($text, '╯'))
        ->and(array_unique(array_map(mb_strwidth(...), explode("\n", $text))))->toBe([$width]);
})->with([200, 118, 80, 43])->with([30, 17, 7, 5, 4])->with([1, 4, 10, 30]);

it('keeps the order in which sessions opened, also when it shows the active ones only', function (): void {
    $sessions = array_map(fn (int $number): array => listedSession($number, ['last_call_at' => secondsAgo(1000 + $number)]), range(1, 9));
    $sessions[8]['running'] = ['server' => 'fake', 'tool' => 'slow', 'at' => secondsAgo(3)];
    $sessions[4]['last_call_at'] = secondsAgo(1);
    preg_match_all('/Session \d/', cards($sessions, 100, 11), $shown);

    expect($shown[0])->toBe(['Session 1', 'Session 2', 'Session 5', 'Session 9']);
});

it('has a line per session when there is no room for a card', function (): void {
    $text = cards([listedSession(1), listedSession(2, ['running' => ['server' => 'fake', 'tool' => 'slow', 'at' => secondsAgo(65)]])], 100, 4);

    expect($text)->toMatch('/│ ○ Session 1 +claude-code · mdv · 2 min ago │/u')->toMatch('/│ ● Session 2 +claude-code · mdv · fake slow · 1:05 │/u');
});

it('has a line for each session instead of one row of cards that leaves some out', function (int $height): void {
    $three = array_map(listedSession(...), range(1, 3));

    expect(cards($three, 80, $height))->toContain('╭Sessions')->toContain('Session 1')->toContain('Session 2')->toContain('Session 3')
        ->and(cards([listedSession(1)], 80, $height))->toContain('╭Session 1')->toContain('✓ fake')
        ->and(cards($three, 80, 15))->toContain('╭Session 3');
})->with([5, 9, 10]);

it('says when there are no sessions', function (): void {
    expect(cards([]))->toContain('No sessions.');
});

it('shows a failed call in red', function (): void {
    $buffer = Render::buffer(SessionCards::widget([listedSession(1)], TUI_NOW), 60, 8);

    expect($buffer->get(Position::at(2, 4))->char)->toBe('✗')
        ->and($buffer->get(Position::at(2, 4))->fg)->toBe(AnsiColor::LightRed);
});

it('says how long ago', function (int $seconds, string $ago, string $clock): void {
    expect(Elapsed::ago(secondsAgo($seconds), TUI_NOW))->toBe($ago)->and(Elapsed::clock(secondsAgo($seconds), TUI_NOW))->toBe($clock);
})->with([[-5, 'just now', '0:00'], [59, 'just now', '0:59'], [60, '1 min ago', '1:00'], [3599, '59 min ago', '59:59'], [3723, '1 h ago', '1:02:03'], [200_000, '2 d ago', '55:33:20']]);

it('asks for a redraw each second while a call runs, else each minute, and only on screen', function (): void {
    $idle = [listedSession(1)];
    $working = [listedSession(1, ['running' => ['server' => 'fake', 'tool' => 'slow', 'at' => secondsAgo(1)]])];
    $minute = intdiv(TUI_NOW, 60) * 60;
    $redraws = function (array $sessions, bool $onScreen) use ($minute): int {
        $times = new LiveTimes;
        $times->drawn($sessions, $minute);
        $count = 0;
        for ($second = 1; $second <= 120; $second++) {
            foreach (range(1, 3) as $ignored) {
                if ($times->isDue($sessions, $minute + $second)) {
                    $count++;
                    if ($onScreen) {
                        $times->drawn($sessions, $minute + $second);
                    }
                }
            }
        }

        return $count;
    };

    expect($redraws($idle, true))->toBe(2)
        ->and($redraws($working, true))->toBe(120)
        ->and($redraws([], true))->toBe(0)
        ->and($redraws($working, false))->toBe(1)
        ->and((new LiveTimes)->isDue($working, TUI_NOW))->toBeFalse();
});
