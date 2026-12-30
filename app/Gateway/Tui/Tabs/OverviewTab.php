<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\ConnectionState;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\LiveTimes;
use App\Gateway\Tui\ServerChecks;
use App\Gateway\Tui\ServerGroups;
use App\Gateway\Tui\ServerStatus;
use App\Gateway\Tui\SessionCard;
use App\Gateway\Tui\SessionCards;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The service at a glance: version, sessions, servers, what needs the user, and a card per session.
 */
final class OverviewTab implements Tab
{
    /** From this width on, what needs the user is beside the service, not under it. */
    private const int BESIDE_MIN_WIDTH = 80;

    private const int NEEDS_MAX_WIDTH = 48;

    /** The sessions keep at least two lines and their border. */
    private const int SESSIONS_MIN_HEIGHT = 4;

    private const int COLUMN_GAP = 3;

    /** "not checked yet": the longest status a check goes through, so the columns stay the same during one. */
    private const int LABEL_WIDTH = 15;

    private int $seen = -1;

    private readonly LiveTimes $times;

    private readonly ServerChecks $checks;

    public function __construct(private readonly GatewayData $data)
    {
        $this->times = new LiveTimes;
        $this->checks = new ServerChecks($data);
    }

    public function title(): string
    {
        return 'Overview';
    }

