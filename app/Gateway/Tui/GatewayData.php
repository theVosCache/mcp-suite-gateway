<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use Closure;
use TheVosCache\McpSuite\Tui\StatusMessage;
use Throwable;

/**
 * What the tabs show, loaded through the backend. Events say what changed; only that is loaded again, at the next
 * tick. Every change the TUI makes goes through act(), which shows the service's error in the status line.
 */
final class GatewayData
{
    /** @var array<string, mixed> */
    public array $status = [];

    /** @var list<array<string, mixed>> */
    public array $sessions = [];

    /** @var list<array<string, mixed>> by group, see ServerGroups */
    public array $servers = [];

    /** @var list<array{name: string, servers: list<string>}> */
    public array $profiles = [];

    /** @var list<array<string, mixed>> */
    public array $secrets = [];

    /** @var array<string, list<string>> calls, refresh, gateway */
    public array $logs = ['calls' => [], 'refresh' => [], 'gateway' => []];

    /** Raised every time something was loaded again, so a tab knows to redraw. */
    public int $version = 0;

    /** @var array<string, true> */
    private array $dirty = ['status' => true, 'sessions' => true, 'servers' => true, 'profiles' => true, 'secrets' => true, 'calls' => true, 'refresh' => true, 'gateway' => true];

    private const array EVENTS = [
        'service.reconnected' => ['status', 'sessions', 'servers', 'profiles', 'secrets', 'calls', 'refresh', 'gateway'],
        'config.changed' => ['status', 'servers', 'profiles', 'gateway'],
        'session.opened' => ['status', 'sessions'],
        'session.closed' => ['status', 'sessions'],
        'session.named' => ['sessions'],
        'session.profile' => ['status', 'sessions'],
        'upstream.connected' => ['sessions'],
        'upstream.disconnected' => ['sessions'],
        'upstream.restarted' => ['sessions', 'gateway'],
        'tools.changed' => ['servers'],
        'server.status' => ['servers'],
        'call.started' => ['sessions'],
        'call' => ['sessions', 'calls'],
        'token.refreshed' => ['servers', 'refresh', 'status'],
        'login.needed' => ['servers', 'status', 'refresh', 'gateway'],
        'login.done' => ['servers', 'status', 'gateway'],
        'login.failed' => ['servers', 'status', 'gateway'],
    ];

    /**
     * @param  (Closure(): int)|null  $clock  the time now (tests set their own)
     */
    public function __construct(private readonly Backend $backend, public readonly StatusMessage $message, private readonly ?Closure $clock = null) {}

    public function now(): int
    {
        return $this->clock instanceof Closure ? ($this->clock)() : time();
    }

    /**
     * Reads the events and loads again what they changed.
     *
     * @return bool whether something was loaded again
     */
    public function tick(): bool
    {
        foreach ($this->backend->events() as $event) {
            foreach (self::EVENTS[(string) ($event['event'] ?? '')] ?? ['status'] as $part) {
                $this->dirty[$part] = true;
            }
        }
        if ($this->dirty === []) {
            return false;
        }
        $dirty = $this->dirty;
        $this->dirty = [];
        try {
            foreach (array_keys($dirty) as $part) {
                $this->load($part);
            }
        } catch (Throwable $exception) {
            $this->dirty = $dirty;
            $this->message->set('The service does not answer: '.$exception->getMessage(), true);
        }
        $this->version++;

        return true;
    }

    /**
     * A change through the API; its error goes to the status line.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null null after an error
     */
    public function act(string $method, array $params = [], ?string $done = null): ?array
    {
        try {
            $answer = $this->backend->call($method, $params);
        } catch (Throwable $exception) {
            $this->message->set($exception->getMessage(), true);

            return null;
        }
        if ($done !== null) {
            $this->message->set($done);
        }
        foreach (array_keys(self::EVENTS) as $event) {
            foreach (self::EVENTS[$event] as $part) {
                $this->dirty[$part] = true;
            }
        }
        $this->dirty['secrets'] = true;

        return $answer;
    }

    /** Has the service try the servers it knows nothing of, or not since a while; the results come as events. */
    public function checkServers(): void
    {
        try {
            $this->backend->call('server.check');
            $this->dirty['servers'] = true;
        } catch (Throwable) {
            // an older service has no check: the servers stay "not checked"
        }
    }

    public function openBrowser(string $link): void
    {
        $this->backend->openBrowser($link);
    }

    private function load(string $part): void
    {
        match ($part) {
            'status' => $this->status = $this->backend->call('status'),
            'sessions' => $this->sessions = array_values($this->backend->call('session.list')['sessions'] ?? []),
            'servers' => $this->servers = ServerGroups::sorted($this->backend->call('server.list')['servers'] ?? []),
            'profiles' => $this->profiles = array_values($this->backend->call('profile.list')['profiles'] ?? []),
            'secrets' => $this->secrets = array_values($this->backend->call('secret.list')['secrets'] ?? []),
            'calls', 'refresh', 'gateway' => $this->logs[$part] = array_values($this->backend->call('log.tail', ['kind' => $part, 'lines' => 200])['lines'] ?? []),
            default => null,
        };
    }
}
