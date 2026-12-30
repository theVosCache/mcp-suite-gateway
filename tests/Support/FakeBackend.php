<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Gateway\Tui\Backend;

/**
 * A service for the TUI's tests: it answers what the test put in it. Meant to be extended.
 */
class FakeBackend implements Backend
{
    /** @var list<array<string, mixed>> given at the next tick */
    public array $events = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $called = [];

    /**
     * @param  list<array<string, mixed>>  $sessions
     * @param  list<array<string, mixed>>  $servers
     * @param  array<string, mixed>  $status
     */
    public function __construct(public array $sessions = [], public array $servers = [], public array $status = []) {}

    public function call(string $method, array $params = []): array
    {
        $this->called[] = [$method, $params];

        return match ($method) {
            'status' => ['pid' => 1, 'started_at' => 'now', 'home' => '/tmp/home', ...$this->status],
            'session.list' => ['sessions' => $this->sessions],
            'server.list' => ['servers' => $this->servers],
            default => [],
        };
    }

    public function events(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function openBrowser(string $link): void {}
}
