<?php

declare(strict_types=1);

use App\Gateway\Server\OAuth\OAuthStore;
use Symfony\Component\Process\Process;
use Tests\Support\FakeOAuthServer;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;
use TheVosCache\McpSuite\Service\Server\ServiceError;

function logIn(string $home, string $server = 'cc'): void
{
    $cli = Gateway::client($home);
    $watcher = Gateway::client($home, 'tui');
    $watcher->call('subscribe', ['events' => ['login.done', 'login.failed']]);
    $link = $cli->call('login.start', ['server' => $server])['link'];
    $page = test()->oauth->browse($link);
    $event = $watcher->nextEvent(10);
    expect($page)->toContain('logged in')
        ->and($event)->toMatchArray(['event' => 'login.done', 'data' => ['server' => $server]]);
}

/** Makes the stored access token expire now (as if the computer slept). */
function expireNow(string $home, string $server = 'cc'): void
{
    $store = new OAuthStore(new SecretStore($home.'/secrets.json', $home.'/secret.key'));
    $state = $store->get($server);
    $store->save($server, [...$state, 'expires_at' => time() - 1]);
}

beforeEach(function (): void {
    $this->oauth = new FakeOAuthServer(3600);
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'cc', 'type' => 'http', 'url' => $this->oauth->url(), 'auth' => 'oauth']);
    $cli->call('profile.add', ['name' => 'ops', 'servers' => ['cc']]);
});

it('logs in through the browser and a loopback callback, then a session calls the server', function (): void {
    logIn($this->home);
    $status = Gateway::client($this->home)->call('login.status', ['server' => 'cc']);

    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'ops']);
    $echo = $session->call('cc__echo', ['text' => 'with oauth']);

    expect($status['state'])->toBe('ok')
        ->and($status['expires_at'])->toBeGreaterThan(time() + 3500)
        ->and($echo['content'][0]['text'])->toBe('with oauth');
});

it('refuses a callback with a wrong state', function (): void {
    $link = Gateway::client($this->home)->call('login.start', ['server' => 'cc'])['link'];
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $callback = $query['redirect_uri'].'?'.http_build_query(['code' => 'x', 'state' => 'not-the-state']);

    $page = (string) @file_get_contents($callback, false, stream_context_create(['http' => ['ignore_errors' => true]]));

    expect($page)->toContain('did not match')
        ->and(Gateway::client($this->home)->call('login.status', ['server' => 'cc'])['state'])->not->toBe('ok');
});

it('asks the token endpoint once when ten workers need a token the moment it expired', function (): void {
    logIn($this->home);
    expireNow($this->home);

    $script = 'require "'.dirname(__DIR__, 4).'/vendor/autoload.php"; $c = new TheVosCache\McpSuite\Service\Client\ServiceClient($argv[1], ["client" => "worker", "name" => "t", "session" => "s"], 1); echo $c->call("token.get", ["server" => "cc"])["token"];';
    $workers = [];
    for ($i = 0; $i < 10; $i++) {
        $workers[$i] = new Process([PHP_BINARY, '-r', $script, Gateway::socket($this->home)]);
        $workers[$i]->start();
    }
    $tokens = [];
    foreach ($workers as $worker) {
        $worker->wait();
        $tokens[] = $worker->getOutput();
    }

    expect($this->oauth->refreshes())->toBe(1)
        ->and(array_unique($tokens))->toHaveCount(1)
        ->and($tokens[0])->toStartWith('access-');
});

it('keeps refreshing with the rotated refresh token', function (): void {
    logIn($this->home);
    $worker = Gateway::client($this->home, 'worker', ['session' => 's']);

    expireNow($this->home);
    $first = $worker->call('token.get', ['server' => 'cc'])['token'];
    expireNow($this->home);
    $second = $worker->call('token.get', ['server' => 'cc'])['token'];

    expect($this->oauth->refreshes())->toBe(2)
        ->and($first)->not->toBe($second)
        ->and(Gateway::client($this->home)->call('login.status', ['server' => 'cc'])['state'])->toBe('ok');
});

it('says a new login is needed after invalid_grant, and does not try again', function (): void {
    logIn($this->home);
    $this->oauth->revoke();
    expireNow($this->home);
    $worker = Gateway::client($this->home, 'worker', ['session' => 's']);
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe', ['events' => ['login.needed']]);

    $error = null;
    try {
        $worker->call('token.get', ['server' => 'cc']);
    } catch (ServiceError $caught) {
        $error = $caught;
    }
    try {
        $worker->call('token.get', ['server' => 'cc']);
    } catch (ServiceError) {
    }
    $status = Gateway::client($this->home)->call('status');

    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'ops']);
    $call = $session->call('gateway_call', ['server' => 'cc', 'tool' => 'echo', 'arguments' => ['text' => 'x']]);
    $gatewayStatus = $session->text('gateway_status');

    expect($error?->errorCode)->toBe('login_needed')
        ->and($error?->getMessage())->toBe('cc needs a new login: run `mcp-gateway login cc`, or call gateway_login.')
        ->and($error?->data['server'] ?? null)->toBe('cc')
        ->and($this->oauth->refreshes())->toBe(1)
        ->and($watcher->nextEvent(5))->toMatchArray(['event' => 'login.needed', 'data' => ['server' => 'cc']])
        ->and($status['logins_needed'])->toBe([['server' => 'cc', 'link' => null]])
        ->and($call['isError'])->toBeTrue()
        ->and($call['content'][0]['text'])->toContain('cc needs a new login')
        ->and($gatewayStatus)->toContain('Logins needed: cc');
});