    public function build(): Widget
    {
        $status = $this->data->status;
        if ($status === []) {
            return Theme::pane('mcp-gateway', Theme::text('Connecting to the service…', Theme::muted()));
        }
        $sessions = $this->data->sessions;
        $working = count(array_filter($sessions, SessionCard::isWorking(...)));
        $servers = $this->data->servers;
        $types = array_count_values(array_column($servers, 'type'));
        $summary = [
            "Service   pid {$status['pid']}, since {$status['started_at']}",
            "Home      {$status['home']}",
            'Sessions  '.count($sessions).' open'.($working === 0 ? '' : ", {$working} working"),
            'Servers   '.count($servers).($types === [] ? '' : ': '.implode(', ', array_map(fn (int|string $type, int $count): string => "{$count} {$type}", array_keys($types), $types))),
            'Config    '.(($status['config']['problem'] ?? null) === null ? 'ok' : (string) $status['config']['problem']),
        ];
        $title = 'mcp-gateway '.($status['version'] ?? '');
        $needs = array_map(strval(...), array_column($status['logins_needed'] ?? [], 'server'));
        $now = $this->data->now();
        $this->times->drawn($sessions, $now);
        $this->checks->shown();
        $cards = SessionCards::widget($sessions, $now);

        // How many lines each part takes depends on the width, which is known only when the screen is drawn.
        return BufferWidget::new(function (BufferContext $context) use ($servers, $summary, $title, $needs, $cards): void {
            $width = $context->area->width;
            $beside = $width >= self::BESIDE_MIN_WIDTH;
            $needsWidth = $beside ? min(self::NEEDS_MAX_WIDTH, intdiv($width, 3)) : $width;
            $summaryHeight = self::height($summary, $beside ? $width - $needsWidth : $width);
            $summaryPane = Theme::pane($title, Theme::text(implode("\n", $summary)));
            $needsLines = self::needsLines($needs, $needsWidth - 4, $summaryHeight - 2);
            $needsPane = Theme::pane('Needs you', ParagraphWidget::fromLines(...$needsLines));
            $top = $beside
                ? [[Constraint::length($summaryHeight), GridWidget::default()
                    ->direction(Direction::Horizontal)
                    ->constraints(Constraint::length($width - $needsWidth), Constraint::length($needsWidth))
                    ->widgets($summaryPane, $needsPane)]]
                : [[Constraint::length($summaryHeight), $summaryPane], [Constraint::length(count($needsLines) + 2), $needsPane]];

            $room = $context->area->height - $summaryHeight - ($beside ? 0 : count($needsLines) + 2) - self::SESSIONS_MIN_HEIGHT - 2;
            $lines = $room < 1 ? [] : self::serverLines($servers, $width - 4, $room);
            $panes = [
                ...$top,
                ...($lines === [] ? [] : [[Constraint::length(count($lines) + 2), Theme::pane('Servers', ParagraphWidget::fromLines(...$lines))]]),
                [Constraint::min(self::SESSIONS_MIN_HEIGHT), $cards],
            ];
            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(...array_column($panes, 0))
                ->widgets(...array_column($panes, 1)));
        });
    }

    /**
     * The height of a pane this wide with these lines, where a long one (a problem in config.yaml) goes on in the next.
     *
     * @param  list<string>  $lines
     */
    private static function height(array $lines, int $width): int
    {
        return 2 + array_sum(array_map(fn (string $line): int => 1 + substr_count(wordwrap($line, max(1, $width - 4), "\n", true), "\n"), $lines));
    }

    /**
     * The servers that need a login, a line each, and the key for the first one.
     *
     * @param  list<string>  $servers
     * @return list<Line>
     */
    private static function needsLines(array $servers, int $width, int $maxLines): array
    {
        if ($servers === []) {
            return [Line::fromSpan(Span::styled('Nothing.', Theme::muted()))];
        }
        $shown = count($servers) < $maxLines ? $servers : array_slice($servers, 0, max(1, $maxLines - 2));
        $more = count($servers) - count($shown);
        $lines = [
            ...array_map(fn (string $server): string => self::shortened($server, $width - 14).' needs a login', $shown),
            ...($more > 0 ? ["… {$more} more"] : []),
            self::shortened("[l] log in to {$servers[0]}", $width),
        ];

        return array_map(fn (string $line): Line => Line::fromSpan(Span::styled($line, Theme::notice())), $lines);
    }

    /**
     * Every server with its status, per group and in as many columns as fit. A server keeps its place while
     * it is checked. When the groups do not fit there are no headings, but problems first; when the servers do not fit
     * either, the last line counts the rest by status.
     *
     * @param  list<array<string, mixed>>  $servers  by group
     * @return list<Line>
     */
    private static function serverLines(array $servers, int $width, int $maxLines): array
    {
        if ($servers === []) {
            return [Line::fromSpan(Span::styled('No servers yet.', Theme::muted()))];
        }
        $labelWidth = max(self::LABEL_WIDTH, ...array_map(fn (array $server): int => mb_strlen(ServerStatus::of($server)->label()), $servers));
        $nameWidth = max(array_map(fn (array $server): int => mb_strlen((string) $server['name']), $servers));
        $nameWidth = max(1, min($nameWidth, $width - $labelWidth - 4));
        $columns = max(1, intdiv($width + self::COLUMN_GAP, $nameWidth + $labelWidth + 4 + self::COLUMN_GAP));

        $lines = [];
        $group = [];
        foreach ($servers as $index => $server) {
            $heading = ServerGroups::heading($servers, $index);
            if ($heading !== null) {
                $lines = [...$lines, ...self::rows($group, $columns, $nameWidth, $labelWidth), Line::fromSpan(Span::styled(self::shortened($heading, $width), Theme::accent()))];
                $group = [];
            }
            $group[] = $server;
        }
        $lines = [...$lines, ...self::rows($group, $columns, $nameWidth, $labelWidth)];
        if (count($lines) <= $maxLines) {
            return $lines;
        }

        usort($servers, fn (array $a, array $b): int => self::urgency($a) <=> self::urgency($b));
        if (count($servers) <= $columns * $maxLines) {
            return self::rows($servers, $columns, $nameWidth, $labelWidth);
        }
        $shown = array_slice($servers, 0, $columns * ($maxLines - 1));

        return [...self::rows($shown, $columns, $nameWidth, $labelWidth), self::restLine(array_slice($servers, count($shown)), $shown === [])];
    }

    /**
     * @param  list<array<string, mixed>>  $servers
     * @return list<Line>
     */
    private static function rows(array $servers, int $columns, int $nameWidth, int $labelWidth): array
    {
        $cells = array_map(fn (array $server): array => self::serverCell($server, $nameWidth, $labelWidth), $servers);
        // Only between the columns: a line that is wider than the pane goes on in the next one, and pushes the last ones out.
        $gap = Span::fromString(str_repeat(' ', self::COLUMN_GAP));

        return array_map(fn (array $row): Line => Line::fromSpans(...array_slice(array_merge(...array_map(fn (array $cell): array => [$gap, ...$cell], $row)), 1)), array_chunk($cells, max(1, $columns)));
    }

    private static function shortened(string $text, int $width): string
    {
        return mb_strlen($text) > $width ? mb_substr($text, 0, max(0, $width - 1)).'…' : $text;
    }

    /**
     * The servers there is no room for: how many have which status.
     *
     * @param  list<array<string, mixed>>  $servers
     */
    private static function restLine(array $servers, bool $all): Line
    {
        $groups = [];
        foreach ($servers as $server) {
            $groups[ServerStatus::of($server)->label()][] = $server;
        }
        $spans = [Span::styled($all ? count($servers).' servers: ' : '… '.count($servers).' more: ', Theme::muted())];
        foreach ($groups as $label => $group) {
            if (count($spans) > 1) {
                $spans[] = Span::styled(', ', Theme::muted());
            }
            $spans[] = Span::styled(count($group).' '.$label, self::labelStyle(ServerStatus::of($group[0])));
        }

        return Line::fromSpans(...$spans);
    }

    /**
     * @param  array<string, mixed>  $server
     * @return list<Span>
     */
    private static function serverCell(array $server, int $nameWidth, int $labelWidth): array
    {
        $status = ServerStatus::of($server);
        $name = self::shortened((string) $server['name'], $nameWidth);
        $labelStyle = self::labelStyle($status);
        $nameStyle = self::urgency($server) < 2 ? $labelStyle : Style::default();

        return [
            $status->marker(),
            Span::styled(' '.mb_str_pad($name, $nameWidth).'  ', $nameStyle),
            Span::styled(mb_str_pad($status->label(), $labelWidth), $labelStyle),
        ];
    }

    private static function labelStyle(ServerStatus $status): Style
    {
        return match ($status->state) {
            ConnectionState::Failed => Theme::danger(),
            ConnectionState::Login => Theme::notice(),
            default => Theme::muted(),
        };
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function urgency(array $server): int
    {
        return match (ServerStatus::of($server)->state) {
            ConnectionState::Failed => 0,
            ConnectionState::Login => 1,
            default => 2,
        };
    }

    public function handle(object $event): void
    {
        if (! $event instanceof CharKeyEvent) {
            return;
        }
        if ($event->char === 'l') {
            $server = $this->data->status['logins_needed'][0]['server'] ?? null;
            if (is_string($server)) {
                $answer = $this->data->act('login.start', ['server' => $server], "Log in to {$server} in the browser.");
                if (is_string($answer['link'] ?? null)) {
                    $this->data->openBrowser($answer['link']);
                }
            }
        }
        if ($event->char === 'r') {
            $this->data->act('service.stop', [], 'The service stops; it starts again at the next request (or launchd starts it).');
        }
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return 'l log in (what needs it) · r restart the service · Tab next tab · Esc Esc quit';
    }

    public function tick(): TickResult
    {
        $this->data->tick();
        $look = $this->checks->tick();
        if ($look || $this->seen !== $this->data->version) {
            $this->seen = $this->data->version;

            return TickResult::Redraw;
        }

        return $this->times->isDue($this->data->sessions, $this->data->now()) ? TickResult::Redraw : TickResult::Idle;
    }
}
