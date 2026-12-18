<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use Closure;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use Throwable;

/**
 * The TUI's backend on the service API: a `tui` client subscribed to every event.
 */
final class ApiBackend implements Backend
{
    private bool $subscribed = false;

    /**
     * @param  (Closure(string): void)|null  $opener  opens a link in the browser (tests pass their own)
     */
    public function __construct(private readonly ServiceClient $client, private readonly ?Closure $opener = null) {}

    public function call(string $method, array $params = []): array
    {
        $this->subscribe();

        return $this->client->call($method, $params);
    }

    public function events(): array
    {
        $this->subscribe();
        $events = [];
        try {
            while (($event = $this->client->nextEvent(0.001)) !== null) {
                $events[] = $event;
            }
        } catch (Throwable) {
            $this->subscribed = false; // the service restarted: subscribe again on the next call
        }

        return $events;
    }

    public function openBrowser(string $link): void
    {
        if ($this->opener instanceof Closure) {
            ($this->opener)($link);

            return;
        }
        $opener = PHP_OS_FAMILY === 'Darwin' ? 'open' : 'xdg-open';
        exec($opener.' '.escapeshellarg($link).' > /dev/null 2>&1');
    }

    private function subscribe(): void
    {
        if ($this->subscribed) {
            return;
        }
        $this->subscribed = true;
        try {
            $this->client->call('subscribe', ['events' => ['*']]);
        } catch (Throwable) {
            $this->subscribed = false;
        }
    }
}
