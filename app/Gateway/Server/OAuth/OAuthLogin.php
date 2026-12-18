<?php

declare(strict_types=1);

namespace App\Gateway\Server\OAuth;

use App\Gateway\Config\ServerConfig;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use Laravel\Mcp\Client\OAuth\DynamicClientRegistration;
use Laravel\Mcp\Client\OAuth\Pkce;
use RuntimeException;

/**
 * One OAuth login (MCP authorization): discovery, dynamic client registration the first time (a `native` client
 * whose redirect is a loopback port, kept with the registration), PKCE, the authorize link, and the code exchange.
 * laravel/mcp's OAuthClient needs a web session; the gateway does those steps itself with laravel/mcp's parts.
 */
final class OAuthLogin
{
    public readonly string $link;

    public readonly int $port;

    private readonly string $state;

    private readonly string $verifier;

    private readonly string $redirect;

    /** @var array<string, mixed> */
    private array $oauth;

    /**
     * Discovers, registers when needed (saving the registration), and makes the link.
     */
    public function __construct(private readonly ServerConfig $server, private readonly OAuthStore $store)
    {
        $found = (new AuthServerDiscovery)->discover((string) $server->url);
        $metadata = $found->server;
        $configured = is_array($server->auth) && is_array($server->auth['oauth'] ?? null) ? $server->auth['oauth'] : [];
        $scope = is_string($configured['scopes'] ?? null) ? $configured['scopes'] : (implode(' ', $found->scopesSupported) ?: null);

        $existing = $store->get($server->name) ?? [];
        $sameIssuer = ($existing['issuer'] ?? null) === $metadata->issuer;
        $port = $sameIssuer && is_int($existing['redirect_port'] ?? null) ? $existing['redirect_port'] : self::freePort();
        $redirect = "http://127.0.0.1:{$port}/callback";

        $clientId = is_string($configured['client_id'] ?? null) ? $configured['client_id'] : ($sameIssuer && is_string($existing['client_id'] ?? null) ? $existing['client_id'] : null);
        $clientSecret = $sameIssuer && is_string($existing['client_secret'] ?? null) ? $existing['client_secret'] : null;
        if ($clientId === null) {
            if ($metadata->registrationEndpoint === null) {
                throw new RuntimeException("{$server->name}'s authorization server offers no dynamic client registration: set a client id (auth: {oauth: {client_id: ...}}).");
            }
            $registration = (new DynamicClientRegistration)->register($metadata->registrationEndpoint, $redirect, $scope, 'mcp-gateway', 'native');
            $clientId = $registration->clientId;
            $clientSecret = $registration->clientSecret;
        }

        $this->oauth = [
            ...$existing,
            'issuer' => $metadata->issuer,
            'authorization_endpoint' => $metadata->authorizationEndpoint,
            'token_endpoint' => $metadata->tokenEndpoint,
            'resource' => $found->resource ?? $server->url,
            'scope' => $scope,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_port' => $port,
        ];
        $store->save($server->name, $this->oauth);

        $pkce = Pkce::generate();
        $this->state = bin2hex(random_bytes(16));
        $this->verifier = $pkce->verifier;
        $this->redirect = $redirect;
        $this->port = $port;
        $this->link = $metadata->authorizationEndpoint.(str_contains($metadata->authorizationEndpoint, '?') ? '&' : '?').http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'scope' => $scope,
            'state' => $this->state,
            'code_challenge' => $pkce->challenge,
            'code_challenge_method' => 'S256',
            'resource' => $this->oauth['resource'],
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * The callback's query: checks state (and iss when sent), exchanges the code, stores the token set.
     *
     * @param  array<mixed>  $query
     */
    public function complete(array $query): void
    {
        throw_unless(hash_equals($this->state, (string) ($query['state'] ?? '')), RuntimeException::class, 'The login did not match (state): start it again.');
        if (isset($query['error'])) {
            throw new RuntimeException("{$this->server->name} refused the login: ".(string) $query['error'].'.');
        }
        throw_if(isset($query['iss']) && ! hash_equals((string) $this->oauth['issuer'], (string) $query['iss']), RuntimeException::class, 'The login came from another authorization server (iss): start it again.');
        $code = $query['code'] ?? null;
        throw_if(! is_string($code) || $code === '', RuntimeException::class, 'The callback brought no code: start the login again.');

        $response = Http::asForm()->acceptJson()->timeout(15)->post((string) $this->oauth['token_endpoint'], array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirect,
            'code_verifier' => $this->verifier,
            'client_id' => $this->oauth['client_id'],
            'client_secret' => $this->oauth['client_secret'] ?? null,
            'resource' => $this->oauth['resource'],
        ], fn (mixed $value): bool => is_string($value) && $value !== ''));
        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || ! is_string($data['access_token'] ?? null)) {
            $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : "HTTP {$response->status()}";

            throw new RuntimeException("{$this->server->name} did not give tokens for the login ({$error}): start it again.");
        }

        $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in']) ? (int) $data['expires_in'] : null;
        $this->store->save($this->server->name, [
            ...$this->oauth,
            'access_token' => $data['access_token'],
            'refresh_token' => is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
            'expires_at' => $expiresIn === null ? null : time() + $expiresIn,
            'lifetime' => $expiresIn,
            'scope' => is_string($data['scope'] ?? null) ? $data['scope'] : $this->oauth['scope'],
            'needs_login' => false,
            'last_refresh' => null,
        ]);
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        throw_if($probe === false, RuntimeException::class, 'No free local port for the login callback.');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
