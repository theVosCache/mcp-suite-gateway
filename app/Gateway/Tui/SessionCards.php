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
 * All sessions next to and under each other, in the order they were opened, so a card stays where it is. When they do not
 * fit, the ones that were active last are shown and the rest is counted. With little room: a line per session.
 */
final class SessionCards
{
    /**
     * @param  list<array<string, mixed>>  $sessions
     */
    public static function widget(array $sessions, int $now): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($sessions, $now): void {
            $area = $context->area;
            if ($sessions === []) {
                $context->draw(Theme::pane('Sessions', Theme::text('No sessions. One opens when Claude Code or Codex starts `mcp-gateway mcp`.', Theme::muted())));
            } elseif (! self::hasRoomForCards(count($sessions), $area)) {
                $context->draw(Theme::pane('Sessions', ParagraphWidget::fromLines(...self::rows($sessions, $area->width - 4, $area->height - 2, $now))));
            } else {
                self::cards($context, $sessions, $now);
            }
        });
    }

    /** Room for a card each, or for two rows of them: one row that leaves sessions out says less than a line for each. */
    private static function hasRoomForCards(int $sessions, Area $area): bool
    {
        $columns = intdiv($area->width, SessionCard::MIN_WIDTH);

        return $columns > 0
            && ($area->height >= (int) ceil($sessions / $columns) * SessionCard::MIN_HEIGHT || $area->height > 2 * SessionCard::MIN_HEIGHT);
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
     * @param  non-empty-list<array<string, mixed>>  $sessions
     */
    private static function cards(BufferContext $context, array $sessions, int $now): void
    {
        $area = $context->area;
        $columns = intdiv($area->width, SessionCard::MIN_WIDTH);
        $rows = (int) ceil(count($sessions) / $columns);
        $height = $area->height;
        if ($rows * SessionCard::MIN_HEIGHT > $height) {
            $height--; // the line that counts the rest
            $rows = max(1, intdiv($height, SessionCard::MIN_HEIGHT)); // never less than two, see hasRoomForCards()
        }
        $shown = self::mostActive($sessions, $rows * $columns);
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
        if (count($shown) < count($sessions)) {
            $context->draw(
                ParagraphWidget::fromLines(self::rest(count($sessions) - count($shown))),
                self::area($area->left() + 2, $area->top() + $rows * $cardHeight, $area->width - 2, 1),
            );
        }
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $sessions
     * @return list<Line>
     */
    private static function rows(array $sessions, int $width, int $height, int $now): array
    {
        $shown = count($sessions) <= $height ? $sessions : self::mostActive($sessions, $height - 1);
        $rows = array_map(fn (array $session): Line => SessionCard::row($session, $width, $now), $shown);

        return count($shown) === count($sessions) ? $rows : [...$rows, self::rest(count($sessions) - count($shown))];
    }

    private static function area(int $x, int $y, int $width, int $height): Area
    {
        return Area::fromScalars(max(0, $x), max(0, $y), max(0, $width), max(0, $height));
    }

    private static function rest(int $count): Line
    {
        return Line::fromSpan(Span::styled("… {$count} more on the Sessions tab", Theme::muted()));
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
