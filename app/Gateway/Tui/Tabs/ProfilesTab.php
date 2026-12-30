<?php

declare(strict_types=1);

namespace App\Gateway\Tui\Tabs;

use App\Gateway\Tui\ServerGroups;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The profiles: add, remove, and which servers each holds (→ to the servers, space toggles one).
 */
final class ProfilesTab extends ListTab
{
    private bool $inServers = false;

    private int $server = 0;

    /** The name of the server pointed at: a change of a group moves it to another place in the list. */
    private ?string $pointed = null;

    public function title(): string
    {
        return 'Profiles';
    }

    protected function listTitle(): string
    {
        return 'Profiles';
    }

    protected function detailTitle(): string
    {
        return ($this->current()['name'] === '' ? 'Profile' : $this->current()['name']).($this->inServers ? ' (space toggles)' : '');
    }

    protected function empty(): string
    {
        return 'No profiles yet: a adds one.';
    }

    protected function items(): array
    {
        $profiles = $this->data->profiles;
        $width = max([0, ...array_map(fn (array $profile): int => mb_strlen($profile['name']), $profiles)]);

        return array_map(function (array $profile) use ($width): string {
            $count = count($profile['servers']);

            return mb_str_pad($profile['name'], $width)."  {$count} ".($count === 1 ? 'server' : 'servers');
        }, $profiles);
    }

    protected function detail(): string
    {
        $profile = $this->current();
        $lines = [];
        foreach (array_column($this->data->servers, 'name') as $index => $name) {
            $heading = ServerGroups::heading($this->data->servers, $index);
            if ($heading !== null) {
                $lines[] = $heading;
            }
            $mark = in_array($name, $profile['servers'], true) ? '[x]' : '[ ]';
            $lines[] = ($this->inServers && $index === $this->server ? '> ' : '  ')."{$mark} {$name}";
        }

        return $lines === [] ? 'No servers yet.' : implode("\n", $lines);
    }

    protected function keys(): string
    {
        return $this->inServers
            ? '↑↓ choose a server · space toggle it · ← back to the profiles'
            : '↑↓ choose · → its servers · a add · d remove (asks)';
    }

    public function handle(object $event): void
    {
        if ($this->inServers && ! $this->isEditing() && $event instanceof CodedKeyEvent) {
            $count = count($this->data->servers);
            match ($event->code) {
                KeyCode::Up => $this->server = max(0, $this->server - 1),
                KeyCode::Down => $this->server = min(max(0, $count - 1), $this->server + 1),
                KeyCode::Left => $this->inServers = false,
                default => null,
            };
            $this->pointed = $this->data->servers[$this->server]['name'] ?? null;

            return;
        }
        parent::handle($event);
    }

    public function tick(): TickResult
    {
        $result = parent::tick();
        $index = array_search($this->pointed, array_column($this->data->servers, 'name'), true);
        $this->server = $index === false ? min($this->server, max(0, count($this->data->servers) - 1)) : $index;
        $this->pointed = $this->data->servers[$this->server]['name'] ?? null;

        return $result;
    }

    protected function codedKey(KeyCode $code): void
    {
        if ($code === KeyCode::Right && $this->current()['name'] !== '' && $this->data->servers !== []) {
            $this->inServers = true;
            $this->server = 0;
            $this->pointed = $this->data->servers[0]['name'];
        }
    }

    protected function key(string $char): void
    {
        $profile = $this->current();
        if ($this->inServers && $char === ' ' && $profile['name'] !== '') {
            $name = (string) ($this->data->servers[$this->server]['name'] ?? '');
            $servers = in_array($name, $profile['servers'], true)
                ? array_values(array_diff($profile['servers'], [$name]))
                : [...$profile['servers'], $name];
            $this->data->act('profile.update', ['name' => $profile['name'], 'servers' => $servers], "Changed {$profile['name']}.");

            return;
        }
        if ($char === 'a') {
            $form = (new Form('Add a profile', 'A named set of servers a session picks with gateway_use. Servers: their names, comma-separated.'))
                ->text('name', 'Name')
                ->text('servers', 'Servers', implode(', ', array_column($this->data->servers, 'name')));
            $this->openForm($form, fn (Form $form): bool => $this->change('profile.add', [
                'name' => trim($form->value('name')),
                'servers' => array_values(array_filter(array_map(trim(...), explode(',', $form->value('servers'))))),
            ], "Added {$form->value('name')}."));
        }
        if ($char === 'd' && $profile['name'] !== '') {
            $name = $profile['name'];
            $this->ask('Remove profile', "Remove the profile {$name}? Its servers stay.", 'Remove', function () use ($name): void {
                $this->data->act('profile.remove', ['name' => $name], "Removed {$name}.");
            });
        }
    }

    /**
     * @return array{name: string, servers: list<string>}
     */
    private function current(): array
    {
        return $this->data->profiles[$this->selected] ?? ['name' => '', 'servers' => []];
    }
}
