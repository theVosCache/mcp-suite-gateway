<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Closure;
use Laravel\Mcp\Client\Exceptions\TimeoutException;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Laravel\Mcp\Exceptions\ClientException;

/**
 * laravel/mcp's HTTP transport with the auth asked for on every request: the bearer token and header values come
 * from the service's token store each time, so a changed secret (or, later, a refreshed OAuth token) is used at
 * once, without a restart. One instance per session: every gateway session has its own Mcp-Session-Id upstream.
 * A request the server sends inside an SSE answer (elicitation, sampling) is handled the moment it arrives, while the
 * stream is read: laravel/mcp refuses those, and a server that waits for the answer would otherwise never finish.
 */
final class GatewayHttpTransport extends HttpTransport
{
    /** @var (Closure(string): void)|null */
    private ?Closure $onServerRequest = null;

    /**
     * @param  Closure(): array{token: string|null, headers: array<string, string>}  $auth
     */
    public function __construct(string $url, private readonly Closure $auth)
    {
        parent::__construct($url);
    }

    /**
     * @param  Closure(string): void  $handler  gets the request's JSON line and sends the answer
     */
    public function onServerRequest(Closure $handler): void
    {
        $this->onServerRequest = $handler;
    }

    /**
     * laravel/mcp reports a timeout as any other failed request; the session tells them apart (a slow tool does not
     * mean the server is gone).
     *
     * @param  array<string, string>  $headers
     */
    public function send(string $message, array $headers = []): void
    {
        $started = microtime(true);
        try {
            parent::send($message, $headers);
        } catch (ClientException $exception) {
            throw_if($this->timeoutSeconds > 0 && microtime(true) - $started >= $this->timeoutSeconds, TimeoutException::class, 'Timed out while waiting for server response.', 0, $exception);

            throw $exception;
        }
    }

    protected function queueSseEvent(string $data): void
    {
        $decoded = json_decode($data, true);
        if ($this->onServerRequest instanceof Closure && is_array($decoded) && isset($decoded['method'], $decoded['id'])) {
            ($this->onServerRequest)($data);

            return;
        }

        parent::queueSseEvent($data);
    }

    /**
     * @param  array<string, string>  $mirrored
     * @return array<string, string>
     */
    protected function headers(array $mirrored = []): array
    {
        $auth = ($this->auth)();
        $this->token = $auth['token'];
        $headers = parent::headers($mirrored);
        foreach ($auth['headers'] as $name => $value) {
            foreach (array_keys($headers) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    unset($headers[$existing]);
                }
            }
            $headers[$name] = $value;
        }
        $this->token = null;

        return $headers;
    }
}
