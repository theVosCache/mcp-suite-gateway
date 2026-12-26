<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

/**
 * Says when the times of the sessions on screen are out of date: every second while a call runs, else every minute.
 * Every tab ticks but only the one on screen is built. So when a redraw it asked for did not build it, the tab is not on
 * screen, and it asks nothing until it is built again.
 */
final class LiveTimes
{
    private bool $onScreen = false;

    private bool $asked = false;

    private int $drawn = 0;

    /**
     * @param  list<array<string, mixed>>  $sessions
     */
    public function drawn(array $sessions, int $now): void
    {
        $this->onScreen = true;
        $this->asked = false;
        $this->drawn = self::moment($sessions, $now);
    }

    /**
     * @param  list<array<string, mixed>>  $sessions
     */
    public function isDue(array $sessions, int $now): bool
    {
        if ($this->asked) {
            $this->onScreen = false;
            $this->asked = false;
        }
        if (! $this->onScreen || $sessions === [] || self::moment($sessions, $now) === $this->drawn) {
            return false;
        }

        return $this->asked = true;
    }

    /**
     * @param  list<array<string, mixed>>  $sessions
     */
    private static function moment(array $sessions, int $now): int
    {
        $working = array_filter($sessions, SessionCard::isWorking(...)) !== [];

        return $working ? $now : intdiv($now, 60);
    }
}
