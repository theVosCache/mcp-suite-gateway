<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\SessionName;

/**
 * The open sessions: client, profile, connected servers and their calls; close one.
 */
final class SessionsTab extends ListTab
{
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

    protected function listWidth(): int
    {
        return 40;
    }

    protected function items(): array
    {
        return array_map(fn (array $session): string => SessionName::title($session).'  '.($session['profile'] ?? '-'), $this->data->sessions);
    }

    protected function detail(): string
    {
        $session = $this->current();
        $calls = array_values(array_filter(
            array_map(fn (string $line): array => (array) json_decode($line, true), $this->data->logs['calls']),
            fn (array $call): bool => ($call['session'] ?? null) === $session['id'],
        ));

        return implode("\n", [
            'Session    '.$session['id'],
            'Folder     '.($session['folder'] ?? 'not known'),
            'Client     '.($session['client'] ?? '?').(($session['client_pid'] ?? null) === null ? '' : " (pid {$session['client_pid']})"),
            'Allowed    '.(($session['allow'] ?? null) === null ? 'all profiles' : implode(', ', $session['allow'])),
            'Profile    '.($session['profile'] ?? 'none picked'),
            'Connected  '.(($session['connected'] ?? []) === [] ? 'nothing yet' : implode(', ', $session['connected'])),
            'Started    '.$session['started_at'].'   Last call '.($session['last_call_at'] ?? '-'),
            'Calls',
            ...array_map(fn (array $call): string => sprintf('  %s %-14s %-20s %-5s %d ms', substr((string) $call['at'], 11, 8), $call['server'] ?? '?', $call['tool'], $call['ok'] ? 'ok' : 'error', $call['duration_ms']), array_slice(array_reverse($calls), 0, 12)),
        ]);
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
            $this->ask('Close session', 'Close session '.SessionName::title($session).'? Its worker and its upstream processes stop; the client loses its connection.', 'Close', function () use ($id): void {
                $this->data->act('session.close', ['session' => $id], "Closed session {$id}.");
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->data->sessions[$this->selected] ?? [];
    }
}
