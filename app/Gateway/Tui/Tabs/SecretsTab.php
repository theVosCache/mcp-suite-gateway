<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use TheVosCache\McpSuite\Tui\Form;

/**
 * The secrets: names, when they were set, the last four characters. A value is typed hidden and never drawn.
 */
final class SecretsTab extends ListTab
{
    public function title(): string
    {
        return 'Secrets';
    }

    protected function listTitle(): string
    {
        return 'Secrets';
    }

    protected function detailTitle(): string
    {
        return (string) ($this->current()['name'] ?? 'Secret');
    }

    protected function empty(): string
    {
        return 'No secrets yet: s sets one.';
    }

    protected function items(): array
    {
        return array_map(fn (array $secret): string => sprintf('%-14s %-8s %s', $secret['name'], $secret['last4'] ?? '-', $secret['readable'] ? '' : 'unreadable'), $this->data->secrets);
    }

    protected function detail(): string
    {
        $secret = $this->current();
        $usedBy = array_column(array_filter($this->data->servers, fn (array $server): bool => in_array($secret['name'], $server['secrets'] ?? [], true)), 'name');

        return implode("\n", [
            "Set at   {$secret['set_at']}",
            'Ends in  '.($secret['last4'] ?? '-'),
            'Used by  '.($usedBy === [] ? 'no server' : implode(', ', $usedBy)),
            $secret['readable'] ? '' : 'It cannot be read with the current key: set it again.',
        ]);
    }

    protected function keys(): string
    {
        return '↑↓ choose · s set (typed hidden) · f forget (asks)';
    }

    protected function key(string $char): void
    {
        if ($char === 's') {
            $form = (new Form('Set a secret', 'The value is kept encrypted in the token store; it is never shown again.'))
                ->text('name', 'Name', (string) ($this->current()['name'] ?? ''))
                ->secret('value', 'Value');
            $this->openForm($form, function (Form $form): bool {
                $saved = $this->change('secret.set', ['name' => trim($form->value('name')), 'value' => $form->value('value')], "Set {$form->value('name')}.");
                $form->clearSecrets();

                return $saved;
            });
        }
        $secret = $this->current();
        if ($char === 'f' && $secret !== []) {
            $name = (string) $secret['name'];
            $this->ask('Forget secret', "Forget the secret {$name}? Servers that use it stop working until it is set again.", 'Forget', function () use ($name): void {
                $this->data->act('secret.forget', ['name' => $name], "Forgot {$name}.");
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->data->secrets[$this->selected] ?? [];
    }
}
