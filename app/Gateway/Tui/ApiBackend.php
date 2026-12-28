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
    /** Control characters but the line break and tab, and the signs that turn the direction of text. */
    private const string CONTROL = '/[\x{00}-\x{08}\x{0B}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private bool $subscribed = false;

    private bool $reconnected = false;

    /**
     * @param  (Closure(string): void)|null  $opener  opens a link in the browser (tests pass their own)
     */
    public function __construct(private readonly ServiceClient $client, private readonly ?Closure $opener = null)
    {
        $this->client->onReconnect(function (): void {
            $this->subscribed = false;
            $this->reconnected = true;
        });
    }

    public function call(string $method, array $params = []): array
    {
        $this->subscribe();

        $answer = $this->client->call($method, $params);
        // Names and messages come from clients and servers: none of them may steer the terminal.
        array_walk_recursive($answer, function (mixed &$value): void {
            $value = is_string($value) ? preg_replace(self::CONTROL, ' ', $value) : $value;
        });

        return $answer;
    }

    public function events(): array
    {
        $events = [];
        try {
            $this->subscribe();
            while (($event = $this->client->nextEvent(0.001)) !== null) {
                $events[] = $event;
            }
        } catch (Throwable) {
            $this->subscribed = false; // the service restarted: subscribe again on the next call
        }

        if ($this->reconnected) {
            // Another service, or one that went on without this client: what is on screen may be gone.
            $this->reconnected = false;
            $events[] = ['event' => 'service.reconnected'];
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
