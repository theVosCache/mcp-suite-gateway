<?php

declare(strict_types=1);

namespace App\Gateway\Server\OAuth;

use App\Gateway\Server\Logs\RefreshLog;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The OAuth tokens of the service: hands out access tokens, refreshes them before they expire (the timer, decision 6
 * and 13: 10 minutes before), and after a 401. The service handles one request at a time, so a refresh is never run
 * twice for a server: a worker that asks during one gets its result. The rotated refresh token is stored before the
 * new access token is handed out. A refused refresh (invalid_grant) marks the server as needing a login; nothing
 * tries again until the user logs in.
 */
final readonly class OAuthTokens
{
    /** The timer refreshes this long before expiry (decision 13), or at half the token's life when that is shorter. */
    public const int REFRESH_BEFORE = 600;

    /** A token asked for this close to expiry is refreshed first, or at a quarter of its life when that is shorter. */
    public const int SAFETY = 60;

    /** A 401 within this many seconds after a refresh does not refresh again. */
    public const int RECENT = 30;

    public function __construct(private OAuthStore $store, private RefreshLog $log) {}

    /**
     * A valid access token (refreshed first when it expires within a minute).
     *
     * @throws LoginNeeded
     * @throws RuntimeException when the token endpoint cannot be reached
     */
    public function token(string $server): string
    {
        $state = $this->loggedIn($server);
        if ($state['expires_at'] !== null && (int) $state['expires_at'] - time() <= min(self::SAFETY, self::lifetime($state) / 4)) {
            $state = $this->refresh($server, $state);
        }

        return (string) $state['access_token'];
    }

    /**
     * After a 401: one refresh, unless the token was refreshed since the request used it.
     *
     * @throws LoginNeeded
     * @throws RuntimeException when the token endpoint cannot be reached
     */
    public function failed(string $server, ?string $used): string
    {
        $state = $this->loggedIn($server);
        if ($used !== null && ! hash_equals((string) $state['access_token'], $used)) {
            return (string) $state['access_token'];
        }
        $last = is_string($state['last_refresh'] ?? null) ? strtotime($state['last_refresh']) : false;
        if ($used === null && $last !== false && time() - $last < self::RECENT) {
            return (string) $state['access_token'];
        }

        return (string) $this->refresh($server, $state)['access_token'];
    }

    /**
     * Refreshes every logged-in server whose token expires within ten minutes (or has expired: after the computer
     * slept). One server at a time.
     *
     * @param  (Closure(string): void)|null  $needed  told about a server whose refresh was refused
     * @return list<string> the servers refreshed
     */
    public function refreshDue(?Closure $needed = null): array
    {
        $refreshed = [];
        foreach ($this->store->servers() as $server) {
            $state = $this->store->get($server);
            if ($state === null || ($state['needs_login'] ?? false) === true || ! is_string($state['refresh_token'] ?? null)) {
                continue;
            }
            if ($state['expires_at'] === null || (int) $state['expires_at'] - time() > min(self::REFRESH_BEFORE, self::lifetime($state) / 2)) {
                continue;
            }
            try {
                $this->refresh($server, $state);
                $refreshed[] = $server;
            } catch (LoginNeeded) {
                if ($needed instanceof Closure) {
                    $needed($server);
                }
            } catch (RuntimeException) {
                // the token endpoint could not be reached: logged, tried again on the next tick
            }
        }

        return $refreshed;
    }

    public function logout(string $server): void
    {
        $state = $this->store->get($server);
        if ($state === null) {
            return;
        }
        $this->store->save($server, [...$state, 'access_token' => null, 'refresh_token' => null, 'expires_at' => null, 'needs_login' => true]);
    }

    /**
     * @return array{state: string, expires_at: int|null, last_refresh: string|null}
     */
    public function status(string $server): array
    {
        $state = $this->store->get($server);

        return [
            'state' => match (true) {
                $state === null || ! is_string($state['access_token'] ?? null) => 'needed',
                ($state['needs_login'] ?? false) === true => 'needed',
                default => 'ok',
            },
            'expires_at' => isset($state['expires_at']) ? (int) $state['expires_at'] : null,
            'last_refresh' => is_string($state['last_refresh'] ?? null) ? $state['last_refresh'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LoginNeeded
     */
    private function loggedIn(string $server): array
    {
        $state = $this->store->get($server);
        if ($state === null || ! is_string($state['access_token'] ?? null)) {
            throw new LoginNeeded($server, $state !== null && isset($state['client_id']) && ($state['needs_login'] ?? false) === true);
        }
        throw_if(($state['needs_login'] ?? false) === true, LoginNeeded::class, $server);

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed> the new state, stored
     *
     * @throws LoginNeeded
     * @throws RuntimeException when the token endpoint cannot be reached or fails
     */
    private function refresh(string $server, array $state): array
    {
        if (! is_string($state['refresh_token'] ?? null)) {
            $this->markNeeded($server, $state, 'no refresh token');

            throw new LoginNeeded($server);
        }
        $form = array_filter([
            'grant_type' => 'refresh_token',
            'refresh_token' => $state['refresh_token'],
            'client_id' => $state['client_id'] ?? null,
            'client_secret' => $state['client_secret'] ?? null,
            'resource' => $state['resource'] ?? null,
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        try {
            $response = Http::asForm()->acceptJson()->timeout(15)->post((string) $state['token_endpoint'], $form);
        } catch (ConnectionException $exception) {
            $this->log->write($server, false, null, 'the token endpoint could not be reached');

            throw new RuntimeException("{$server}: the token endpoint could not be reached; the token is refreshed again on the next try.", 0, $exception);
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || ! is_string($data['access_token'] ?? null)) {
            $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : "HTTP {$response->status()}";
            if (in_array($error, ['invalid_grant', 'invalid_token', 'unauthorized_client', 'invalid_client'], true) || $response->status() === 401) {
                $this->markNeeded($server, $state, $error);

                throw new LoginNeeded($server);
            }
            $this->log->write($server, false, null, $error);

            throw new RuntimeException("{$server}: refreshing the token failed ({$error}); it is tried again on the next request.");
        }

        $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in']) ? (int) $data['expires_in'] : null;
        $new = [
            ...$state,
            'access_token' => $data['access_token'],
            // A rotated refresh token is stored before the new access token is used anywhere.
            'refresh_token' => is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : $state['refresh_token'],
            'expires_at' => $expiresIn === null ? null : time() + $expiresIn,
            'lifetime' => $expiresIn ?? ($state['lifetime'] ?? null),
            'scope' => is_string($data['scope'] ?? null) ? $data['scope'] : ($state['scope'] ?? null),
            'needs_login' => false,
            'last_refresh' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $this->store->save($server, $new);
        $this->log->write($server, true, $new['expires_at']);

        return $new;
    }

    /**
     * How long the server's access tokens live (as it said when they were issued; an hour when unknown).
     *
     * @param  array<string, mixed>  $state
     */
    private static function lifetime(array $state): int
    {
        return is_numeric($state['lifetime'] ?? null) && (int) $state['lifetime'] > 0 ? (int) $state['lifetime'] : 3600;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function markNeeded(string $server, array $state, string $error): void
    {
        try {
            $this->store->save($server, [...$state, 'needs_login' => true]);
        } catch (Throwable) {
            // the store itself failed; the error below still says a login is needed
        }
        $this->log->write($server, false, null, $error);
    }
}
