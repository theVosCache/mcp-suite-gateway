<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use PhpTui\Term\KeyCode;

/**
 * The logs, live: calls (never arguments or results), refreshes, and the gateway's own log.
 */
final class LogsTab extends ListTab
{
    private const array KINDS = ['calls' => 'Calls', 'refresh' => 'Refreshes', 'gateway' => 'Gateway'];

    private string $kind = 'calls';

    public function title(): string
    {
        return 'Logs';
    }

    protected function listTitle(): string
    {
        return implode(' ─ ', array_map(fn (string $kind, string $label): string => $kind === $this->kind ? "[{$label}]" : $label, array_keys(self::KINDS), self::KINDS));
    }

    protected function detailTitle(): string
    {
        return 'Line';
    }

    protected function empty(): string
    {
        return 'Empty.';
    }

    protected function items(): array
    {
        $lines = array_reverse($this->data->logs[$this->kind]);

        return match ($this->kind) {
            'calls' => array_map(self::call(...), $lines),
            'refresh' => array_map(function (string $line): string {
                $entry = (array) json_decode($line, true);

                return sprintf('%s  %-10s %s', substr((string) ($entry['at'] ?? ''), 11, 8), $entry['server'] ?? '?', ($entry['ok'] ?? false) ? 'refreshed, until '.substr((string) ($entry['expires_at'] ?? ''), 11, 5) : 'failed: '.($entry['error'] ?? '?'));
            }, $lines),
            default => $lines,
        };
    }

    /** One line of the call log, for people. */
    public static function call(string $line): string
    {
        $call = (array) json_decode($line, true);

        return sprintf('%s  %-9s %-12s %-10s %-10s %-18s %-5s %d ms', substr((string) ($call['at'] ?? ''), 11, 8), $call['session'] ?? '', $call['client'] ?? '', $call['profile'] ?? '', $call['server'] ?? '', $call['tool'] ?? '', ($call['ok'] ?? false) ? 'ok' : 'error', $call['duration_ms'] ?? 0);
    }

    protected function detail(): string
    {
        return (string) (array_reverse($this->data->logs[$this->kind])[$this->selected] ?? '');
    }

    protected function keys(): string
    {
        return '←→ calls / refreshes / gateway · ↑↓ choose a line · new lines come in live';
    }

    protected function codedKey(KeyCode $code): void
    {
        $kinds = array_keys(self::KINDS);
        $index = (int) array_search($this->kind, $kinds, true);
        if ($code === KeyCode::Right || $code === KeyCode::Left) {
            $this->kind = $kinds[($index + ($code === KeyCode::Right ? 1 : 2)) % 3];
            $this->selected = 0;
        }
    }
}
