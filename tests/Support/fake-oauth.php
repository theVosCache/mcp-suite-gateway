<?php

declare(strict_types=1);

/*
 * A fake OAuth-protected MCP server for the tests, run with `php -S 127.0.0.1:<port> fake-oauth.php`. FAKE_OAUTH_DIR
 * holds its state (state.json) and its request log (requests.jsonl); FAKE_OAUTH_EXPIRES is the access tokens'
 * lifetime in seconds. It plays every part of the MCP authorization flow:
 *   /.well-known/oauth-protected-resource...   resource metadata
 *   /.well-known/oauth-authorization-server     authorization server metadata
 *   /register                                    dynamic client registration (a public client)
 *   /authorize                                   redirects at once to redirect_uri with a code (no login page)
 *   /token                                       authorization_code (PKCE checked) and refresh_token (rotated;
 *                                                a used one gives invalid_grant)
 *   /mcp                                         the fake upstream, for a valid access token only
 *   /control/revoke                              makes every refresh token invalid
 */

define('FAKE_UPSTREAM_LIBRARY', true);
require __DIR__.'/fake-upstream.php';

$dir = (string) getenv('FAKE_OAUTH_DIR');
$expires = (int) (getenv('FAKE_OAUTH_EXPIRES') ?: 3600);
$base = 'http://'.$_SERVER['HTTP_HOST'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$lock = fopen($dir.'/state.lock', 'c');
flock($lock, LOCK_EX);
$state = is_file($dir.'/state.json') ? json_decode((string) file_get_contents($dir.'/state.json'), true) : ['codes' => [], 'access' => [], 'refresh' => [], 'n' => 0];
$save = function () use (&$state, $dir): void {
    file_put_contents($dir.'/state.json', json_encode($state));
};
parse_str((string) file_get_contents('php://input'), $form);
file_put_contents($dir.'/requests.jsonl', json_encode(['path' => $path, 'grant_type' => $form['grant_type'] ?? null])."\n", FILE_APPEND);

$json = function (int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
};

if (str_starts_with($path, '/.well-known/oauth-protected-resource')) {
    $json(200, ['resource' => $base.'/mcp', 'authorization_servers' => [$base], 'scopes_supported' => ['mcp']]);
} elseif ($path === '/.well-known/oauth-authorization-server') {
    $json(200, [
        'issuer' => $base,
        'authorization_endpoint' => $base.'/authorize',
        'token_endpoint' => $base.'/token',
        'registration_endpoint' => $base.'/register',
        'code_challenge_methods_supported' => ['S256'],
        'response_types_supported' => ['code'],
    ]);
} elseif ($path === '/register') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $state['redirect_uris'] = $body['redirect_uris'] ?? [];
    $save();
    $json(201, ['client_id' => 'fake-client', 'token_endpoint_auth_method' => 'none']);
} elseif ($path === '/authorize') {
    $code = 'code-'.(++$state['n']);
    $state['codes'][$code] = ['challenge' => $_GET['code_challenge'] ?? '', 'redirect' => $_GET['redirect_uri'] ?? ''];
    $save();
    http_response_code(302);
    header('Location: '.$_GET['redirect_uri'].'?'.http_build_query(['code' => $code, 'state' => $_GET['state'] ?? '']));
} elseif ($path === '/token') {
    $issue = function () use (&$state, $expires, $save, $json): void {
        $n = ++$state['n'];
        $state['access']["access-{$n}"] = time() + $expires;
        $state['refresh']["refresh-{$n}"] = true;
        $save();
        $json(200, ['access_token' => "access-{$n}", 'refresh_token' => "refresh-{$n}", 'expires_in' => $expires, 'token_type' => 'Bearer', 'scope' => 'mcp']);
    };
    if (($form['grant_type'] ?? '') === 'authorization_code') {
        $code = $state['codes'][$form['code'] ?? ''] ?? null;
        $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) ($form['code_verifier'] ?? ''), true)), '+/', '-_'), '=');
        if ($code === null || ! hash_equals($code['challenge'], $challenge) || $code['redirect'] !== ($form['redirect_uri'] ?? '')) {
            $json(400, ['error' => 'invalid_grant']);
        } else {
            unset($state['codes'][$form['code']]);
            $issue();
        }
    } elseif (($form['grant_type'] ?? '') === 'refresh_token') {
        $token = (string) ($form['refresh_token'] ?? '');
        if (($state['refresh'][$token] ?? false) !== true) {
            $json(400, ['error' => 'invalid_grant']);
        } else {
            $state['refresh'][$token] = false; // rotated: a used one is refused
            $issue();
        }
    } else {
        $json(400, ['error' => 'unsupported_grant_type']);
    }
} elseif ($path === '/control/revoke') {
    $state['refresh'] = array_map(fn (): bool => false, $state['refresh']);
    $save();
    $json(200, ['revoked' => true]);
} elseif ($path === '/mcp') {
    $bearer = substr((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 7);
    $file = $dir.'/mcp-tokens.jsonl';
    file_put_contents($file, json_encode(['token_ok' => isset($state['access'][$bearer]) && $state['access'][$bearer] > time()])."\n", FILE_APPEND);
    if (! isset($state['access'][$bearer]) || $state['access'][$bearer] <= time()) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer resource_metadata="'.$base.'/.well-known/oauth-protected-resource/mcp"');
    } elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        http_response_code(204);
    } else {
        $msg = json_decode((string) file_get_contents('php://input'), true);
        if (! is_array($msg) || ! isset($msg['id'])) {
            http_response_code(202);
        } else {
            $out = [];
            fake_handle($msg, function (array $m) use (&$out): void {
                $out[] = $m;
            });
            header('Content-Type: application/json');
            echo json_encode(end($out), JSON_UNESCAPED_SLASHES);
        }
    }
} else {
    http_response_code(404);
}
flock($lock, LOCK_UN);
