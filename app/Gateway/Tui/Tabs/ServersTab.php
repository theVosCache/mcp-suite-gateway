<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use TheVosCache\McpSuite\Tui\Form;

/**
 * The upstream servers: add, change, remove, refresh tools, log in and out.
 */
final class ServersTab extends ListTab
{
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

    protected function items(): array
    {
        return array_map(fn (array $server): string => sprintf(
            '%-12s %-5s %-7s %s',
            $server['name'],
            $server['type'],
            $server['auth'] === 'none' ? '' : $server['auth'],
            ($server['login'] ?? null) === 'needed' ? '⚠ login' : ($server['tools'] === null ? '' : "{$server['tools']} tools"),
        ), $this->data->servers);
    }

    protected function detail(): string
    {
        $server = $this->current();

        $lines = array_filter([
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
        $this->openForm($form, fn (Form $form): bool => $this->change($server === null ? 'server.add' : 'server.update', self::fromForm($form), "Saved {$form->value('name')}."));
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
