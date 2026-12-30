<?php

declare(strict_types=1);

use App\Gateway\Tui\ApiBackend;
use App\Gateway\Tui\GatewayData;
use App\Gateway\Tui\GatewayScreen;
use App\Gateway\Tui\Tabs\ServersTab;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Color\AnsiColor;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeHttpUpstream;
use Tests\Support\FakeOAuthServer;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

/**
 * The screen as `mcp-gateway tui` builds it, on a real service, with the browser replaced by a list of links.
 *
 * @param  list<string>  $opened
 */
function screen(string $home, array &$opened): TabbedViewer
{
    $backend = new ApiBackend(Gateway::client($home, 'tui'), function (string $link) use (&$opened): void {
        $opened[] = $link;
    });

    return GatewayScreen::viewer($backend);
}

/** Ticks the screen until its text contains $needle (or the time is up); returns the text. */
function until(TabbedViewer $viewer, string $needle, float $seconds = 3.0): string
{
    $deadline = microtime(true) + $seconds;
    do {
        $viewer->tick();
        $text = Render::text($viewer->build(), 120, 40);
        if (str_contains($text, $needle)) {
            return $text;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);

    return $text;
}

function toTab(TabbedViewer $viewer, int $index): void
{
    Keys::press($viewer, KeyCode::Tab, $index);
}

beforeEach(function (): void {
    Gateway::serve($this->home);
    $this->opened = [];
});

it('shows the six agreed tabs and the service on the overview', function (): void {
    $viewer = screen($this->home, $this->opened);
    $text = until($viewer, 'Service');

    expect($text)->toContain('Overview')->toContain('Sessions')->toContain('Servers')->toContain('Profiles')->toContain('Secrets')->toContain('Logs')
        ->and($text)->toContain('pid')->toContain('Sessions  0 open');
});

it('adds a server through a form, and the change goes through the API', function (): void {
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    Keys::type($viewer, 'a');
    Keys::type($viewer, 'notes');
    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::type($viewer, '"'.PHP_BINARY.'" '.dirname(__DIR__, 3).'/Support/fake-upstream.php');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $text = until($viewer, 'notes');

    expect(Gateway::client($this->home)->call('server.list')['servers'][0])->toMatchArray(['name' => 'notes', 'type' => 'stdio', 'command' => PHP_BINARY])
        ->and($text)->toContain('notes')->toContain('stdio');
});

it('renames a server in its form', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'fake');
    Keys::type($viewer, 'e');
    Keys::type($viewer, '-dev');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $text = until($viewer, 'Saved fake-dev.');

    expect($text)->toContain('Saved fake-dev.')
        ->and($cli->call('server.list')['servers'])->toHaveCount(1)
        ->and($cli->call('server.list')['servers'][0])->toMatchArray(['name' => 'fake-dev', 'args' => fakeServer($this->home)['args']])
        ->and($cli->call('profile.list')['profiles'][0]['servers'])->toBe(['fake-dev']);
});

it('shows the service error under the form and keeps the form open', function (): void {
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    Keys::type($viewer, 'a');
    Keys::type($viewer, 'Bad Name');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $text = until($viewer, 'cannot be a server name');

    expect($text)->toContain('cannot be a server name')
        ->and(Gateway::client($this->home)->call('server.list')['servers'])->toBe([]);
});

it('shows a session within a second, and its calls as they run', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 1);
    until($viewer, 'No sessions');

    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $opened = microtime(true);
    $shown = until($viewer, 'claude-code', 3);
    $took = microtime(true) - $opened;
    $session->call('gateway_use', ['profile' => 'personal']);
    $session->call('fake__echo', ['text' => 'hi']);
    $calls = until($viewer, 'echo');

    expect($shown)->toContain('claude-code')
        ->and($took)->toBeLessThan(1.0)
        ->and($calls)->toContain('personal')->toMatch('/✓ fake\s+echo\s+\d+ ms · just now/u');
});

