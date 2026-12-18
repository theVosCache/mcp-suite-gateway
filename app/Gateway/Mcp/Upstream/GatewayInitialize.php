<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\Protocol;
use Laravel\Mcp\Client\Schema\InitializeResult;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Schema\Implementation;
use stdClass;

/**
 * laravel/mcp's initialize with the client capabilities the session's client has (elicitation, sampling, roots),
 * so an upstream knows it may ask for them.
 *
 * @implements Method<InitializeResult>
 */
final readonly class GatewayInitialize implements Method
{
    public function __construct(
        private Implementation $clientInfo,
        private ProtocolVersion $protocolVersion,
        private stdClass $capabilities,
    ) {}

    public function method(): string
    {
        return 'initialize';
    }

    public function params(): array
    {
        return [
            'protocolVersion' => $this->protocolVersion->value,
            'capabilities' => $this->capabilities,
            'clientInfo' => $this->clientInfo->toArray(),
        ];
    }

    public function handle(Protocol $protocol): InitializeResult
    {
        return InitializeResult::from($protocol->dispatch($this));
    }
}
