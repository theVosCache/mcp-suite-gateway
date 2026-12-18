<?php

declare(strict_types=1);

use Tests\Support\FakeHttpUpstream;
use Tests\Support\GatewayProcesses as Gateway;
use Tests\Support\McpSession;

beforeEach(function (): void {
    $this->fake = new FakeHttpUpstream('right-token-1234');
    Gateway::serve($this->home);
    $cli = Gateway::client($this->home);
    $cli->call('server.add', ['name' => 'web', 'type' => 'http', 'url' => $this->fake->url, 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('server.add', ['name' => 'keyed', 'type' => 'http', 'url' => $this->fake->url, 'auth' => ['headers' => ['X-Api-Key' => 'secret:web-token']]]);
    $cli->call('server.add', ['name' => 'sse', 'type' => 'http', 'url' => $this->fake->url.'?sse=1', 'auth' => ['bearer' => 'secret:web-token']]);
    $cli->call('profile.add', ['name' => 'web', 'servers' => ['web', 'keyed', 'sse']]);
});

function webSession(string $home, array $capabilities = []): McpSession
{
    $session = new McpSession($home);
    $session->initialize('claude-code', $capabilities);

    return $session;
}

it('lists and calls an HTTP server with a bearer token from the store', function (): void {
    Gateway::client($this->home)->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = webSession($this->home);

    $session->call('gateway_use', ['profile' => 'web']);
    $names = array_column($session->tools(), 'name');
    $echo = $session->call('web__echo', ['text' => 'over http']);
    $keyed = $session->call('keyed__echo', ['text' => 'with a header']);

    expect($names)->toContain('web__echo', 'keyed__echo', 'sse__echo')
        ->and($echo)->toBe(['content' => [['type' => 'text', 'text' => 'over http']], 'structuredContent' => ['text' => 'over http'], '_meta' => ['fake/seen' => true]])
        ->and($keyed['content'][0]['text'])->toBe('with a header');
});

it('says plainly that the server refused the token, and uses a new secret at once', function (): void {
    $cli = Gateway::client($this->home);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = webSession($this->home);
    $session->call('gateway_use', ['profile' => 'web']);
    $session->call('web__echo', ['text' => 'first']);

    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'wrong-token-9999']);
    $refused = $session->call('web__echo', ['text' => 'x']);
    $cli->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $again = $session->call('web__echo', ['text' => 'again']);

    expect($refused['isError'])->toBeTrue()
        ->and($refused['content'][0]['text'])->toBe('web refused the token: set it again with `mcp-gateway secret:set web-token`.')
        ->and($again['content'][0]['text'])->toBe('again');
});

it('says which secret is missing', function (): void {
    Gateway::client($this->home)->call('secret.set', ['name' => 'other', 'value' => 'x']);
    $session = webSession($this->home);
    Gateway::client($this->home)->call('server.add', ['name' => 'nokey', 'type' => 'http', 'url' => $this->fake->url, 'auth' => ['bearer' => 'secret:missing']]);
    Gateway::client($this->home)->call('profile.add', ['name' => 'nokey', 'servers' => ['nokey']]);

    $use = $session->call('gateway_use', ['profile' => 'nokey']);
    $call = $session->call('gateway_call', ['server' => 'nokey', 'tool' => 'echo']);

    expect($use['content'][0]['text'])->toContain('The secret missing is not set: run `mcp-gateway secret:set missing`.')
        ->and($call['isError'])->toBeTrue()
        ->and($call['content'][0]['text'])->toContain('The secret missing is not set');
});

it('forwards an elicitation that comes in an SSE answer, and keeps working', function (): void {
    Gateway::client($this->home)->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = webSession($this->home, ['elicitation' => new stdClass]);
    $session->call('gateway_use', ['profile' => 'web']);

    $session->send(['jsonrpc' => '2.0', 'id' => 81, 'method' => 'tools/call', 'params' => ['name' => 'sse__elicit', 'arguments' => new stdClass]]);
    $request = $session->receive(10);
    while (($request['method'] ?? null) !== 'elicitation/create' && $request !== null) {
        $request = $session->receive(10);
    }
    $session->send(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['action' => 'decline']]);
    $answer = $session->receive(10);
    $after = $session->text('sse__echo', ['text' => 'still there']);

    expect($request['params']['message'])->toBe('Sure?')
        ->and($answer['id'])->toBe(81)
        ->and($answer['result']['content'][0]['text'])->toStartWith('client answered')
        ->and($after)->toBe('still there');
});

it('never puts a secret in the worker log or the call log', function (): void {
    Gateway::client($this->home)->call('secret.set', ['name' => 'web-token', 'value' => 'right-token-1234']);
    $session = webSession($this->home);
    $session->call('gateway_use', ['profile' => 'web']);
    $session->call('web__echo', ['text' => 'x']);
    $session->close();

    $logs = '';
    foreach (glob($this->home.'/log/*') ?: [] as $file) {
        $logs .= file_get_contents($file);
    }

    expect($logs)->not->toContain('right-token-1234');
});
