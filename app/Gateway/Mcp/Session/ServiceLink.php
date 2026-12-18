<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Session;

use TheVosCache\McpSuite\Service\Client\ServiceClient;
use Throwable;

/**
 * A worker's own connection to the service (hello as `worker`): config, cache, tokens, and what the session does.
 */
final readonly class ServiceLink
{
    public function __construct(private ServiceClient $client, public ?string $session = null) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array
    {
        if ($this->session !== null) {
            $params['session'] ??= $this->session;
        }

        return $this->client->call($method, $params, 30.0);
    }

    /**
     * A report the session does not wait on: a failure only goes to the worker's log (stderr).
     *
     * @param  array<string, mixed>  $params
     */
    public function tell(string $method, array $params = []): void
    {
        try {
            $this->call($method, $params);
        } catch (Throwable $exception) {
            fwrite(STDERR, "worker {$this->session}: {$method} failed: {$exception->getMessage()}\n");
        }
    }

    /**
     * @param  list<string>  $events
     */
    public function subscribe(array $events): void
    {
        $this->client->call('subscribe', ['events' => $events]);
    }

    /**
     * @return resource|null the connection, to wait on with stream_select
     */
    public function stream()
    {
        try {
            $stream = $this->client->stream();
        } catch (Throwable) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    /**
     * The events that arrived (waits a few milliseconds at most).
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        $events = [];
        try {
            while (($event = $this->client->nextEvent(0.005)) !== null) {
                $events[] = $event;
            }
        } catch (Throwable $exception) {
            fwrite(STDERR, "worker {$this->session}: reading service events failed: {$exception->getMessage()}\n");
        }

        return $events;
    }

    public function close(): void
    {
        $this->client->close();
    }
}
