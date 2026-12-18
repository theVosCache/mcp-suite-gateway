<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use App\Gateway\Config\ConfigStore;
use App\Gateway\Config\GatewayConfig;
use App\Gateway\Server\Cache\ToolCache;
use App\Gateway\Server\Logs\CallLog;
use App\Gateway\Server\Logs\GatewayLog;
use App\Gateway\Server\OAuth\LoginNeeded;
use App\Gateway\Server\OAuth\OAuthStore;
use App\Gateway\Server\OAuth\OAuthTokens;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * What the service holds once for every client: the configuration, the tool cache, the call log, the sessions, the
 * token store and the OAuth tokens. Only the service reads and writes the files behind it.
 */
final class ServiceState
{
    public readonly OAuthStore $oauth;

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
        if ($this->config->refresh()) {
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
        $this->config->save($config);
        $service->emit('config.changed', ['by' => $by]);
    }
}
