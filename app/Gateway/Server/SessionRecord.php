<?php

declare(strict_types=1);

namespace App\Gateway\Server;

/**
 * One session as the service sees it: the shim's connection went to a worker; the worker reports what the session
 * does.
 */
final class SessionRecord
{
    /** @var resource|null the worker process */
    public $process = null;

    public ?int $workerPid = null;

    public ?string $client = null;

    public ?string $profile = null;

    /** @var list<string> */
    public array $connected = [];

    public ?string $lastCallAt = null;

    /**
     * @param  list<string>|null  $allow  the profiles the session may use (null: all)
     */
    public function __construct(
        public readonly string $id,
        public readonly ?array $allow,
        public readonly ?int $clientPid,
        public readonly string $startedAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'client' => $this->client,
            'pid' => $this->workerPid,
            'client_pid' => $this->clientPid,
            'allow' => $this->allow,
            'profile' => $this->profile,
            'connected' => $this->connected,
            'started_at' => $this->startedAt,
            'last_call_at' => $this->lastCallAt,
        ];
    }
}
