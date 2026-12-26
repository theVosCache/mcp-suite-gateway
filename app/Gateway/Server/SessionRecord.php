<?php

declare(strict_types=1);

namespace App\Gateway\Server;

/**
 * One session as the service sees it: the shim's connection went to a worker; the worker reports what the session
 * does.
 */
final class SessionRecord
{
    private const int RECENT_CALLS = 20;

    /** @var resource|null the worker process */
    public $process = null;

    public ?int $workerPid = null;

    public ?string $client = null;

    /** What the AI called it, cleaned (SessionName). Kept in memory only. */
    public ?string $name = null;

    public ?string $profile = null;

    /** @var list<string> */
    public array $connected = [];

    public ?string $lastCallAt = null;

    /** @var array{server: string, tool: string, at: string}|null the call that runs now; a worker does one at a time */
    private ?array $running = null;

    private int $calls = 0;

    private int $errors = 0;

    /** @var list<array{at: string, server: string, tool: string, ok: bool, duration_ms: int}> newest first */
    private array $recentCalls = [];

    /**
     * @param  list<string>|null  $allow  the profiles the session may use (null: all)
     */
    public function __construct(
        public readonly string $id,
        public readonly ?array $allow,
        public readonly ?int $clientPid,
        public readonly string $startedAt,
        public readonly ?string $folder = null,
    ) {}

    public function callStarted(string $server, string $tool, string $at): void
    {
        $this->running = ['server' => $server, 'tool' => $tool, 'at' => $at];
    }

    public function callEnded(string $server, string $tool, string $at, bool $ok, int $durationMs): void
    {
        $this->running = null;
        $this->lastCallAt = $at;
        $this->calls++;
        $this->errors += $ok ? 0 : 1;
        $this->recentCalls = array_slice(
            [['at' => $at, 'server' => $server, 'tool' => $tool, 'ok' => $ok, 'duration_ms' => $durationMs], ...$this->recentCalls],
            0,
            self::RECENT_CALLS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'folder' => $this->folder,
            'client' => $this->client,
            'pid' => $this->workerPid,
            'client_pid' => $this->clientPid,
            'allow' => $this->allow,
            'profile' => $this->profile,
            'connected' => $this->connected,
            'started_at' => $this->startedAt,
            'last_call_at' => $this->lastCallAt,
            'running' => $this->running,
            'calls' => $this->calls,
            'errors' => $this->errors,
            'recent_calls' => $this->recentCalls,
        ];
    }
}
