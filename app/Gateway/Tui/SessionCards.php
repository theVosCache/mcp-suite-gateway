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
 * fit, the ones that were active last are shown and the rest is counted. Without room for a card: a line per session.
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
            } elseif ($area->height < SessionCard::MIN_HEIGHT || $area->width < SessionCard::MIN_WIDTH) {
                $context->draw(Theme::pane('Sessions', ParagraphWidget::fromLines(...self::rows($sessions, $area->width - 4, $area->height - 2, $now))));
            } else {
                self::cards($context, $sessions, $now);
            }
        });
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
            $rows = max(1, intdiv($height, SessionCard::MIN_HEIGHT));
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
