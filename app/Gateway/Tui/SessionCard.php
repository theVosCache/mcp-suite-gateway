<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use App\Gateway\SessionName;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Title;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * One session on screen, as a card or as one line. It works while a call to a server runs; what its AI does besides that
 * the gateway does not know. Fields an older service does not give are left out.
 */
final class SessionCard
{
    public const int MIN_WIDTH = 44;

    /** The border, two lines about the session, and one call. */
    public const int MIN_HEIGHT = 5;

    /** With eight calls. */
    public const int MAX_HEIGHT = 12;

    /** From this width on a line also has the client, the profile and what runs. */
    private const int WIDE_LINE = 70;

    /**
     * @param  array<string, mixed>  $session  as session.list gives it
     */
    public static function isWorking(array $session): bool
    {
        return is_array($session['running'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $session
     */
    public static function card(array $session, int $width, int $height, int $now, bool $chosen = false): BlockWidget
    {
        $inner = $width - 4;
        $title = ($chosen ? '> ' : '').SessionName::title($session);
        $about = is_string($session['name'] ?? null)
            ? $session['id'].(SessionName::folder($session) === null ? '' : ' · '.SessionName::folder($session))
            : 'no name yet';
        $working = self::isWorking($session);
        $lines = [
            self::line([Span::fromString(($session['client'] ?? '?').' · '.($session['profile'] ?? 'no profile'))], Span::styled($working ? '● Working' : '○ Idle', self::stateStyle($working)), $inner),
            self::line([Span::styled($about, Theme::muted())], Span::styled(self::counts($session), Theme::muted()), $inner),
            ...self::calls($session, $inner, $height - 4, $now),
        ];

        $pane = Theme::pane('', ParagraphWidget::fromLines(...$lines));
        $pane->titles = [Title::fromLine(Line::fromSpan(Span::styled(self::cut($title, $width - 2), Style::default()->addModifier(Modifier::BOLD))))];

        return $chosen ? $pane->borderStyle(Style::default()->fg(AnsiColor::LightCyan)) : $pane;
    }

    /**
     * The session on one line, for where there is no room for cards.
     *
     * @param  array<string, mixed>  $session
     */
    public static function row(array $session, int $width, int $now, bool $chosen = false): Line
    {
        $working = self::isWorking($session);
        $time = match (true) {
            $working => Elapsed::clock((string) $session['running']['at'], $now),
            is_string($session['last_call_at'] ?? null) => Elapsed::ago($session['last_call_at'], $now),
            default => 'no calls',
        };
        $right = $width < self::WIDE_LINE ? $time : implode(' · ', array_filter([
            $session['client'] ?? '?',
            $session['profile'] ?? 'no profile',
            $working ? "{$session['running']['server']} {$session['running']['tool']}" : null,
            $time,
        ]));

        return self::line([
            Span::styled(($chosen ? '> ' : '').($working ? '● ' : '○ '), $chosen ? Theme::highlight() : self::stateStyle($working)),
            Span::styled(SessionName::title($session), $chosen ? Theme::highlight() : Style::default()),
        ], Span::styled(self::cut($right, intdiv($width * 2, 3)), Theme::muted()), $width);
    }

    /**
     * What runs now, then the last calls.
     *
     * @param  array<string, mixed>  $session
     * @return list<Line>
     */
    public static function calls(array $session, int $width, int $count, int $now, bool $durations = false): array
    {
        $running = $session['running'] ?? null;
        $calls = array_slice([...(is_array($running) ? [$running] : []), ...($session['recent_calls'] ?? [])], 0, max(0, $count));
        if ($calls === []) {
            return [Line::fromSpan(Span::styled(self::cut('No calls yet, opened '.Elapsed::ago((string) ($session['started_at'] ?? ''), $now).'.', $width), Theme::muted()))];
        }
        $serverWidth = min(intdiv($width, 3), max(array_map(fn (array $call): int => mb_strwidth((string) $call['server']), $calls)));

        return array_values(array_map(function (array $call) use ($width, $serverWidth, $now, $durations): Line {
            [$mark, $style] = match ($call['ok'] ?? null) {
                null => ['●', self::stateStyle(true)],
                true => ['✓', Style::default()->fg(AnsiColor::Green)],
                default => ['✗', Theme::danger()],
            };
            $at = (string) $call['at'];
            $time = isset($call['ok'])
                ? ($durations ? "{$call['duration_ms']} ms · " : '').Elapsed::ago($at, $now)
                : Elapsed::clock($at, $now);

            return self::line(
                [Span::styled($mark.' ', $style), Span::fromString(self::pad((string) $call['server'], $serverWidth).'  '.$call['tool'])],
                Span::styled($time, isset($call['ok']) ? Theme::muted() : self::stateStyle(true)),
                $width,
            );
        }, $calls));
    }

    /**
     * @param  array<string, mixed>  $session
     */
    public static function counts(array $session): string
    {
        $calls = (int) ($session['calls'] ?? 0);
        $errors = (int) ($session['errors'] ?? 0);

        return $calls === 0 ? 'no calls' : $calls.($calls === 1 ? ' call' : ' calls').' · '.$errors.($errors === 1 ? ' error' : ' errors');
    }

    private static function stateStyle(bool $working): Style
    {
        return $working ? Style::default()->fg(AnsiColor::LightGreen)->addModifier(Modifier::BOLD) : Theme::muted();
    }

    /**
     * One line with something at its right end, which stays whole: the last text on the left is shortened.
     *
     * @param  non-empty-list<Span>  $left
     */
    private static function line(array $left, Span $right, int $width): Line
    {
        $room = $width - mb_strwidth($right->content) - 1;
        foreach (array_slice($left, 0, -1) as $span) {
            $room -= mb_strwidth($span->content);
        }
        $last = $left[count($left) - 1];
        $text = self::cut($last->content, $room);

        return Line::fromSpans(...array_slice($left, 0, -1), ...[
            Span::styled($text, $last->style),
            Span::fromString(str_repeat(' ', max(1, $room - mb_strwidth($text) + 1))),
            $right,
        ]);
    }

    /** At most $width columns, with … for what is left out. */
    public static function cut(string $text, int $width): string
    {
        return $width < 1 ? '' : mb_strimwidth($text, 0, $width, '…', 'UTF-8');
    }

    private static function pad(string $text, int $width): string
    {
        $text = self::cut($text, $width);

        return $text.str_repeat(' ', max(0, $width - mb_strwidth($text)));
    }
}
