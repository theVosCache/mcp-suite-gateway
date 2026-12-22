<?php

declare(strict_types=1);

namespace App\Gateway\Server;

use App\Gateway\Config\ServerConfig;
use App\Gateway\ConnectionState;
use Closure;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\Service;

/**
 * The checks that run now: a one-off worker per server that connects once. A check ends by its own answer, at the
 * deadline, when its server changes, or with the service; its worker then stops the upstream process too.
 */
final class Checks
{
    /** @var array<string, resource> */
    private array $running = [];

    /**
     * @param  float  $deadline  seconds a whole check may take: a stdio server that never answers would run on
     */
    public function __construct(private readonly Sessions $sessions, private readonly float $deadline = 30.0) {}

    /**
     * @param  Closure(ConnectionState, string|null): void  $record
     * @param  Closure(): void  $ended  the check's worker ended by itself (it reported before, or it broke)
     */
    public function start(ServerConfig $server, Service $service, Closure $record, Closure $ended): void
    {
        $name = $server->name;
        $record(ConnectionState::Checking, null);
        try {
            $process = $this->sessions->spawn(['worker', "--refresh={$name}"]);
        } catch (RuntimeException $exception) {
            $record(ConnectionState::Failed, "The check of {$name} could not start: {$exception->getMessage()}");

            return;
        }
        $this->running[$name] = $process;
        $deadline = microtime(true) + $this->deadline;

        $stop = $service->timers()->every(0.1, function () use (&$stop, $process, $name, $deadline, $record, $ended): void {
            // Another one by now, or none: this check was stopped, and only its process is waited for.
            $current = ($this->running[$name] ?? null) === $process;
            if (proc_get_status($process)['running']) {
                if ($current && microtime(true) > $deadline) {
                    $this->stop($name);
                    $record(ConnectionState::Failed, "{$name} did not answer within {$this->deadline} s.");
                }

                return;
            }
            $stop();
            proc_close($process);
            if ($current) {
                unset($this->running[$name]);
                $ended();
            }
        });
    }

    public function stop(string $server): void
    {
        if (isset($this->running[$server])) {
            proc_terminate($this->running[$server], 15);
            unset($this->running[$server]);
        }
    }

    public function stopAll(): void
    {
        foreach (array_keys($this->running) as $server) {
            $this->stop($server);
        }
    }
}
