<?php

declare(strict_types=1);

namespace App\Gateway\Server\Logs;

use DateTimeImmutable;
use DateTimeZone;

/**
 * `<home>/log/refresh.jsonl`: every OAuth refresh with its time, server, result and new expiry, so activity at an
 * upstream can be explained. Never a token.
 */
final readonly class RefreshLog
{
    public function __construct(public string $path) {}

    public function write(string $server, bool $ok, ?int $expiresAt, ?string $error = null): void
    {
        $folder = dirname($this->path);
        if (! is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        $new = ! file_exists($this->path);
        $utc = new DateTimeZone('UTC');
        $line = [
            'at' => (new DateTimeImmutable('now', $utc))->format('Y-m-d\TH:i:s\Z'),
            'server' => $server,
            'ok' => $ok,
            'expires_at' => $expiresAt === null ? null : (new DateTimeImmutable('@'.$expiresAt))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ];
        if ($error !== null) {
            $line['error'] = $error;
        }
        @file_put_contents($this->path, json_encode($line, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->path, 0600);
        }
    }
}
