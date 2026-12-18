<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\Protocol;

/**
 * Any MCP request whose result the gateway passes on as it came: laravel/mcp's own methods turn results into
 * objects that keep only the fields they know.
 *
 * @implements Method<array<string, mixed>>
 */
final readonly class RawRequest implements Method
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(private string $method, private array $params = []) {}

    public function method(): string
    {
        return $this->method;
    }

    public function params(): array
    {
        return $this->params;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(Protocol $protocol): array
    {
        return $protocol->dispatch($this);
    }
}