it('refreshes before expiry on its own timer, without any call', function (): void {
    $this->oauth = new FakeOAuthServer(4);
    $cli = Gateway::client($this->home);
    $cli->call('server.update', ['name' => 'cc', 'type' => 'http', 'url' => $this->oauth->url(), 'auth' => 'oauth']);
    logIn($this->home);

    // The fake counts the request when it arrives; the gateway logs the refresh after the answer.
    $logged = Gateway::waitFor(fn (): bool => str_contains((string) @file_get_contents($this->home.'/log/refresh.jsonl'), '"server":"cc","ok":true'), 6);

    expect($logged)->toBeTrue()
        ->and($this->oauth->refreshes())->toBeGreaterThanOrEqual(1);
});

it('logs in from a session with gateway_login', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'ops']);

    $before = $session->call('gateway_call', ['server' => 'cc', 'tool' => 'echo', 'arguments' => ['text' => 'x']]);
    $login = $session->text('gateway_login', ['server' => 'cc']);
    preg_match('#(http://\S+/authorize\?\S+)#', $login, $match);
    $this->oauth->browse($match[1]);
    Gateway::waitFor(fn (): bool => Gateway::client($this->home)->call('login.status', ['server' => 'cc'])['state'] === 'ok', 10);
    $after = $session->call('cc__echo', ['text' => 'logged in now']);

    expect($before['content'][0]['text'])->toContain('cc needs a login')
        ->and($login)->toContain('Open this link')
        ->and($after['content'][array_key_last($after['content'])]['text'])->toBe('logged in now');
});

it('drops the tokens on logout; the next call says a login is needed', function (): void {
    logIn($this->home);

    $logout = Gateway::cli($this->home, ['logout', 'cc']);
    $error = null;
    try {
        Gateway::client($this->home, 'worker', ['session' => 's'])->call('token.get', ['server' => 'cc']);
    } catch (ServiceError $caught) {
        $error = $caught;
    }

    expect($logout->getExitCode())->toBe(0)
        ->and($error?->errorCode)->toBe('login_needed');
});

it('never shows a token in a log, an event or a management answer', function (): void {
    $watcher = Gateway::client($this->home, 'tui');
    $watcher->call('subscribe');
    logIn($this->home);
    expireNow($this->home);
    Gateway::client($this->home, 'worker', ['session' => 's'])->call('token.get', ['server' => 'cc']);

    $seen = json_encode([
        Gateway::client($this->home)->call('status'),
        Gateway::client($this->home)->call('server.list'),
        Gateway::client($this->home)->call('secret.list'),
        Gateway::client($this->home)->call('login.status', ['server' => 'cc']),
    ]);
    while (($event = $watcher->nextEvent(0.5)) !== null) {
        $seen .= json_encode($event);
    }
    foreach (glob($this->home.'/log/*') ?: [] as $file) {
        $seen .= file_get_contents($file);
    }

    expect($seen)->not->toMatch('/(access|refresh)-\d+/')
        ->and($seen)->not->toContain('code-1');
});

it('keeps the login of a renamed server, but not for another address', function (): void {
    logIn($this->home);
    $cli = Gateway::client($this->home);
    $crm = ['type' => 'http', 'url' => $this->oauth->url(), 'auth' => 'oauth'];
    $cli->call('server.update', [...$crm, 'name' => 'cc', 'new_name' => 'crm']);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->call('gateway_use', ['profile' => 'ops']);
    $echo = $session->call('crm__echo', ['text' => 'renamed']);
    $kept = $cli->call('login.status', ['server' => 'crm'])['state'];

    $cli->call('server.update', [...$crm, 'name' => 'crm', 'new_name' => 'other', 'url' => 'http://127.0.0.1:9/mcp']);
    $moved = $cli->call('login.status', ['server' => 'other'])['state'];
    $cli->call('server.update', [...$crm, 'name' => 'other']);
    $cli->call('login.start', ['server' => 'other']);

    expect($echo['content'][0]['text'])->toBe('renamed')
        ->and($kept)->toBe('ok')
        ->and($cli->call('login.status', ['server' => 'cc'])['state'])->toBe('needed')
        ->and($moved)->toBe('needed')
        ->and(fn () => $cli->call('server.update', [...$crm, 'name' => 'other', 'new_name' => 'again']))->toThrow('A login to other is running');
});
