<?php

declare(strict_types=1);

namespace App\Gateway\Server\Logs;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The gateway's own log, `<home>/log/gateway.log`: what the service did and what went wrong. Never a token, a secret,
 * tool arguments or results.
 */
final readonly class GatewayLog
{
    public function __construct(public string $path) {}

    public function write(string $line): void
    {
        $folder = dirname($this->path);
        if (! is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        $new = ! file_exists($this->path);
        $time = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        @file_put_contents($this->path, "[{$time}] {$line}\n", FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->path, 0600);
        }
    }
}
