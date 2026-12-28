<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * The sessions next to and under each other, in the order they were opened, so a card stays where it is. Quiet ones are only
 * counted. Of the others the ones that were active last are shown: nine at most, or as many as fit. With little room: a line per session.
 */
final class SessionCards
{
    /** Without a call for this long, a session is only counted. */
    public const int QUIET_SECONDS = 15 * 60;

    public const int MAX_SHOWN = 9;

    private const int MAX_COLUMNS = 3;

    /**
     * @param  list<array<string, mixed>>  $sessions
     */
    public static function widget(array $sessions, int $now): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($sessions, $now): void {
            $area = $context->area;
            $active = array_values(array_filter($sessions, fn (array $session): bool => ! self::isQuiet($session, $now)));
            $quiet = count($sessions) - count($active);
            if ($active === []) {
                $context->draw(Theme::pane('Sessions', Theme::text($sessions === []
                    ? 'No sessions. One opens when Claude Code or Codex starts `mcp-gateway mcp`.'
                    : "No calls in the last 15 minutes. The Sessions tab has all sessions: {$quiet}.", Theme::muted())), self::area($area->left(), $area->top(), $area->width, min(4, $area->height)));

                return;
            }
            $shown = self::mostActive($active, self::MAX_SHOWN);
            $more = count($active) - count($shown);
            if (self::hasRoomForCards(count($shown), $area->width, $area->height - ($more + $quiet > 0 ? 1 : 0))) {
                self::cards($context, $shown, $more, $quiet, $now);
            } else {
                $context->draw(Theme::pane('Sessions', ParagraphWidget::fromLines(...self::rows($shown, $more, $quiet, $area->width - 4, $area->height - 2, $now))));
            }
        });
    }

    /**
     * Whether a session made no call for long: since its last one, or since it opened when it had none.
     *
     * @param  array<string, mixed>  $session
     */
    private static function isQuiet(array $session, int $now): bool
    {
        return ! SessionCard::isWorking($session)
            && $now - (int) strtotime((string) ($session['last_call_at'] ?? $session['started_at'] ?? '')) >= self::QUIET_SECONDS;
    }

    private static function columns(int $width): int
    {
        return min(self::MAX_COLUMNS, intdiv($width, SessionCard::MIN_WIDTH));
    }

    /** Room for a card each, or for two rows of them: one row that leaves sessions out says less than a line for each. */
    private static function hasRoomForCards(int $sessions, int $width, int $height): bool
    {
        $columns = self::columns($width);

        return $columns > 0
            && ($height >= (int) ceil($sessions / $columns) * SessionCard::MIN_HEIGHT || $height > 2 * SessionCard::MIN_HEIGHT);
    }

    /**
     * The sessions (at least one) under each other with one of them chosen, scrolled so far that it is on screen.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @param  int  $offset  the first session that was on screen
     * @return int the first session that is on screen now
     */
    public static function drawList(BufferContext $context, array $sessions, int $chosen, int $offset, int $now): int
    {
        $area = $context->area;
        $asCards = $area->width >= SessionCard::MIN_WIDTH && $area->height > SessionCard::MIN_HEIGHT;
        $height = $asCards ? $area->height : $area->height - 2;
        $each = $asCards ? SessionCard::MIN_HEIGHT : 1;
        $fits = count($sessions) * $each <= $height;
        $visible = max(1, intdiv($fits ? $height : $height - 1, $each));
        $offset = max(0, min(max($offset, $chosen - $visible + 1), $chosen, count($sessions) - $visible));
        $shown = array_slice($sessions, $offset, $visible, true);
        $position = Line::fromSpan(Span::styled(($offset + 1).'-'.($offset + count($shown)).' of '.count($sessions), Theme::muted()));

        if (! $asCards) {
            $rows = array_map(fn (array $session, int $index): Line => SessionCard::row($session, $area->width - 4, $now, $index === $chosen), $shown, array_keys($shown));
            $context->draw(Theme::pane('Sessions', ParagraphWidget::fromLines(...$rows, ...($fits ? [] : [$position]))));

            return $offset;
        }
        foreach ($shown as $index => $session) {
            $context->draw(
                SessionCard::card($session, $area->width, $each, $now, $index === $chosen),
                self::area($area->left(), $area->top() + ($index - $offset) * $each, $area->width, $each),
            );
        }
        if (! $fits) {
            $context->draw(ParagraphWidget::fromLines($position), self::area($area->left() + 2, $area->top() + count($shown) * $each, $area->width - 2, 1));
        }

        return $offset;
    }

    /**
     * @param  list<array<string, mixed>>  $sessions  at least one
     * @param  int  $more  active sessions that are left out already
     */
    private static function cards(BufferContext $context, array $sessions, int $more, int $quiet, int $now): void
    {
        $area = $context->area;
        $columns = self::columns($area->width);
        $rows = (int) ceil(count($sessions) / $columns);
        $height = $area->height - ($more + $quiet > 0 ? 1 : 0); // the line that counts the rest
        if ($rows * SessionCard::MIN_HEIGHT > $height) {
            $height = $area->height - 1;
            $rows = max(1, intdiv($height, SessionCard::MIN_HEIGHT)); // never less than two, see hasRoomForCards()
        }
        $shown = self::mostActive($sessions, $rows * $columns);
        $more += count($sessions) - count($shown);
        $cardHeight = min(SessionCard::MAX_HEIGHT, intdiv($height, $rows));
        $cardWidth = intdiv($area->width, $columns);

        foreach ($shown as $index => $session) {
            $column = $index % $columns;
            // The last column also takes what is left over, so the cards end where the panes above them end.
            $width = $column === $columns - 1 ? $area->width - $column * $cardWidth : $cardWidth;
            $context->draw(
                SessionCard::card($session, $width, $cardHeight, $now),
                self::area($area->left() + $column * $cardWidth, $area->top() + intdiv($index, $columns) * $cardHeight, $width, $cardHeight),
            );
        }
        if ($more + $quiet > 0) {
            $context->draw(
                ParagraphWidget::fromLines(self::rest($more, $quiet)),
                self::area($area->left() + 2, $area->top() + $rows * $cardHeight, $area->width - 2, 1),
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $sessions  at least one
     * @return list<Line>
     */
    private static function rows(array $sessions, int $more, int $quiet, int $width, int $height, int $now): array
    {
        $shown = count($sessions) <= $height - ($more + $quiet > 0 ? 1 : 0) ? $sessions : self::mostActive($sessions, $height - 1);
        $more += count($sessions) - count($shown);
        $rows = array_map(fn (array $session): Line => SessionCard::row($session, $width, $now), $shown);

        return $more + $quiet === 0 ? $rows : [...$rows, self::rest($more, $quiet)];
    }

    private static function area(int $x, int $y, int $width, int $height): Area
    {
        return Area::fromScalars(max(0, $x), max(0, $y), max(0, $width), max(0, $height));
    }

    private static function rest(int $more, int $quiet): Line
    {
        $counts = array_filter([$more > 0 ? "{$more} more" : '', $quiet > 0 ? "{$quiet} without calls for 15 minutes" : '']);

        return Line::fromSpan(Span::styled('… '.implode(', ', $counts).' (Sessions tab)', Theme::muted()));
    }

    /**
     * The ones that work or were active last, in the order they were given.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return list<array<string, mixed>>
     */
    private static function mostActive(array $sessions, int $count): array
    {
        $active = array_map(fn (array $session): string => (SessionCard::isWorking($session) ? '1' : '0').($session['last_call_at'] ?? $session['started_at'] ?? ''), $sessions);
        arsort($active);

        return array_values(array_intersect_key($sessions, array_slice($active, 0, max(0, $count), true)));
    }
}
