<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tests\Support\FakeHttpUpstream;
use Tests\Support\FakeOAuthServer;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;
use TheVosCache\McpSuite\Service\Server\ServiceError;

beforeEach(fn () => Gateway::serve($this->home));

/**
 * @return array{state: string, message: string|null, at: string|null}|null
 */
function connectionOf(string $home, string $name): ?array
{
    return array_column(Gateway::client($home)->call('server.list')['servers'], 'connection', 'name')[$name];
}

function waitForState(string $home, string $name, string $state): bool
{
    return Gateway::waitFor(fn (): bool => (connectionOf($home, $name)['state'] ?? null) === $state, 10);
}

it('checks the servers nothing is known of: connected, a login or secret needed, or not there', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $oauth = new FakeOAuthServer;
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.add', ['name' => 'gone', 'type' => 'stdio', 'command' => '/nonexistent/server']);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('server.add', ['name' => 'crm', 'type' => 'http', 'url' => $oauth->url(), 'auth' => 'oauth']);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'wrong-token-9999']);
    $before = connectionOf($this->home, 'fake');

    $checking = $cli->call('server.check')['checking'];

    expect($before)->toBeNull()
        ->and($checking)->toBe(['fake', 'gone', 'web'])
        ->and(waitForState($this->home, 'fake', 'connected'))->toBeTrue()
        ->and(waitForState($this->home, 'gone', 'failed'))->toBeTrue()
        ->and(waitForState($this->home, 'web', 'login'))->toBeTrue()
        ->and(connectionOf($this->home, 'web')['message'])->toContain('refused the token')->not->toContain('wrong-token')
        ->and(connectionOf($this->home, 'crm')['state'])->toBe('login')
        ->and($cli->call('server.check')['checking'])->toBe([]);
});

it('forgets what it saw when the secret or the configuration of a server changes', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $web = ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']];
    $cli->call('server.add', $web);
    $cli->call('server.check');
    $missing = waitForState($this->home, 'web', 'login');

    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $afterSecret = connectionOf($this->home, 'web');
    $cli->call('server.check');
    $connected = waitForState($this->home, 'web', 'connected');
    $cli->call('server.update', [...$web, 'timeout' => 9]);

    expect($missing)->toBeTrue()
        ->and($afterSecret)->toBeNull()
        ->and($connected)->toBeTrue()
        ->and(connectionOf($this->home, 'web'))->toBeNull();
});

it('follows what a session sees, and recovers after a good call', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web']]);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'web']);
    $used = connectionOf($this->home, 'web')['state'];

    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'wrong-token-9999']);
    $session->call('web__echo', ['text' => 'x']);
    $refused = connectionOf($this->home, 'web')['state'];
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session->call('web__echo', ['text' => 'x']);

    expect($used)->toBe('connected')
        ->and($refused)->toBe('login')
        ->and(connectionOf($this->home, 'web')['state'])->toBe('connected');
});

/**
 * A stdio server that starts but never answers.
 *
 * @return array<string, mixed>
 */
function silentServer(string $home, ?float $timeout = null): array
{
    return array_filter(['name' => 'silent', 'type' => 'stdio', 'command' => PHP_BINARY, 'args' => ['-r', 'sleep(120);', '--', "--marker={$home}/silent"], 'timeout' => $timeout]);
}

it('gives up on a server that never answers, and stops its process', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', silentServer($this->home, 1.0));
    $cli->call('server.check');

    expect(waitForState($this->home, 'silent', 'failed'))->toBeTrue()
        ->and(connectionOf($this->home, 'silent')['message'])->toContain('Timed out')
        ->and(Gateway::waitFor(fn (): bool => fakeProcesses($this->home, 'silent') === 0, 3))->toBeTrue();
});

it('stops a running check when its server changes, and when the service stops', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', silentServer($this->home));
    $cli->call('server.check');
    $started = Gateway::waitFor(fn (): bool => fakeProcesses($this->home, 'silent') > 0, 5);
    $cli->call('server.update', [...silentServer($this->home), 'timeout' => 50]);
    $stopped = Gateway::waitFor(fn (): bool => fakeProcesses($this->home, 'silent') === 0, 3);
    $state = connectionOf($this->home, 'silent');

    $cli->call('server.check');
    $again = Gateway::waitFor(fn (): bool => fakeProcesses($this->home, 'silent') > 0, 5);
    $cli->call('service.stop');

    expect($started)->toBeTrue()
        ->and($stopped)->toBeTrue()
        ->and($state)->toBeNull()
        ->and($again)->toBeTrue()
        ->and(Gateway::waitFor(fn (): bool => fakeProcesses($this->home, 'silent') === 0, 3))->toBeTrue();
});

