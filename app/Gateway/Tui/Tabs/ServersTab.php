<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\ConnectionState;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The upstream servers: add, change, remove, refresh tools, log in and out.
 */
final class ServersTab extends ListTab
{
    /** How often, at most, a screen where nothing happens is drawn again to see whether this tab is on it. */
    private const float LOOK_SECONDS = 5.0;

    private bool $shown = false;

    private float $nextLook = 0.0;

    public function title(): string
    {
        return 'Servers';
    }

    protected function listTitle(): string
    {
        return 'Servers';
    }

    protected function detailTitle(): string
    {
        return (string) ($this->current()['name'] ?? 'Server');
    }

    protected function empty(): string
    {
        return 'No servers yet: a adds one.';
    }

    protected function listWidth(): int
    {
        return 50;
    }

    protected function items(): array
    {
        $servers = $this->data->servers;
        $auth = fn (array $server): string => $server['auth'] === 'none' ? '' : (string) $server['auth'];
        $name = max([0, ...array_map(fn (array $server): int => mb_strlen((string) $server['name']), $servers)]);
        $authWidth = max([0, ...array_map(fn (array $server): int => mb_strlen($auth($server)), $servers)]);

        return array_map(fn (array $server): string => implode('  ', [
            mb_str_pad((string) $server['name'], $name),
            sprintf('%-5s', $server['type']),
            mb_str_pad($auth($server), $authWidth),
            match (true) {
                self::state($server) === 'login' => '⚠ login',
                $server['tools'] === null => '',
                default => sprintf('%3d tools', $server['tools']),
            },
        ]), $servers);
    }

    /** Red: not connected; yellow: there, but it needs a login or secret; green: connected; grey: not known (yet). */
    protected function marker(int $index): Span
    {
        $color = match (self::state($this->data->servers[$index] ?? [])) {
            'connected' => AnsiColor::LightGreen,
            'login' => AnsiColor::LightYellow,
            'failed' => AnsiColor::LightRed,
            default => AnsiColor::DarkGray,
        };

        return Span::styled('●', Style::default()->fg($color));
    }

    /** Only the tab on screen is built, while every tab ticks: so this says the user looks at the servers. */
    public function build(): Widget
    {
        $this->shown = true;

        return parent::build();
    }

