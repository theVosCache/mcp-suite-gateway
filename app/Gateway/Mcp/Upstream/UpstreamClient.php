<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client;
use Laravel\Mcp\Schema\Implementation;
use stdClass;

/**
 * laravel/mcp's client on the gateway's protocol: raw requests (tool lists and results reach the session exactly as
 * the upstream sent them, empty objects too), notifications and server requests to a handler, reading between calls.
 */
final class UpstreamClient extends Client
{
    public function __construct(private readonly RecordingTransport $recorder, Implementation $clientInfo, string $server, UpstreamHandler $handler)
    {
        parent::__construct($this->recorder, $clientInfo);
        $this->protocol = new GatewayProtocol($this->recorder, $clientInfo, $server, $handler);
    }

    public function transport(): RecordingTransport
    {
        return $this->recorder;
    }

    /** The upstream process's pid (stdio, while it runs). */
    public function pid(): ?int
    {
        return $this->recorder->inner instanceof GatewayStdioTransport ? $this->recorder->inner->pid() : null;
    }

    /** Handles what the upstream sent while no call was running. */
    public function idle(): void
    {
        if ($this->protocol instanceof GatewayProtocol && $this->protocol->connected()) {
            $this->protocol->idle();
        }
    }

    /**
     * @param  array<string, mixed>|stdClass  $params
     * @return stdClass the result as the upstream sent it (JSON objects as stdClass)
     */
    public function request(string $method, array|stdClass $params = []): stdClass
    {
        $decoded = (new RawRequest($method, (array) $params))->handle($this->protocol);
        $raw = $this->recorder->lastReceived();
        $message = $raw === null ? null : json_decode($raw);
        if ($message instanceof stdClass && ($message->result ?? null) instanceof stdClass) {
            return $message->result;
        }

        // The recorded line was not the answer (should not happen): fall back to laravel/mcp's decoding.
        $fallback = json_decode((string) json_encode($decoded, JSON_FORCE_OBJECT));

        return $fallback instanceof stdClass ? $fallback : new stdClass;
    }

    /**
     * Every tool, through all pages, as the upstream sent them.
     *
     * @return list<stdClass>
     */
    public function listTools(): array
    {
        $tools = [];
        $cursor = null;
        do {
            $page = $this->request('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            foreach (is_array($page->tools ?? null) ? $page->tools : [] as $tool) {
                if ($tool instanceof stdClass && is_string($tool->name ?? null)) {
                    $tools[] = $tool;
                }
            }
            $cursor = is_string($page->nextCursor ?? null) && $page->nextCursor !== '' ? $page->nextCursor : null;
        } while ($cursor !== null);

        return $tools;
    }
}
