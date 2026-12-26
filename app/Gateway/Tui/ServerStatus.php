<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use App\Gateway\ConnectionState;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Span;

/**
 * How the last contact with a server went, in the words and colours every tab uses. No state means nothing is known
 * of it yet (such as a stdio server no session has started), which is not a problem.
 */
final readonly class ServerStatus
{
    private function __construct(public ?ConnectionState $state) {}

    /**
     * @param  array<string, mixed>  $server  as server.list gives it
     */
    public static function of(array $server): self
    {
        return new self(ConnectionState::tryFrom((string) ($server['connection']['state'] ?? '')));
    }

    public function label(): string
    {
        return match ($this->state) {
            ConnectionState::Connected => 'connected',
            ConnectionState::Login => 'needs a login or secret',
            ConnectionState::Failed => 'not connected',
            ConnectionState::Checking => 'checking…',
            null => 'not checked yet',
        };
    }

    /** Red: not connected; yellow: there, but it needs a login or secret; green: connected; grey: not known (yet). */
    public function marker(): Span
    {
        $color = match ($this->state) {
            ConnectionState::Connected => AnsiColor::LightGreen,
            ConnectionState::Login => AnsiColor::LightYellow,
            ConnectionState::Failed => AnsiColor::LightRed,
            default => AnsiColor::DarkGray,
        };

        return Span::styled('●', Style::default()->fg($color));
    }
}
