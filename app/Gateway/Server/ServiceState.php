<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use App\Gateway\Config\ConfigStore;
use App\Gateway\Config\GatewayConfig;
use App\Gateway\ConnectionState;
use App\Gateway\Server\Cache\ToolCache;
use App\Gateway\Server\Logs\CallLog;
use App\Gateway\Server\Logs\GatewayLog;
use App\Gateway\Server\OAuth\LoginNeeded;
use App\Gateway\Server\OAuth\OAuthStore;
use App\Gateway\Server\OAuth\OAuthTokens;
use Closure;
use TheVosCache\McpSuite\Common\Secrets\SecretProblem;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * What the service holds once for every client: the configuration, the tool cache, the call log, the sessions, the
 * token store and the OAuth tokens. Only the service reads and writes the files behind it.
 */
final class ServiceState
{
    public readonly OAuthStore $oauth;

    public readonly Connections $connections;

    public readonly Checks $checks;

    /** @var list<string> servers whose login is known to be needed (login.needed was sent) */
    public array $loginNeeded = [];

    /** @var array<string, string> the links of logins that run now */
    public array $loginLinks = [];

    public function __construct(
        public readonly string $home,
        public readonly ConfigStore $config,
        public readonly GatewayLog $log,
        public readonly ToolCache $tools,
        public readonly CallLog $calls,
        public readonly Sessions $sessions,
        public readonly SecretStore $secrets,
        public readonly OAuthTokens $tokens,
    ) {
        $this->oauth = new OAuthStore($secrets);
        $this->connections = new Connections;
        $this->checks = new Checks($sessions);
    }

    /** Records how a contact with a server went; subscribers hear of a change. */
    public function connection(Service $service, string $server, ConnectionState $state, ?string $message = null): void
    {
        if ($this->connections->record($server, $state, $message)) {
            $service->emit('server.status', ['server' => $server, 'state' => $state->value]);
        }
    }

    /** What a worker saw, unless it worked with an older configuration or secret, or the server is gone. */
    public function reported(Call $call, ConnectionState $state, ?string $message = null): void
    {
        $server = $call->string('server');
        if (isset($this->config($call->service)->servers[$server]) && ($call->params['version'] ?? null) == $this->connections->version($server)) {
            $this->connection($call->service, $server, $state, $message);
        }
    }

    /**
     * Says with a server's secrets, or with why there are none, which version they are: the worker reports with it.
     *
     * @param  Closure(): array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public function withAuthVersion(string $server, Closure $answer): array
    {
        try {
            return [...$answer(), 'version' => $this->connections->version($server)];
        } catch (ServiceError $error) {
            throw new ServiceError($error->errorCode, $error->getMessage(), [...$error->data, 'version' => $this->connections->version($server)]);
        } catch (SecretProblem $problem) {
            throw new ServiceError(ServiceError::INVALID, $problem->getMessage(), ['version' => $this->connections->version($server)]);
        }
    }

    /** Another secret or login: what was seen before says nothing any more. */
    public function authChanged(Service $service, string $server): void
    {
        $this->checks->stop($server);
        $this->connections->authChanged($server);
        $service->emit('server.status', ['server' => $server, 'state' => null]);
    }

    /**
     * The login_needed error for a worker, and the login.needed event once per server until it logs in again.
     */
    public function loginNeededError(LoginNeeded $needed, Service $service, ?string $link = null): ServiceError
    {
        if (! in_array($needed->server, $this->loginNeeded, true)) {
            $this->loginNeeded[] = $needed->server;
            $this->log->write("{$needed->server} needs a login.");
            $service->emit('login.needed', ['server' => $needed->server]);
        }

        return new ServiceError('login_needed', $needed->getMessage(), ['server' => $needed->server, 'link' => $link ?? $this->loginLinks[$needed->server] ?? null]);
    }

    /**
     * The OAuth servers whose login needs the user (never logged in, logged out, or refused).
     *
     * @return list<array{server: string, link: string|null}>
     */
    public function loginsNeeded(Service $service): array
    {
        $needed = [];
        foreach ($this->config($service)->servers as $server) {
            if ($server->authKind() === 'oauth' && $this->tokens->status($server->name)['state'] === 'needed') {
                $needed[] = ['server' => $server->name, 'link' => $this->loginLinks[$server->name] ?? null];
            }
        }

        return $needed;
    }

    /**
     * The configuration, read again when config.yaml was changed by hand (subscribers hear of it).
     */
    public function config(Service $service): GatewayConfig
    {
        $this->pickUpHandEdit($service);

        return $this->config->current();
    }

    public function pickUpHandEdit(Service $service): void
    {
        $before = $this->config->problem();
        $old = $this->config->current();
        if ($this->config->refresh()) {
            $this->forgetChanged($old);
            $this->log->write('config.yaml was changed by hand; picked up.');
            $service->emit('config.changed', ['by' => 'hand']);
        }
        $problem = $this->config->problem();
        if ($problem !== null && $problem !== $before) {
            $this->log->write("config.yaml has a problem: {$problem}");
        }
    }

    public function save(Service $service, GatewayConfig $config, string $by): void
    {
        $old = $this->config->current();
        $this->config->save($config);
        $this->forgetChanged($old);
        $service->emit('config.changed', ['by' => $by]);
    }

    /** What was seen of a server says nothing once its configuration is another one; its group is only a label. */
    private function forgetChanged(GatewayConfig $old): void
    {
        $servers = $this->config->current()->servers;
        foreach ($old->servers as $name => $server) {
            if (! isset($servers[$name]) || $servers[$name]->inGroup(null) != $server->inGroup(null)) {
                $this->checks->stop($name);
                $this->connections->configChanged($name);
            }
        }
    }
}
