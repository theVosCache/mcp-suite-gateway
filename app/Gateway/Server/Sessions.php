<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\Service;

/**
 * The sessions and their workers. Every session gets a new `mcp-gateway worker` process (proc_open, the same
 * binary), with the session's socket as fd 3; the worker boots fresh and shares nothing with the service.
 */
final class Sessions
{
    /** @var array<string, SessionRecord> */
    private array $sessions = [];

    /**
     * @param  list<string>  $command  the gateway's own command, without its arguments (php + script, or the PHAR)
     */
    public function __construct(private readonly array $command, private readonly string $home) {}

    /**
     * @param  list<string>|null  $allow
     */
    public function open(?array $allow, ?int $clientPid, ?string $folder = null): SessionRecord
    {
        do {
            $id = 's-'.bin2hex(random_bytes(3));
        } while (isset($this->sessions[$id]));

        return $this->sessions[$id] = new SessionRecord($id, $allow, $clientPid, self::now(), $folder);
    }

    /**
     * Starts the session's worker with the session's socket as fd 3, then lets go of the socket.
     *
     * @param  resource  $socket
     */
    public function startWorker(SessionRecord $session, $socket, Service $service): void
    {
        $arguments = ['worker', "--session={$session->id}"];
        if ($session->allow !== null) {
            $arguments[] = '--allow='.implode(',', $session->allow);
        }

        try {
            $process = $this->spawn($arguments, $socket);
        } finally {
            fclose($socket);
        }

        $session->process = $process;
        $session->workerPid = proc_get_status($process)['pid'];
        $service->emit('session.opened', ['session' => $session->id, 'at' => $session->startedAt]);
    }

    /**
     * A one-off worker without a session (tools.refresh).
     *
     * @param  list<string>  $arguments
     * @param  resource|null  $socket  the session's socket, given as fd 3
     * @return resource
     */
    public function spawn(array $arguments, mixed $socket = null)
    {
        $logs = $this->home.'/log';
        if (! is_dir($logs)) {
            @mkdir($logs, 0700, true);
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', $logs.'/workers.log', 'a'],
        ];
        if ($socket !== null) {
            $descriptors[3] = $socket;
        }
        $environment = [...getenv(), 'MCP_GATEWAY_HOME' => $this->home];

        $process = proc_open([...$this->command, ...$arguments], $descriptors, $pipes, null, $environment);
        throw_unless(is_resource($process), RuntimeException::class, 'Could not start a worker.');

        return $process;
    }

    public function get(string $id): ?SessionRecord
    {
        return $this->sessions[$id] ?? null;
    }

    /**
     * @return array<string, SessionRecord>
     */
    public function all(): array
    {
        return $this->sessions;
    }

    /**
     * Ends a session's worker (SIGTERM); reap() notices it is gone.
     */
    public function close(SessionRecord $session): void
    {
        if (is_resource($session->process)) {
            proc_terminate($session->process, 15);
        }
    }

    /**
     * Drops the sessions whose worker has ended.
     */
    public function reap(Service $service): void
    {
        foreach ($this->sessions as $id => $session) {
            if (! is_resource($session->process)) {
                continue;
            }
            if (proc_get_status($session->process)['running']) {
                continue;
            }
            proc_close($session->process);
            unset($this->sessions[$id]);
            $service->emit('session.closed', ['session' => $id, 'at' => self::now()]);
        }
    }

    public function stopAll(): void
    {
        foreach ($this->sessions as $session) {
            $this->close($session);
        }
    }

    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}
