<?php

declare(strict_types=1);

namespace App\Gateway\Server\Methods;

use App\Gateway\Config\ServerConfig;
use App\Gateway\Server\OAuth\LoginNeeded;
use App\Gateway\Server\OAuth\OAuthStore;
use App\Gateway\Server\ServiceState;
use RuntimeException;
use TheVosCache\McpSuite\Common\Secrets\SecretProblem;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * secret.set, secret.forget, secret.list (the user; a value is never answered) and token.get (a worker gets the
 * secrets one server uses, for its next upstream request).
 */
final readonly class SecretMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['secret.set', 'secret.forget', 'secret.list', 'token.get'];
    }

    public function handle(Call $call): array
    {
        try {
            return match ($call->method) {
                'secret.set' => $this->set($call),
                'secret.forget' => $this->forget($call),
                'secret.list' => ['secrets' => array_values(array_filter(
                    $this->state->secrets->list(),
                    fn (array $secret): bool => ! str_starts_with($secret['name'], OAuthStore::PREFIX),
                ))],
                'token.get' => $this->state->withAuthVersion($call->string('server'), fn (): array => $this->token($call)),
                default => throw ServiceError::notFound("No method {$call->method}."),
            };
        } catch (SecretProblem $problem) {
            throw ServiceError::invalid($problem->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function set(Call $call): array
    {
        $name = $call->string('name');
        if (str_starts_with($name, OAuthStore::PREFIX)) {
            throw ServiceError::invalid("Names starting with '".OAuthStore::PREFIX."' are the gateway's own: log in with `mcp-gateway login <server>` instead.");
        }
        $value = $call->params['value'] ?? null;
        if (! is_string($value) || $value === '') {
            throw ServiceError::invalid('secret.set needs a value.');
        }
        $this->state->secrets->set($name, $value);
        $this->forgetConnections($call, $name);
        $this->state->log->write("The secret {$name} was set by {$this->by($call)}.");

        return ['name' => $name, 'set' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function forget(Call $call): array
    {
        $name = $call->string('name');
        if (! $this->state->secrets->forget($name)) {
            throw ServiceError::notFound("There is no secret named {$name}.");
        }
        $this->forgetConnections($call, $name);
        $this->state->log->write("The secret {$name} was forgotten by {$this->by($call)}.");

        return ['name' => $name, 'forgotten' => true];
    }

    /**
     * The secrets one server uses: its bearer token, its header values and its stdio env values.
     *
     * @return array<string, mixed>
     */
    private function token(Call $call): array
    {
        $name = $call->string('server');
        $server = $this->state->config($call->service)->servers[$name] ?? null;
        if (! $server instanceof ServerConfig) {
            throw ServiceError::notFound("There is no server named {$name}.");
        }

        if ($server->authKind() === 'oauth') {
            try {
                return ['token' => $this->state->tokens->token($name), 'headers' => [], 'env' => [], 'expires_at' => $this->state->tokens->status($name)['expires_at']];
            } catch (LoginNeeded $needed) {
                throw $this->state->loginNeededError($needed, $call->service);
            } catch (RuntimeException $exception) {
                throw new ServiceError('upstream', $exception->getMessage());
            }
        }

        $auth = is_array($server->auth) ? $server->auth : [];
        $token = isset($auth['bearer']) && is_string($auth['bearer']) ? $this->resolve($auth['bearer']) : null;
        $headers = [];
        foreach (is_array($auth['headers'] ?? null) ? $auth['headers'] : [] as $header => $reference) {
            $headers[(string) $header] = $this->resolve((string) $reference);
        }
        $env = [];
        foreach ($server->env as $key => $reference) {
            if (str_starts_with($reference, 'secret:')) {
                $env[$key] = $this->resolve($reference);
            }
        }

        return ['token' => $token, 'headers' => $headers, 'env' => $env, 'expires_at' => null];
    }

    /** The servers that use this secret answer differently from now on. */
    private function forgetConnections(Call $call, string $secret): void
    {
        foreach ($this->state->config($call->service)->servers as $server) {
            if (in_array($secret, $server->secretNames(), true)) {
                $this->state->authChanged($call->service, $server->name);
            }
        }
    }

    private function resolve(string $reference): string
    {
        $name = substr($reference, strlen('secret:'));
        $value = $this->state->secrets->get($name);
        if ($value !== null) {
            return $value;
        }
        if ($this->state->secrets->has($name)) {
            throw ServiceError::invalid("The secret {$name} cannot be read (secret.key is not the key it was made with): set it again with `mcp-gateway secret:set {$name}`.");
        }

        throw ServiceError::notFound("The secret {$name} is not set: run `mcp-gateway secret:set {$name}`.");
    }

    private function by(Call $call): string
    {
        return $call->connection->name ?? (string) $call->connection->kind;
    }
}
