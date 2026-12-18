<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\NegotiatedConnection;
use Laravel\Mcp\Client\Protocol;
use Laravel\Mcp\Client\Schema\InitializeResult;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Enums\ProtocolHandshake;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Schema\Implementation;
use stdClass;

/**
 * laravel/mcp's protocol with what it drops (spike, section 3): notifications go to the handler instead of being
 * skipped, server requests are answered by the handler (forwarded to the session's client) instead of refused, and
 * the client capabilities are the session client's. idle() reads what an upstream sent between calls.
 */
final class GatewayProtocol extends Protocol
{
    public function __construct(
        RecordingTransport $transport,
        Implementation $clientInfo,
        private readonly string $server,
        private readonly UpstreamHandler $handler,
    ) {
        parent::__construct($transport, $clientInfo);
        if ($transport->inner instanceof GatewayHttpTransport) {
            $transport->inner->onServerRequest(function (string $line): void {
                $frame = json_decode($line);
                if ($frame instanceof stdClass) {
                    $this->frame($frame);
                }
            });
        }
    }

    /**
     * Handles the lines an upstream wrote while no call was running.
     */
    public function idle(): void
    {
        $transport = $this->transport;
        if (! $transport instanceof RecordingTransport || ! $transport->inner instanceof GatewayStdioTransport) {
            return;
        }
        foreach ($transport->inner->poll() as $line) {
            $frame = json_decode($line);
            if ($frame instanceof stdClass && is_string($frame->method ?? null)) {
                $this->frame($frame);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $frame  as laravel/mcp decoded it; the recorded line is used instead
     */
    protected function handleServerRequest(array $frame): void
    {
        if (! is_string($frame['method'] ?? null)) {
            return; // an answer
        }
        $transport = $this->transport;
        $raw = $transport instanceof RecordingTransport ? json_decode((string) $transport->lastReceived()) : null;
        $this->frame($raw instanceof stdClass ? $raw : (object) $frame);
    }

    protected function initialize(ProtocolVersion $protocolVersion, bool $pinned = false): NegotiatedConnection
    {
        $result = InitializeResult::from($this->attempt(
            new GatewayInitialize($this->clientInfo, $protocolVersion, $this->handler->clientCapabilities()),
            $protocolVersion,
        ));
        $settled = ProtocolVersion::from($result->protocolVersion);

        if ($pinned && $settled !== $protocolVersion) {
            throw new ClientException(sprintf('The server settled on protocol version [%s] while [%s] was requested.', $settled->value, $protocolVersion->value));
        }

        $this->notify('notifications/initialized', $settled);

        return new NegotiatedConnection($settled, $result);
    }

    /**
     * @param  Method<mixed>  $method
     * @return array<string, mixed>
     */
    protected function params(Method $method, ProtocolVersion $protocolVersion): array
    {
        $params = parent::params($method, $protocolVersion);
        if ($protocolVersion->handshake() === ProtocolHandshake::Discovery && is_array($params['_meta'] ?? null)) {
            $params['_meta'][MetaKey::CLIENT_CAPABILITIES->value] = $this->handler->clientCapabilities();
        }

        return $params;
    }

    private function frame(stdClass $frame): void
    {
        $id = $frame->id ?? null;
        if (! is_int($id) && ! is_string($id)) {
            $this->handler->notification($this->server, $frame);

            return;
        }
        if (($frame->method ?? null) === 'ping') {
            $answer = (object) ['result' => new stdClass];
        } else {
            $answer = $this->handler->request($this->server, $frame);
        }
        $response = (object) ['jsonrpc' => '2.0', 'id' => $id];
        if (property_exists($answer, 'error')) {
            $response->error = $answer->error;
        } else {
            $response->result = $answer->result ?? new stdClass;
        }
        $this->transport->send((string) json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
