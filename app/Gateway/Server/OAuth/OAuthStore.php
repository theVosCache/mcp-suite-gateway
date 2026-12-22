<?php

declare(strict_types=1);

namespace App\Gateway\Server\OAuth;

use TheVosCache\McpSuite\Common\Secrets\SecretStore;

/**
 * A server's OAuth state (client registration, endpoints, token set) as one encrypted entry in the token store,
 * named `oauth.<server>`: written atomically, so a crash leaves the old set or the new one, never half.
 */
final readonly class OAuthStore
{
    public const string PREFIX = 'oauth.';

    public function __construct(private SecretStore $secrets) {}

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $server): ?array
    {
        $json = $this->secrets->get(self::PREFIX.$server);
        if ($json === null) {
            return null;
        }
        $state = json_decode($json, true);

        return is_array($state) ? $state : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function save(string $server, array $state): void
    {
        $this->secrets->set(self::PREFIX.$server, (string) json_encode($state, JSON_UNESCAPED_SLASHES));
    }

    public function forget(string $server): void
    {
        $this->secrets->forget(self::PREFIX.$server);
    }

    /**
     * @return list<string> the servers with an OAuth state
     */
    public function servers(): array
    {
        $servers = [];
        foreach ($this->secrets->list() as $secret) {
            if (str_starts_with($secret['name'], self::PREFIX)) {
                $servers[] = substr($secret['name'], strlen(self::PREFIX));
            }
        }

        return $servers;
    }
}
