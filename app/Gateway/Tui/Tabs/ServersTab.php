<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\ConnectionState;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\ServerChecks;
use App\Gateway\Tui\ServerGroups;
use App\Gateway\Tui\ServerStatus;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The upstream servers: add, change, remove, refresh tools, log in and out.
 */
final class ServersTab extends ListTab
{
    /** The name of the chosen server: a change of its group moves it to another place in the list. */
    private ?string $chosen = null;

    private readonly ServerChecks $checks;

    public function __construct(GatewayData $data)
    {
        parent::__construct($data);
        $this->checks = new ServerChecks($data);
    }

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
                ServerStatus::of($server)->state === ConnectionState::Login => '⚠ login',
                $server['tools'] === null => '',
                default => sprintf('%3d tools', $server['tools']),
            },
        ]), $servers);
    }

    protected function marker(int $index): Span
    {
        return ServerStatus::of($this->data->servers[$index] ?? [])->marker();
    }

    protected function heading(int $index): ?string
    {
        return ServerGroups::heading($this->data->servers, $index);
    }

    public function build(): Widget
    {
        $this->checks->shown();

        return parent::build();
    }

    public function handle(object $event): void
    {
        $before = $this->selected;
        parent::handle($event);
        // Only when the user went to another one: a saved new name is not in the list yet, the next tick finds it.
        if ($this->selected !== $before) {
            $this->chosen = $this->current()['name'] ?? null;
        }
    }

    public function tick(): TickResult
    {
        $result = parent::tick();
        $index = array_search($this->chosen, array_column($this->data->servers, 'name'), true);
        $this->selected = $index === false ? $this->selected : $index;
        $this->chosen = $this->current()['name'] ?? null;

        return $this->checks->tick() ? TickResult::Redraw : $result;
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function status(array $server): string
    {
        $at = isset($server['connection']['at']) ? ' ('.substr((string) $server['connection']['at'], 11, 8).')' : '';
        $message = isset($server['connection']['message']) ? "\n{$server['connection']['message']}" : '';

        $status = ServerStatus::of($server);

        return $status->label().match ($status->state) {
            ConnectionState::Connected => $at,
            ConnectionState::Login, ConnectionState::Failed => $at.$message,
            default => '',
        };
    }

    protected function detail(): string
    {
        $server = $this->current();

        $lines = array_filter([
            'Status   '.self::status($server),
            isset($server['group']) ? "Group    {$server['group']}" : null,
            "Type     {$server['type']}",
            $server['type'] === 'stdio' ? 'Runs     '.trim($server['command'].' '.implode(' ', $server['args'])) : "URL      {$server['url']}",
            'Auth     '.$server['auth'].($server['auth'] === 'oauth' ? ': '.($server['login'] ?? '?') : ''),
            isset($server['filter']) ? 'Filter   '.array_key_first($server['filter']).' '.(implode(', ', $server['filter'][array_key_first($server['filter'])]) ?: '(no tool)') : null,
            ($server['secrets'] ?? []) === [] ? null : 'Secrets  '.implode(', ', $server['secrets']),
            'Tools    '.($server['tools'] === null ? 'not cached yet (t)' : "{$server['tools']} cached"),
        ]);

        return implode("\n", [...$lines, ...array_map(fn (string $tool): string => "  {$tool}", $server['tool_names'] ?? [])]);
    }

    protected function keys(): string
    {
        return '↑↓ choose · a add · e change · g group · d remove (asks) · t refresh tools · l log in · o log out';
    }

    protected function key(string $char): void
    {
        $server = $this->current();
        $name = (string) ($server['name'] ?? '');
        match ($char) {
            'a' => $this->serverForm(null),
            'e' => $server === [] ? null : $this->serverForm($server),
            'g' => $server === [] ? null : $this->groupForm($server),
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
     * @param  array<string, mixed>  $server
     */
    private function groupForm(array $server): void
    {
        $groups = ServerGroups::names($this->data->servers);
        $form = (new Form("Group of {$server['name']}", 'Servers in a group are shown together, such as dev and production. Empty: no group.'
            .($groups === [] ? '' : "\n\nGroups now: ".implode(', ', $groups))))
            ->text('group', 'Group', (string) ($server['group'] ?? ''));
        $this->openForm($form, fn (Form $form): bool => $this->change('server.group', ['name' => $server['name'], 'group' => trim($form->value('group'))], "Saved {$server['name']}."));
    }

    /**
     * @param  array<string, mixed>|null  $server
     */
    private function serverForm(?array $server): void
    {
        $runs = $server === null ? '' : ($server['type'] === 'stdio'
            ? self::commandLine([$server['command'], ...$server['args']])
            : $server['url']);
        $filter = array_key_first($server['filter'] ?? []) ?? 'none';
        $form = (new Form($server === null ? 'Add a server' : "Change {$server['name']}", 'Runs: the command and its arguments (quote a part with spaces), or the URL. Secret: the name of a secret in the token store (for headers: Header=name). What this form does not show stays as it is, but another Auth or Secret replaces all headers.'))
            ->text('name', 'Name', (string) ($server['name'] ?? ''))
            ->text('group', 'Group (may be empty)', (string) ($server['group'] ?? ''))
            ->choice('type', 'Type', ['stdio' => 'stdio', 'http' => 'http'], $server['type'] ?? 'stdio')
            ->text('runs', 'Runs', $runs)
            ->choice('auth', 'Auth (http)', ['none' => 'none', 'bearer' => 'bearer', 'headers' => 'headers', 'oauth' => 'oauth'], $server['auth'] ?? 'none')
            ->text('secret', 'Secret', (string) ($server['secrets'][0] ?? ''))
            ->choice('filter', 'Tool filter', ['none' => 'none', 'only' => 'only', 'except' => 'except'], $filter)
            ->text('tools', 'Tools (comma-separated)', implode(', ', $server['filter'][$filter] ?? []));
        [$auth, $secret] = [$form->value('auth'), $form->value('secret')];
        $this->openForm($form, function (Form $form) use ($server, $auth, $secret, $runs): bool {
            $values = self::fromForm($form);
            $done = "Saved {$values['name']}.";
            if ($server === null) {
                return $this->change('server.add', $values, $done);
            }

            // What the form does not show, or not whole (the login's client ID, a second header).
            $values['keep'] = ['env', 'timeout'];
            if ($form->value('auth') === $auth && ($auth === 'oauth' || $form->value('secret') === $secret)) {
                unset($values['auth']);
                $values['keep'][] = 'auth';
            }

            if ($form->value('type') === $server['type'] && $form->value('runs') === $runs) {
                unset($values['command'], $values['args'], $values['url']);
                $values['keep'] = [...$values['keep'], 'command', 'args', 'url'];
            }

            // The name in the form may be a new one: `name` says which server changes.
            $saved = $this->change('server.update', [...$values, 'name' => $server['name'], ...($values['name'] === $server['name'] ? [] : ['new_name' => $values['name']])], $done);
            if ($saved) {
                $this->chosen = $values['name'];
            }

            return $saved;
        });
    }

    /**
     * A command as one line; commandParts() takes it apart again. A quote inside quotes is written twice.
     *
     * @param  array<string>  $parts
     */
    private static function commandLine(array $parts): string
    {
        return implode(' ', array_map(
            fn (string $part): string => $part === '' || preg_match('/\s|^"/', $part) === 1 ? '"'.str_replace('"', '""', $part).'"' : $part,
            $parts,
        ));
    }

    /**
     * @return list<string>
     */
    private static function commandParts(string $line): array
    {
        preg_match_all('/"((?:[^"]|"")*)"(?=\s|$)|(\S+)/', $line, $matches, PREG_SET_ORDER);

        return array_map(fn (array $match): string => $match[2] ?? str_replace('""', '"', $match[1] ?? ''), $matches);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fromForm(Form $form): array
    {
        $server = ['name' => trim($form->value('name')), 'type' => $form->value('type'), 'group' => trim($form->value('group'))];
        if ($server['type'] === 'stdio') {
            $parts = self::commandParts($form->value('runs'));
            $server['command'] = $parts[0] ?? '';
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
        // "only" without a name is a filter too: no tool at all.
        if ($form->value('filter') === 'only' || $form->value('filter') === 'except' && $tools !== []) {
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
