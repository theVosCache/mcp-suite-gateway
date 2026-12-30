<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\Tui\GatewayData;
use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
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
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * A tab with a list on the left and the chosen item on the right, plus what most tabs need: a form (its error
 * shown under it, the form stays open), and a question before anything that removes something. Meant to be extended.
 */
abstract class ListTab implements Tab
{
    protected int $selected = 0;

    private int $seen = -1;

    private ?Form $form = null;

    /** @var (Closure(Form): bool)|null true when the form may close */
    private ?Closure $onSubmit = null;

    private string $formError = '';

    /** @var array{title: string, text: string, label: string, action: Closure(): void}|null */
    private ?array $question = null;

    private int $answer = 0;

    public function __construct(protected readonly GatewayData $data) {}

    /**
     * @return list<string> one entry per item; an entry may hold more lines ("\n")
     */
    abstract protected function items(): array;

    abstract protected function detail(): string;

    abstract protected function listTitle(): string;

    abstract protected function detailTitle(): string;

    /** The keys of this tab, for the status line. */
    abstract protected function keys(): string;

    protected function empty(): string
    {
        return 'Nothing here yet.';
    }

    /** A sign in front of an entry that keeps its own colour, also when the entry is chosen. */
    protected function marker(int $index): ?Span
    {
        return null;
    }

    /** A line above an entry, which is no entry itself. */
    protected function heading(int $index): ?string
    {
        return null;
    }

    /** How much of the width the list takes, in percent; the chosen item gets the rest. */
    protected function listWidth(): int
    {
        return 45;
    }

    /** A key that is not for the list itself. */
    protected function key(string $char): void {}

    /** A coded key (arrows other than up and down) that is not for the list itself. */
    protected function codedKey(KeyCode $code): void {}

    /**
     * @param  Closure(Form): bool  $onSubmit  returns true when the form may close
     */
    protected function openForm(Form $form, Closure $onSubmit): void
    {
        $this->form = $form;
        $this->onSubmit = $onSubmit;
        $this->formError = '';
    }

    /**
     * @param  Closure(): void  $action
     */
    protected function ask(string $title, string $text, string $label, Closure $action): void
    {
        $this->question = ['title' => $title, 'text' => $text, 'label' => $label, 'action' => $action];
        $this->answer = 0;
    }

    /**
     * Runs a change through the API; false (and the error under the form) when the service refused it.
     *
     * @param  array<string, mixed>  $params
     */
    protected function change(string $method, array $params, string $done): bool
    {
        $answer = $this->data->act($method, $params, $done);
        if ($answer === null) {
            $this->formError = (string) $this->data->message->text();

            return false;
        }

        return true;
    }

    public function handle(object $event): void
    {
        if ($this->form instanceof Form) {
            $result = $this->form->handle($event);
            if ($result === Form::CANCEL) {
                $this->form = null;
            } elseif ($result === Form::SUBMIT && $this->onSubmit instanceof Closure && ($this->onSubmit)($this->form)) {
                $this->form = null;
            }

            return;
        }
        if ($this->question !== null) {
            if ($event instanceof CodedKeyEvent && in_array($event->code, [KeyCode::Left, KeyCode::Right], true)) {
                $this->answer = 1 - $this->answer;
            } elseif ($event instanceof CodedKeyEvent && $event->code === KeyCode::Enter) {
                $action = $this->question['action'];
                $chosen = $this->answer === 1;
                $this->question = null;
                if ($chosen) {
                    $action();
                }
            } elseif ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
                $this->question = null;
            }

            return;
        }
        if ($event instanceof CodedKeyEvent) {
            match ($event->code) {
                KeyCode::Up => $this->selected = max(0, $this->selected - 1),
                KeyCode::Down => $this->selected = min(max(0, count($this->items()) - 1), $this->selected + 1),
                default => $this->codedKey($event->code),
            };

            return;
        }
        if ($event instanceof CharKeyEvent) {
            $this->key($event->char);
        }
    }

    public function build(): Widget
    {
        if ($this->form instanceof Form) {
            return GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::min(6), Constraint::length(3))
                ->widgets($this->form->build(), Theme::pane('Service', Theme::text($this->formError, Theme::danger())));
        }

        $this->selected = min($this->selected, max(0, count($this->items()) - 1));
        $main = GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage($this->listWidth()), Constraint::percentage(100 - $this->listWidth()))
            ->widgets($this->listPane(), $this->detailPane());

        return $this->question === null
            ? $main
            : Theme::overlay($main, $this->question['title'], $this->question['text']."\n\n".Theme::confirmButtons($this->answer, $this->question['label']));
    }

    /** The left side: a line (or more) per item, moved up when the chosen one would be below the pane. */
    protected function listPane(): Widget
    {
        $items = $this->items();
        if ($items === []) {
            return Theme::pane($this->listTitle(), ParagraphWidget::fromLines(Line::fromSpan(Span::styled($this->empty(), Theme::muted()))));
        }

        // A line is cut to the pane's width, known only when it is drawn: one that goes on in the next pushes others out.
        return BufferWidget::new(function (BufferContext $context) use ($items): void {
            $width = max(1, $context->area->width - 4);
            $entries = array_map(fn (string $item, int $index): array => [
                ...($this->heading($index) === null ? [] : [Line::fromSpan(Span::styled(self::cut($this->heading($index), $width), Theme::muted()))]),
                ...array_map(
                    fn (string $line, int $row): Line => $this->line($line, $index, $row, $width),
                    explode("\n", $item),
                    array_keys(explode("\n", $item)),
                ),
            ], $items, array_keys($items));
            $end = array_sum(array_map(count(...), array_slice($entries, 0, $this->selected + 1)));
            $lines = array_slice(array_merge(...$entries), max(0, $end - max(1, $context->area->height - 2)));
            $context->draw(Theme::pane($this->listTitle(), ParagraphWidget::fromLines(...$lines)));
        });
    }

    private static function cut(string $line, int $width): string
    {
        return mb_strimwidth(rtrim($line), 0, max(1, $width), '…', 'UTF-8');
    }

    /** The right side: the chosen item. */
    protected function detailPane(): Widget
    {
        return Theme::pane($this->detailTitle(), Theme::text($this->items() === [] ? '' : $this->detail()));
    }

    private function line(string $line, int $index, int $row, int $width): Line
    {
        $chosen = $index === $this->selected;
        $start = $chosen && $row === 0 ? '> ' : '  ';
        $marker = $this->marker($index);
        $style = $chosen ? Theme::highlight() : Style::default();
        if (! $marker instanceof Span) {
            return Line::fromSpan(Span::styled($start.self::cut($line, $width - 2), $style));
        }

        return Line::fromSpans(Span::styled($start, $style), $row === 0 ? $marker : Span::fromString(' '), Span::fromString(' '), Span::styled(self::cut($line, $width - 4), $style));
    }

    public function isEditing(): bool
    {
        return $this->form instanceof Form || $this->question !== null;
    }

    public function hint(): string
    {
        return match (true) {
            $this->form instanceof Form => $this->form->hint(),
            $this->question !== null => 'Left/Right choose, Enter confirms, Esc cancels.',
            default => $this->keys(),
        };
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
