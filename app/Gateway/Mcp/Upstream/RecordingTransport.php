<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client\Contracts\Transport;
use Laravel\Mcp\Client\Contracts\UsesProtocol;
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * Wraps the real transport and keeps the last line it received, as text. laravel/mcp decodes responses into PHP
 * arrays, which turns an empty JSON object ({}) into a list ([]); the gateway decodes the recorded line itself so
 * results pass on exactly as the upstream sent them.
 */
final class RecordingTransport implements Transport, UsesProtocol
{
    private ?string $last = null;

    public function __construct(public readonly Transport $inner) {}

    public function lastReceived(): ?string
    {
        return $this->last;
    }

    public function connect(): void
    {
        $this->inner->connect();
    }

    public function disconnect(): void
    {
        $this->inner->disconnect();
    }

    public function send(string $message, array $headers = []): void
    {
        $this->inner->send($message, $headers);
    }

    public function receive(): string
    {
        return $this->last = $this->inner->receive();
    }

    public function setTimeoutSeconds(float $seconds): void
    {
        $this->inner->setTimeoutSeconds($seconds);
    }

    public function recipe(): array
    {
        return $this->inner->recipe();
    }

    public function useProtocol(ProtocolVersion $protocolVersion): void
    {
        if ($this->inner instanceof UsesProtocol) {
            $this->inner->useProtocol($protocolVersion);
        }
    }
}
