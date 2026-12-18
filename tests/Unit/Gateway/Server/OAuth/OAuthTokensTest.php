<?php

declare(strict_types=1);

use App\Gateway\Server\Logs\RefreshLog;
use App\Gateway\Server\OAuth\LoginNeeded;
use App\Gateway\Server\OAuth\OAuthStore;
use App\Gateway\Server\OAuth\OAuthTokens;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;

function oauthStore(string $home): OAuthStore
{
    return new OAuthStore(new SecretStore($home.'/secrets.json', $home.'/secret.key'));
}

function loggedIn(string $home, int $expiresIn, string $refresh = 'refresh-1'): void
{
    oauthStore($home)->save('crm', [
        'issuer' => 'https://auth.example',
        'authorization_endpoint' => 'https://auth.example/authorize',
        'token_endpoint' => 'https://auth.example/token',
        'resource' => 'https://cc.example/mcp',
        'scope' => 'mcp',
        'client_id' => 'client-1',
        'client_secret' => null,
        'redirect_port' => 53123,
        'access_token' => 'access-1',
        'refresh_token' => $refresh,
        'expires_at' => time() + $expiresIn,
        'needs_login' => false,
    ]);
}

function tokens(string $home): OAuthTokens
{
    return new OAuthTokens(oauthStore($home), new RefreshLog($home.'/log/refresh.jsonl'));
}

it('hands out the access token while it is fresh, without asking the token endpoint', function (): void {
    loggedIn($this->home, 3600);
    Http::fake();

    expect(tokens($this->home)->token('crm'))->toBe('access-1');
    Http::assertNothingSent();
});

it('refreshes first when the token expires within a minute, and stores the rotated refresh token before handing out the new access token', function (): void {
    loggedIn($this->home, 30);
    Http::fake(['https://auth.example/token' => Http::response(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600, 'token_type' => 'Bearer'])]);

    $token = tokens($this->home)->token('crm');
    $stored = oauthStore($this->home)->get('crm');

    expect($token)->toBe('access-2')
        ->and($stored['refresh_token'])->toBe('refresh-2')
        ->and($stored['expires_at'])->toBeGreaterThan(time() + 3500);
    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'refresh-1'
        && $request['client_id'] === 'client-1'
        && $request['resource'] === 'https://cc.example/mcp');
});

it('keeps the old refresh token when the server does not rotate it', function (): void {
    loggedIn($this->home, 30);
    Http::fake(['*' => Http::response(['access_token' => 'access-2', 'expires_in' => 3600])]);

    tokens($this->home)->token('crm');

    expect(oauthStore($this->home)->get('crm')['refresh_token'])->toBe('refresh-1');
});

it('refreshes what expires within ten minutes when the timer runs, and logs it without a token', function (): void {
    loggedIn($this->home, 500);
    Http::fake(['*' => Http::response(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600])]);

    $refreshed = tokens($this->home)->refreshDue();
    $log = (string) file_get_contents($this->home.'/log/refresh.jsonl');

    expect($refreshed)->toBe(['crm'])
        ->and($log)->toContain('"server":"crm"')->toContain('"ok":true')
        ->and($log)->not->toContain('access-2')->not->toContain('refresh-2')->not->toContain('refresh-1');
});

it('leaves tokens that live longer than ten minutes alone', function (): void {
    loggedIn($this->home, 700);
    Http::fake();

    expect(tokens($this->home)->refreshDue())->toBe([]);
    Http::assertNothingSent();
});

it('marks the server as needing a login on invalid_grant, and never tries again by itself', function (): void {
    loggedIn($this->home, 30);
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
    $tokens = tokens($this->home);

    expect(fn () => $tokens->token('crm'))->toThrow(LoginNeeded::class, 'crm needs a new login')
        ->and(fn () => $tokens->token('crm'))->toThrow(LoginNeeded::class)
        ->and($tokens->refreshDue())->toBe([])
        ->and(oauthStore($this->home)->get('crm')['needs_login'])->toBeTrue();
    Http::assertSentCount(1);
});

it('refreshes once after a 401 with a token that looked valid', function (): void {
    loggedIn($this->home, 3600);
    Http::fake(['*' => Http::response(['access_token' => 'access-2', 'expires_in' => 3600])]);

    expect(tokens($this->home)->failed('crm', 'access-1'))->toBe('access-2');
    Http::assertSentCount(1);
});

it('does not refresh after a 401 when the token was refreshed since', function (): void {
    loggedIn($this->home, 3600);
    Http::fake();

    expect(tokens($this->home)->failed('crm', 'access-0'))->toBe('access-1');
    Http::assertNothingSent();
});

it('drops the tokens on logout, keeping the client registration', function (): void {
    loggedIn($this->home, 3600);

    tokens($this->home)->logout('crm');
    $stored = oauthStore($this->home)->get('crm');

    expect($stored['access_token'])->toBeNull()
        ->and($stored['refresh_token'])->toBeNull()
        ->and($stored['client_id'])->toBe('client-1')
        ->and(fn () => tokens($this->home)->token('crm'))->toThrow(LoginNeeded::class);
});

it('says a server was never logged in', function (): void {
    expect(fn () => tokens($this->home)->token('crm'))->toThrow(LoginNeeded::class, 'crm needs a login');
});