it('ignores a report made with an older configuration or secret, or of an unknown server', function (): void {
    $cli = Gateway::client($this->home);
    $worker = Gateway::client($this->home, 'worker');
    $web = ['name' => 'web', 'type' => 'http', 'url' => 'http://127.0.0.1:9/mcp', 'auth' => ['bearer' => 'secret:web-token']];
    $report = function (?array $version) use ($worker): ?string {
        $worker->call('upstream.status', ['server' => 'web', 'state' => 'connected', 'version' => $version]);

        return connectionOf($this->home, 'web')['state'] ?? null;
    };
    $cli->call('server.add', $web);
    $first = $worker->call('config.get')['versions']['web'];
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'a-secret-1234']);
    $oldSecret = $report($first);
    $second = $worker->call('token.get', ['server' => 'web'])['version'];
    $current = $report($second);
    $cli->call('server.remove', ['name' => 'web']);
    $worker->call('upstream.status', ['server' => 'web', 'state' => 'connected', 'version' => $second]);
    $cli->call('server.add', $web);

    expect($oldSecret)->toBeNull()
        ->and($current)->toBe('connected')
        ->and(connectionOf($this->home, 'web'))->toBeNull()
        ->and($report($second))->toBeNull()
        ->and($report($worker->call('config.get')['versions']['web']))->toBe('connected');
});

it('does not let a session with the old configuration turn a changed server green', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $web = ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']];
    $cli->call('server.add', $web);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web']]);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'web']);

    $cli->call('server.update', [...$web, 'url' => 'http://127.0.0.1:9/mcp']);
    $session->call('web__echo', ['text' => 'still the old server']);

    expect(connectionOf($this->home, 'web'))->toBeNull();
});

it('keeps what a server wrote to stderr out of its status', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'loud', 'type' => 'stdio', 'command' => PHP_BINARY, 'args' => ['-r', 'fwrite(STDERR, strrev("yek-ymmud")); exit(1);']]);
    $cli->call('server.check');

    expect(waitForState($this->home, 'loud', 'failed'))->toBeTrue()
        ->and(connectionOf($this->home, 'loud')['message'])->toContain('could not be reached')->not->toContain('dummy-key');
});

it('stays connected after one slow tool', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', [...fakeServer($this->home), 'timeout' => 1]);
    $cli->call('profile.add', ['name' => 'p', 'servers' => ['fake']]);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'p']);
    $slow = $session->call('fake__slow', ['seconds' => 3]);

    expect($slow['isError'])->toBeTrue()
        ->and(connectionOf($this->home, 'fake')['state'])->toBe('connected');
});

it('stays connected after one slow tool over HTTP, and says it was slow', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token'], 'timeout' => 1]);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web']]);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'web']);
    $slow = $session->call('web__slow', ['seconds' => 2]);

    expect($slow['content'][0]['text'])->toBe('web did not answer within 1 s; the call was stopped.')
        ->and(connectionOf($this->home, 'web')['state'])->toBe('connected');
});

it('turns yellow when a session finds its secret forgotten', function (): void {
    $http = new FakeHttpUpstream('right-token-1234');
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $http->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web']]);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'web']);
    $cli->call('secret.forget', ['name' => 'web-token']);
    $session->call('web__echo', ['text' => 'x']);

    expect(connectionOf($this->home, 'web'))->toMatchArray(['state' => 'login'])
        ->and(connectionOf($this->home, 'web')['message'])->toContain('is not set');
});

it('stops the check of an HTTP server that hangs with the service', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $name = 'hang-'.bin2hex(random_bytes(4));
    $workers = function () use ($name): int {
        $pgrep = new Process(['pgrep', '-f', "refresh={$name}"]);
        $pgrep->run();

        return count(array_filter(explode("\n", trim($pgrep->getOutput()))));
    };
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => $name, 'type' => 'http', 'url' => 'http://'.stream_socket_get_name($listener, false).'/mcp']);
    $cli->call('server.check');
    // The worker is connected, so its request hangs now.
    $connection = stream_socket_accept($listener, 5);
    $before = $workers();
    $cli->call('service.stop');

    expect($connection)->not->toBeFalse()
        ->and($before)->toBeGreaterThan(0)
        ->and(Gateway::waitFor(fn (): bool => $workers() === 0, 3))->toBeTrue();
});

it('follows an OAuth login and logout', function (): void {
    $oauth = new FakeOAuthServer;
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'crm', 'type' => 'http', 'url' => $oauth->url(), 'auth' => 'oauth']);
    $before = connectionOf($this->home, 'crm')['state'];
    $oauth->browse($cli->call('login.start', ['server' => 'crm'])['link']);
    $loggedIn = connectionOf($this->home, 'crm');
    $cli->call('server.check');
    $connected = waitForState($this->home, 'crm', 'connected');
    $cli->call('logout', ['server' => 'crm']);

    expect($before)->toBe('login')
        ->and($loggedIn)->toBeNull()
        ->and($connected)->toBeTrue()
        ->and(connectionOf($this->home, 'crm')['state'])->toBe('login');
});

it('keeps what it saw when only the group of a server changes', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('server.add', fakeServer($this->home));
    $cli->call('server.check');
    $connected = waitForState($this->home, 'fake', 'connected');
    $cli->call('server.group', ['name' => 'fake', 'group' => 'dev']);

    expect($connected)->toBeTrue()
        ->and(connectionOf($this->home, 'fake')['state'])->toBe('connected')
        ->and($cli->call('server.list')['servers'][0]['group'])->toBe('dev')
        ->and(fn () => $cli->call('server.group', ['name' => 'fake', 'group' => ['dev']]))->toThrow(ServiceError::class);
});