it('shows on the overview that a session works, and when it is done', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal', 'session_name' => 'Orders']);
    $viewer = screen($this->home, $this->opened);
    until($viewer, 'Orders');

    $session->send(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['name' => 'fake__slow', 'arguments' => ['seconds' => 2]]]);
    for ($look = 0; $look < 10; $look++) {
        $session->isRunning(); // Symfony writes the input only while it looks at the process
        usleep(5_000);
    }
    $working = until($viewer, '● Working');
    $counting = until($viewer, '0:01');
    $done = until($viewer, '○ Idle');

    expect($working)->toMatch('/● fake +slow +0:0\d/u')
        ->and($counting)->toContain('0:01')
        ->and($done)->toMatch('/✓ fake +slow +just now/u');
});

it('loads everything again after the service restarted', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $viewer = screen($this->home, $this->opened);
    $before = until($viewer, 'Sessions  1 open');

    Gateway::client($this->home)->call('service.stop');
    Gateway::waitFor(fn (): bool => ! $session->isRunning(), 5);
    Gateway::serve($this->home);
    $after = until($viewer, 'Sessions  0 open', 5);

    expect($before)->toContain('Sessions  1 open')->and($after)->toContain('Sessions  0 open')->toContain('No sessions.');
});

it('draws no control character that a server put in a message', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $worker = Gateway::client($this->home, 'worker');
    $version = $worker->call('config.get')['versions']['fake'];
    $worker->call('upstream.status', ['server' => 'fake', 'state' => 'failed', 'message' => "gone\e]0;x\x07\e[2J", 'version' => $version]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    $text = until($viewer, 'gone');

    expect($text)->toContain('gone')->not->toContain("\e")->not->toContain("\x07");
});

it('shows a new name within a second', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 1);
    until($viewer, ' · s-');

    $session->call('gateway_name', ['name' => 'Invoices']);
    $renamed = microtime(true);
    $text = until($viewer, 'Invoices');

    expect($text)->toContain('╭> Invoices')->not->toContain('no name yet')
        ->and(microtime(true) - $renamed)->toBeLessThan(1.0);
});

it('lists the cached tools of a server', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('tools.refresh', ['server' => 'fake']);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    $text = until($viewer, 'cached');

    expect($text)->toMatch('/Tools\s+\d+ cached/')->toMatch('/^.*│\s+echo\s*│?$/m')->toContain('slow')->toContain('pid');
});

it('aligns the servers and shows the connection of each in colour', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'a-server-with-a-long-name', 'type' => 'stdio', 'command' => '/nonexistent/server']);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', ['name' => 'crm', 'type' => 'http', 'url' => 'http://127.0.0.1:9/mcp', 'auth' => 'oauth']);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'not connected', 10);
    // Not just ' tools': the key hints say that too, before the check is done.
    $server = fn (): array => $cli->call('server.list')['servers'][1];
    $checked = Gateway::waitFor(fn (): bool => $server()['tools'] !== null, 10);
    $text = until($viewer, "{$server()['tools']} tools", 10);

    $rows = array_values(array_filter(explode("\n", $text), fn (string $line): bool => str_contains($line, '●')));
    $columns = array_map(fn (string $row): int|false => mb_strpos($row, str_contains($row, 'crm') ? 'http' : 'stdio'), $rows);
    $colors = [];
    $tab = new ServersTab($data = new GatewayData(new ApiBackend(Gateway::client($this->home, 'tui')), new StatusMessage));
    $data->tick();
    foreach (array_keys($data->servers) as $index) {
        $colors[] = (fn (): mixed => $this->marker($index)->style->fg)->call($tab);
    }

    expect($checked)->toBeTrue()
        ->and($rows)->toHaveCount(3)
        ->and(array_unique($columns))->toHaveCount(1)
        ->and($text)->toContain('Status   not connected')->toContain('⚠ login')
        ->and($colors)->toBe([AnsiColor::LightRed, AnsiColor::LightGreen, AnsiColor::LightYellow]);
});

it('checks servers only when a tab with their status is shown, and follows a secret set elsewhere', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 1);
    until($viewer, 'never there', 0.5);
    $unseen = $cli->call('server.list')['servers'][0]['connection'];

    toTab($viewer, 1);
    $missing = until($viewer, 'needs a login or secret', 10);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $after = until($viewer, 'Status   connected', 10);

    expect($unseen)->toBeNull()
        ->and($missing)->toContain('needs a login or secret')
        ->and($after)->toContain('Status   connected');
});

