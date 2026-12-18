<?php

declare(strict_types=1);

namespace App\Gateway\Server\Logs;

/**
 * `<home>/log/calls.jsonl`: one line per upstream call: time, session, client, profile, server, tool, ok, duration.
 * Never arguments or results: they hold notes, customer data and secrets.
 */
final readonly class CallLog
{
    public function __construct(public string $path) {}

    /**
     * @param  array{at: string, session: string, client: string|null, profile: string|null, server: string, tool: string, ok: bool, duration_ms: int}  $call
     */
    public function write(array $call): void
    {
        $folder = dirname($this->path);
        if (! is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        $new = ! file_exists($this->path);
        @file_put_contents($this->path, json_encode($call, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->path, 0600);
        }
    }
}