    /** While the user looks: servers nothing is known of are tried, and now and then those that were not there. */
    public function tick(): TickResult
    {
        $result = parent::tick();
        $due = array_filter($this->data->servers, self::isDue(...)) !== [];
        if ($due && $this->shown) {
            $this->data->checkServers();
        } elseif ($due && microtime(true) >= $this->nextLook) {
            // Nothing is drawn while nothing happens: draw once, and the next tick knows whether this tab is shown.
            $this->nextLook = microtime(true) + self::LOOK_SECONDS;
            $result = TickResult::Redraw;
        }
        $this->shown = false;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function isDue(array $server): bool
    {
        return match (self::state($server)) {
            null => true,
            'failed' => time() - (int) strtotime((string) $server['connection']['at']) >= ConnectionState::RETRY_SECONDS,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function state(array $server): ?string
    {
        return $server['connection']['state'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function status(array $server): string
    {
        $at = isset($server['connection']['at']) ? ' ('.substr((string) $server['connection']['at'], 11, 8).')' : '';
        $message = isset($server['connection']['message']) ? "\n{$server['connection']['message']}" : '';

        return match (self::state($server)) {
            'connected' => "connected{$at}",
            'login' => "needs a login or secret{$at}{$message}",
            'failed' => "not connected{$at}{$message}",
            'checking' => 'checking…',
            default => 'not checked yet',
        };
    }

    protected function detail(): string
    {
        $server = $this->current();

        $lines = array_filter([
            'Status   '.self::status($server),
            "Type     {$server['type']}",
            $server['type'] === 'stdio' ? 'Runs     '.trim($server['command'].' '.implode(' ', $server['args'])) : "URL      {$server['url']}",
            'Auth     '.$server['auth'].($server['auth'] === 'oauth' ? ': '.($server['login'] ?? '?') : ''),
            ($server['secrets'] ?? []) === [] ? null : 'Secrets  '.implode(', ', $server['secrets']),
            'Tools    '.($server['tools'] === null ? 'not cached yet (t)' : "{$server['tools']} cached"),
        ]);

        return implode("\n", [...$lines, ...array_map(fn (string $tool): string => "  {$tool}", $server['tool_names'] ?? [])]);
    }

    protected function keys(): string
    {
        return '↑↓ choose · a add · e change · d remove (asks) · t refresh tools · l log in · o log out';
    }

    protected function key(string $char): void
    {
        $server = $this->current();
        $name = (string) ($server['name'] ?? '');
        match ($char) {
            'a' => $this->serverForm(null),
            'e' => $server === [] ? null : $this->serverForm($server),
            'd' => $server === [] ? null : $this->ask('Remove server', "Remove {$name}? It leaves its profiles too.", 'Remove', function () use ($name): void {
                $this->data->act('server.remove', ['name' => $name], "Removed {$name}.");
            }),
            't' => $server === [] ? null : $this->data->act('tools.refresh', ['server' => $name], "Refreshed the tools of {$name}."),
            'l' => $server === [] ? null : $this->login($name),
            'o' => $server === [] ? null : $this->data->act('logout', ['server' => $name], "Logged out of {$name}."),
            default => null,
        };
    }

    private function login(string $name): void
    {
        $answer = $this->data->act('login.start', ['server' => $name], "Log in to {$name} in the browser; this tab shows when it is done.");
        if (is_string($answer['link'] ?? null)) {
            $this->data->openBrowser($answer['link']);
        }
    }

    /**
     * @param  array<string, mixed>|null  $server
     */
    private function serverForm(?array $server): void
    {
        $runs = $server === null ? '' : ($server['type'] === 'stdio'
            ? implode(' ', array_map(fn (string $part): string => str_contains($part, ' ') ? '"'.$part.'"' : $part, [$server['command'], ...$server['args']]))
            : $server['url']);
        $form = (new Form($server === null ? 'Add a server' : "Change {$server['name']}", 'Runs: the command and its arguments (quote a part with spaces), or the URL. Secret: the name of a secret in the token store (for headers: Header=name). Changing a server replaces all its settings.'))
            ->text('name', 'Name', (string) ($server['name'] ?? ''))
            ->choice('type', 'Type', ['stdio' => 'stdio', 'http' => 'http'], $server['type'] ?? 'stdio')
            ->text('runs', 'Runs', $runs)
            ->choice('auth', 'Auth (http)', ['none' => 'none', 'bearer' => 'bearer', 'headers' => 'headers', 'oauth' => 'oauth'], $server['auth'] ?? 'none')
            ->text('secret', 'Secret', (string) ($server['secrets'][0] ?? ''))
            ->choice('filter', 'Tool filter', ['none' => 'none', 'only' => 'only', 'except' => 'except'], 'none')
            ->text('tools', 'Tools (comma-separated)');
        $this->openForm($form, function (Form $form) use ($server): bool {
            $values = self::fromForm($form);
            $done = "Saved {$values['name']}.";
            if ($server === null) {
                return $this->change('server.add', $values, $done);
            }

            // The name in the form may be a new one: `name` says which server changes.
            return $this->change('server.update', [...$values, 'name' => $server['name'], ...($values['name'] === $server['name'] ? [] : ['new_name' => $values['name']])], $done);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function fromForm(Form $form): array
    {
        $server = ['name' => trim($form->value('name')), 'type' => $form->value('type')];
        if ($server['type'] === 'stdio') {
            $parts = array_values(array_filter(str_getcsv(trim($form->value('runs')), ' ', '"', ''), fn (?string $part): bool => $part !== null && $part !== ''));
            $server['command'] = (string) ($parts[0] ?? '');
            $server['args'] = array_slice($parts, 1);
        } else {
            $server['url'] = trim($form->value('runs'));
            $secret = trim($form->value('secret'));
            $server += match ($form->value('auth')) {
                'oauth' => ['auth' => 'oauth'],
                'bearer' => ['auth' => ['bearer' => 'secret:'.$secret]],
                'headers' => ['auth' => ['headers' => [explode('=', $secret, 2)[0] => 'secret:'.(explode('=', $secret, 2)[1] ?? '')]]],
                default => [],
            };
        }
        $tools = array_values(array_filter(array_map(trim(...), explode(',', $form->value('tools')))));
        if ($form->value('filter') !== 'none' && $tools !== []) {
            $server['tools'] = [$form->value('filter') => $tools];
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->data->servers[$this->selected] ?? [];
    }
}