it('closes a session after asking', function (): void {
    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 1);
    until($viewer, 'claude-code');

    Keys::type($viewer, 'x');
    $asked = Render::text($viewer->build(), 120, 40);
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);

    expect($asked)->toContain('Close session')
        ->and(Gateway::waitFor(fn (): bool => ! $session->isRunning(), 3))->toBeTrue();
});

it('toggles servers of a profile', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('server.add', fakeServer($this->home, 'other'));
    Gateway::client($this->home)->call('profile.add', ['name' => 'work', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 3);
    until($viewer, 'work');

    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, ' ');

    expect(Gateway::waitFor(fn (): bool => Gateway::client($this->home)->call('profile.list')['profiles'][0]['servers'] === ['fake', 'other'], 3))->toBeTrue();
});

it('shows how many servers a profile holds, their names only on the right', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('server.add', fakeServer($this->home, 'other'));
    Gateway::client($this->home)->call('profile.add', ['name' => 'a-long-profile-name', 'servers' => ['fake', 'other']]);
    Gateway::client($this->home)->call('profile.add', ['name' => 'work', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 3);
    $text = until($viewer, 'work');

    expect($text)->toMatch('/a-long-profile-name  2 servers/')
        ->and($text)->toMatch('/work {17}1 server\s/')
        ->and(substr_count($text, 'other'))->toBe(1)
        ->and($text)->toContain('[x] other');
});

it('draws a profile named with digits only', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('profile.add', ['name' => '123', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 3);

    expect(until($viewer, '123'))->toMatch('/123  1 server\s/')
        ->and(Gateway::client($this->home)->call('profile.list')['profiles'][0]['name'])->toBe('123');
});

it('sets a secret typed hidden, and never draws its value', function (): void {
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 4);
    Keys::type($viewer, 's');
    Keys::type($viewer, 'search');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'tw_live_abc123');
    $typing = Render::text($viewer->build(), 120, 40);
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $listed = until($viewer, '…c123');

    expect($typing)->not->toContain('tw_live')
        ->and($listed)->toContain('search')->toContain('…c123')->not->toContain('tw_live')
        ->and(Gateway::client($this->home)->call('secret.list')['secrets'][0]['name'])->toBe('search');
});

it('logs in from the Servers tab: the browser opens and the state turns ok', function (): void {
    $oauth = new FakeOAuthServer;
    Gateway::client($this->home)->call('server.add', ['name' => 'crm', 'type' => 'http', 'url' => $oauth->url(), 'auth' => 'oauth']);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'crm');

    Keys::type($viewer, 'l');
    expect($this->opened)->toHaveCount(1);
    $oauth->browse($this->opened[0]);
    $text = until($viewer, 'oauth: ok', 5);

    expect($text)->toContain('oauth: ok');
});

it('shows the logs live', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    Gateway::client($this->home)->call('profile.add', ['name' => 'personal', 'servers' => ['fake']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 5);
    until($viewer, 'Calls');

    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'personal', 'session_name' => 'Orders']);
    $session->call('fake__pid');
    $text = until($viewer, 'pid');

    expect($text)->toContain('fake')->toContain('pid')->toContain('ok')
        ->and($text)->toMatch('/^.*\d\d:\d\d:\d\d\s+Orders\s+\S+\s+personal\s*│/m')
        ->and($text)->toMatch('/│\s+fake\s+pid\s+ok\s+\d+ ms\s*│/')
        ->and($text)->toContain('"tool": "pid"');
});

it('checks the servers on the overview', function (): void {
    Gateway::client($this->home)->call('server.add', fakeServer($this->home));
    $viewer = screen($this->home, $this->opened);

    expect(until($viewer, '● fake  connected', 10))->toContain('● fake  connected');
});

