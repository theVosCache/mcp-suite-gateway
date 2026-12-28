<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\SessionName;
use App\Gateway\Tui\Elapsed;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\LiveTimes;
use App\Gateway\Tui\SessionCard;
use App\Gateway\Tui\SessionCards;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The open sessions as cards, and all of the chosen one next to them; close one. The choice stays on the same session
 * when others open or close.
 */
final class SessionsTab extends ListTab
{
    private readonly LiveTimes $times;

    private ?string $chosen = null;

    /** The first session on screen, when they do not all fit. */
    private int $offset = 0;

    public function __construct(GatewayData $data)
    {
        parent::__construct($data);
        $this->times = new LiveTimes;
    }

    public function title(): string
    {
        return 'Sessions';
    }

    protected function listTitle(): string
    {
        return 'Sessions';
    }

    protected function detailTitle(): string
    {
        return $this->current() === [] ? 'Session' : SessionName::title($this->current());
    }

    protected function empty(): string
    {
        return 'No sessions. A session opens when Claude Code or Codex starts `mcp-gateway mcp`.';
    }

    protected function items(): array
    {
        return array_map(SessionName::title(...), $this->data->sessions);
    }

    public function build(): Widget
    {
        $this->follow();
        $this->times->drawn($this->data->sessions, $this->data->now());

        return parent::build();
    }

    public function handle(object $event): void
    {
        $this->follow();
        parent::handle($event);
        $this->chosen = $this->current()['id'] ?? null;
    }

    public function tick(): TickResult
    {
        $result = parent::tick();

        return $this->times->isDue($this->data->sessions, $this->data->now()) ? TickResult::Redraw : $result;
    }

    protected function listPane(): Widget
    {
        if ($this->data->sessions === []) {
            return parent::listPane();
        }

        return BufferWidget::new(function (BufferContext $context): void {
            $this->offset = SessionCards::drawList($context, $this->data->sessions, $this->selected, $this->offset, $this->data->now());
        });
    }

    protected function detailPane(): Widget
    {
        $session = $this->current();
        if ($session === []) {
            return parent::detailPane();
        }

        return BufferWidget::new(function (BufferContext $context) use ($session): void {
            $width = $context->area->width - 4;
            $lines = array_merge(...array_map(fn (string $line): array => self::wrapped($line, $width), explode("\n", $this->detail())));
            $context->draw(Theme::pane(SessionCard::cut($this->detailTitle(), $width), ParagraphWidget::fromLines(
                ...$lines,
                ...[Line::fromString('')],
                ...SessionCard::calls($session, $width, $context->area->height - 2 - count($lines) - 1, $this->data->now(), true),
            )));
        });
    }

    protected function detail(): string
    {
        $session = $this->current();

        return implode("\n", array_filter([
            'Session    '.$session['id'],
            'Client     '.($session['client'] ?? '?').(($session['client_pid'] ?? null) === null ? '' : " (pid {$session['client_pid']})"),
            'Folder     '.($session['folder'] ?? 'not known'),
            'Profile    '.($session['profile'] ?? 'none picked'),
            ($session['allow'] ?? null) === null ? null : 'Allowed    '.implode(', ', $session['allow']),
            'Connected  '.(($session['connected'] ?? []) === [] ? 'nothing yet' : implode(', ', $session['connected'])),
            'Opened     '.Elapsed::ago((string) $session['started_at'], $this->data->now()),
            'Calls      '.SessionCard::counts($session),
        ], is_string(...)));
    }

    protected function keys(): string
    {
        return '↑↓ choose · x close the session (asks first)';
    }

    protected function key(string $char): void
    {
        $session = $this->current();
        if ($char === 'x' && $session !== []) {
            $id = (string) $session['id'];
            $title = SessionName::title($session);
            $this->ask('Close session', "Close session {$title}? Its worker and its upstream processes stop; the client loses its connection.", 'Close', function () use ($id, $title): void {
                $this->data->act('session.close', ['session' => $id], "Closed session {$title}.");
            });
        }
    }

    /** Chooses the same session again when the list changed; when it is gone, the one that came in its place. */
    private function follow(): void
    {
        $ids = array_column($this->data->sessions, 'id');
        $index = array_search($this->chosen, $ids, true);
        $this->selected = $index === false ? min($this->selected, max(0, count($ids) - 1)) : $index;
        $this->chosen = $ids[$this->selected] ?? null;
    }

    /**
     * A line with a label of eleven columns; what does not fit goes on under the value.
     *
     * @return list<Line>
     */
    private static function wrapped(string $line, int $width): array
    {
        $parts = mb_str_split(mb_substr($line, 11), max(1, $width - 11));

        return array_map(
            fn (string $part, int $index): Line => Line::fromString(($index === 0 ? mb_substr($line, 0, 11) : str_repeat(' ', 11)).$part),
            $parts,
            array_keys($parts),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->data->sessions[$this->selected] ?? [];
    }
}
