<?php

declare(strict_types=1);

use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\Tabs\ProfilesTab;
use App\Gateway\Tui\Tabs\ServersTab;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use Tests\Support\FakeBackend;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Testing\Render;

/**
 * @param  array<string, string|null>  $groups  server name => group
 * @return list<array<string, mixed>>
 */
function listedServers(array $groups): array
{
    return array_map(fn (string $name, ?string $group): array => [
        'name' => $name, 'type' => 'stdio', 'command' => 'x', 'args' => [], 'auth' => 'none', 'tools' => null, 'group' => $group, 'connection' => ['state' => 'connected', 'at' => gmdate('Y-m-d\TH:i:s\Z')],
    ], array_keys($groups), $groups);
}

it('keeps every chosen server on screen in a list that is longer and wider than the pane', function (int $width): void {
    $names = array_map(fn (int $number): string => "a-server-with-a-long-name-{$number}", range(10, 29));
    $tab = new ServersTab(new GatewayData(new FakeBackend([], listedServers(array_combine($names, array_map(fn (int $index): string => 'group '.intdiv($index, 5), range(10, 29))))), new StatusMessage));
    $tab->tick();
    $hidden = [];
    foreach ($names as $name) {
        if (preg_match('/> ● '.mb_substr($name, 0, 10).'/u', Render::text($tab->build(), $width, 12)) !== 1) {
            $hidden[] = $name;
        }
        $tab->handle(CodedKeyEvent::new(KeyCode::Down));
    }

    expect($hidden)->toBe([])
        ->and(Render::text($tab->build(), 160, 12))->toContain('> ● a-server-with-a-long-name-29');
})->with([60, 80, 100, 120]);

it('keeps pointing at the same server of a profile when the groups change', function (): void {
    $backend = new class([], listedServers(['a' => null, 'b' => null, 'c' => null])) extends FakeBackend
    {
        public function call(string $method, array $params = []): array
        {
            return $method === 'profile.list' ? ['profiles' => [['name' => 'work', 'servers' => ['a', 'b']]]] : parent::call($method, $params);
        }
    };
    $tab = new ProfilesTab(new GatewayData($backend, new StatusMessage));
    $tab->tick();
    $tab->handle(CodedKeyEvent::new(KeyCode::Right));
    $tab->handle(CodedKeyEvent::new(KeyCode::Down));
    $backend->servers = listedServers(['a' => null, 'b' => null, 'c' => 'dev']);
    $backend->events = [['event' => 'config.changed']];
    $tab->tick();
    $tab->handle(CharKeyEvent::new(' '));

    expect(array_values(array_filter($backend->called, fn (array $call): bool => $call[0] === 'profile.update'))[0][1]['servers'])->toBe(['a']);
});