it('puts a server in a group, and keeps it chosen where it goes', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', [...fakeServer($this->home, 'first'), 'group' => 'dev']);
    $cli->call('server.add', [...fakeServer($this->home, 'second'), 'group' => 'dev']);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'second');

    Keys::type($viewer, 'g');
    $form = Render::text($viewer->build(), 120, 40);
    Keys::press($viewer, KeyCode::Backspace, 3);
    Keys::type($viewer, 'production');
    Keys::press($viewer, KeyCode::Enter);
    $text = until($viewer, 'Group    production');

    expect($form)->toContain('Group of first')->toContain('Groups now: dev')
        ->and($text)->toMatch('/│ dev .*  ● second .*│ production .*> ● first /su')
        ->and(array_column($cli->call('server.list')['servers'], 'group', 'name'))->toBe(['first' => 'production', 'second' => 'dev']);

    toTab($viewer, 1);
    expect(until($viewer, 'Profiles'))->toContain('Profile');
});

it('shows the groups in a profile, and toggles the server it points at', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home, 'loose'));
    $cli->call('server.add', [...fakeServer($this->home, 'bus'), 'group' => 'dev']);
    $cli->call('profile.add', ['name' => 'work', 'servers' => ['loose']]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 3);
    $text = until($viewer, '[x] loose');
    Keys::press($viewer, KeyCode::Right);
    Keys::type($viewer, ' ');

    expect($text)->toMatch('/dev .*\[ \] bus .*no group .*\[x\] loose/su')
        ->and(Gateway::waitFor(fn (): bool => $cli->call('profile.list')['profiles'][0]['servers'] === ['loose', 'bus'], 3))->toBeTrue();
});

it('keeps in the form of a server what it does not show', function (): void {
    $cli = Gateway::client($this->home);
    $crm = ['type' => 'http', 'group' => 'dev', 'url' => 'http://127.0.0.1:9/mcp', 'auth' => ['oauth' => ['client_id' => 'abc', 'scopes' => 'x']], 'tools' => ['except' => ['c', 'd']], 'timeout' => 9.0];
    $cli->call('server.add', ['name' => 'crm', ...$crm]);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'crm');
    Keys::type($viewer, 'e');
    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::type($viewer, '2');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    until($viewer, 'Saved crm.');

    expect(Yaml::parseFile($this->home.'/config.yaml')['servers']['crm'])->toEqual([...$crm, 'url' => 'http://127.0.0.1:9/mcp2']);
});

it('saves an untouched form without changing a thing', function (array $server): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'same', ...$server]);
    $config = fn (): array => Yaml::parseFile($this->home.'/config.yaml')['servers']['same'];
    $before = $config();
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, 'same');
    Keys::type($viewer, 'e');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(until($viewer, 'Saved same.'))->toContain('Saved same.')
        ->and($config())->toEqual($before);
})->with([
    'quotes and empty arguments' => [['type' => 'stdio', 'command' => '/nonexistent/x', 'args' => ['-c', 'echo "hi there" done', '', '{"a": 1}'], 'env' => ['A' => 'b']]],
    'no tool allowed' => [['type' => 'stdio', 'command' => '/nonexistent/x', 'tools' => ['only' => []]]],
    'two headers' => [['type' => 'http', 'url' => 'http://127.0.0.1:9/mcp', 'auth' => ['headers' => ['X-Key' => 'secret:a', 'X-Org' => 'secret:b']]]],
]);

it('keeps the parts of a command line that is changed, and a renamed server chosen', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'a', 'type' => 'stdio', 'command' => '/nonexistent/x', 'args' => ['say "hi"', '', 'b"c'], 'group' => 'dev']);
    $cli->call('server.add', ['name' => 'b', 'type' => 'stdio', 'command' => '/nonexistent/x', 'group' => 'dev']);
    $viewer = screen($this->home, $this->opened);
    toTab($viewer, 2);
    until($viewer, '● b');
    Keys::type($viewer, 'e');
    Keys::type($viewer, '2');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'x');
    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::type($viewer, ' more');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $text = until($viewer, '> ● a2');

    expect($text)->toContain('> ● a2')->toContain('Group    devx')
        ->and(array_column($cli->call('server.list')['servers'], 'args', 'name')['a2'])->toBe(['say "hi"', '', 'b"c', 'more']);
});
