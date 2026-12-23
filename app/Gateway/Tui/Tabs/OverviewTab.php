<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\Tui\GatewayData;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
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
                fn (array $session): string => ($session['client'] ?? '?').' ('.($session['profile'] ?? 'no profile').')',
                $sessions,
            ))),
            'Servers   '.count($servers).($types === [] ? '' : ': '.implode(', ', array_map(fn (int|string $type, int $count): string => "{$count} {$type}", array_keys($types), $types))),
            'Config    '.(($status['config']['problem'] ?? null) === null ? 'ok' : (string) $status['config']['problem']),
        ]);

        $needs = array_map(fn (array $login): string => "{$login['server']} needs a login            [l] log in", $status['logins_needed'] ?? []);

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(7), Constraint::length(max(3, count($needs) + 2)), Constraint::min(4))
            ->widgets(
                Theme::pane('mcp-gateway '.($status['version'] ?? ''), Theme::text($summary)),
                Theme::pane('Needs you', Theme::text($needs === [] ? 'Nothing.' : implode("\n", $needs), $needs === [] ? Theme::muted() : Theme::notice())),
                Theme::pane('Recent calls', $this->recentCalls()),
            );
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
