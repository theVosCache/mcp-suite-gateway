<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use App\Gateway\ConnectionState;

/**
 * Has the service try the servers while a tab that shows them is on screen: those nothing is known of at once, the
 * others when what is known gets old. Only the tab on screen is built, while every tab ticks: that says which it is.
 */
final class ServerChecks
{
    /** How often, at most, a screen where nothing happens is drawn again to see whether the tab is on it. */
    private const float LOOK_SECONDS = 5.0;

    /** At least this long between two requests, also when the service does nothing with them (an older one). */
    private const float PAUSE_SECONDS = 1.0;

    private bool $shown = false;

    private float $nextLook = 0.0;

    private float $nextCheck = 0.0;

    public function __construct(private readonly GatewayData $data) {}

    /** The tab was built, so the user looks at it. */
    public function shown(): void
    {
        $this->shown = true;
    }

    /**
     * @return bool whether the screen must be drawn, to know whether the tab is on it
     */
    public function tick(): bool
    {
        $shown = $this->shown;
        $this->shown = false;
        if (array_filter($this->data->servers, fn (array $server): bool => ConnectionState::isDue($server['connection'] ?? null)) === []) {
            return false;
        }
        $now = microtime(true);
        if ($shown && $now >= $this->nextCheck) {
            $this->nextCheck = $now + self::PAUSE_SECONDS;
            $this->data->checkServers();

            return false;
        }
        if ($now < $this->nextLook) {
            return false;
        }
        $this->nextLook = $now + self::LOOK_SECONDS;

        return true;
    }
}
