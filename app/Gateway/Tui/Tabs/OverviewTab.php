<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\ConnectionState;
use App\Gateway\SessionName;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\ServerStatus;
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
 * The service at a glance: version, sessions, servers, what needs the user, and the latest activity.
 */
final class OverviewTab implements Tab
{
    private const int SUMMARY_HEIGHT = 7;

    /** The calls keep at least two lines and their border. */
    private const int CALLS_MIN_HEIGHT = 4;

    private const int COLUMN_GAP = 3;

    private int $seen = -1;

    public function __construct(private readonly GatewayData $data) {}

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
        $servers = $this->data->servers;
        $types = array_count_values(array_column($servers, 'type'));
        $summary = implode("\n", [
            "Service   pid {$status['pid']}, since {$status['started_at']}",
            "Home      {$status['home']}",
            'Sessions  '.count($sessions).' open'.($sessions === [] ? '' : ': '.implode(', ', array_map(
                fn (array $session): string => SessionName::title($session).' ('.($session['profile'] ?? 'no profile').')',
                $sessions,
            ))),
            'Servers   '.count($servers).($types === [] ? '' : ': '.implode(', ', array_map(fn (int|string $type, int $count): string => "{$count} {$type}", array_keys($types), $types))),
            'Config    '.(($status['config']['problem'] ?? null) === null ? 'ok' : (string) $status['config']['problem']),
        ]);

        $needs = array_map(fn (array $login): string => "{$login['server']} needs a login            [l] log in", $status['logins_needed'] ?? []);

        $summaryPane = Theme::pane('mcp-gateway '.($status['version'] ?? ''), Theme::text($summary));
        $needsPane = Theme::pane('Needs you', Theme::text($needs === [] ? 'Nothing.' : implode("\n", $needs), $needs === [] ? Theme::muted() : Theme::notice()));
        $callsPane = Theme::pane('Recent calls', $this->recentCalls());
        $needsHeight = max(3, count($needs) + 2);

        // How many lines the servers take depends on the width, which is known only when the screen is drawn.
        return BufferWidget::new(function (BufferContext $context) use ($servers, $summaryPane, $needsPane, $callsPane, $needsHeight): void {
            $room = $context->area->height - self::SUMMARY_HEIGHT - $needsHeight - self::CALLS_MIN_HEIGHT - 2;
            $lines = $room < 1 ? [] : self::serverLines($servers, $context->area->width - 4, $room);
            $panes = [
                [Constraint::length(self::SUMMARY_HEIGHT), $summaryPane],
                [Constraint::length($needsHeight), $needsPane],
                ...($lines === [] ? [] : [[Constraint::length(count($lines) + 2), Theme::pane('Servers', ParagraphWidget::fromLines(...$lines))]]),
                [Constraint::min(self::CALLS_MIN_HEIGHT), $callsPane],
            ];
            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(...array_column($panes, 0))
                ->widgets(...array_column($panes, 1)));
        });
    }

    /**
     * Every server with its status, in as many columns as fit, problems first. With more servers than room, the last
     * line counts the rest by status.
     *
     * @param  list<array<string, mixed>>  $servers
     * @return list<Line>
     */
    private static function serverLines(array $servers, int $width, int $maxLines): array
    {
        if ($servers === []) {
            return [Line::fromSpan(Span::styled('No servers yet.', Theme::muted()))];
        }
        usort($servers, fn (array $a, array $b): int => self::urgency($a) <=> self::urgency($b));
        $labelWidth = max(array_map(fn (array $server): int => mb_strlen(ServerStatus::of($server)->label()), $servers));
        $nameWidth = max(array_map(fn (array $server): int => mb_strlen((string) $server['name']), $servers));
        $nameWidth = max(1, min($nameWidth, $width - $labelWidth - 4));
        $columns = max(1, intdiv($width + self::COLUMN_GAP, $nameWidth + $labelWidth + 4 + self::COLUMN_GAP));

        $fits = count($servers) <= $columns * $maxLines;
        $shown = $fits ? $servers : array_slice($servers, 0, $columns * ($maxLines - 1));
        $cells = array_map(fn (array $server): array => self::serverCell($server, $nameWidth, $labelWidth), $shown);
        $lines = array_map(fn (array $row): Line => Line::fromSpans(...array_merge(...$row)), array_chunk($cells, $columns));

        return $fits ? $lines : [...$lines, self::restLine(array_slice($servers, count($shown)), $shown === [])];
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
        $name = (string) $server['name'];
        $name = mb_strlen($name) > $nameWidth ? mb_substr($name, 0, $nameWidth - 1).'…' : $name;
        $labelStyle = self::labelStyle($status);
        $nameStyle = self::urgency($server) < 2 ? $labelStyle : Style::default();

        return [
            $status->marker(),
            Span::styled(' '.mb_str_pad($name, $nameWidth).'  ', $nameStyle),
            Span::styled(mb_str_pad($status->label(), $labelWidth + self::COLUMN_GAP), $labelStyle),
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

    /** The newest calls, as many as the pane has lines. */
    private function recentCalls(): Widget
    {
        $calls = $this->data->logs['calls'];

        return BufferWidget::new(function (BufferContext $context) use ($calls): void {
            $recent = array_slice(array_reverse($calls), 0, $context->area->height);
            $context->draw(Theme::text($recent === [] ? 'No calls yet.' : implode("\n", array_map(LogsTab::call(...), $recent))));
        });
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
        if ($this->seen !== $this->data->version) {
            $this->seen = $this->data->version;

            return TickResult::Redraw;
        }

        return TickResult::Idle;
    }
}
