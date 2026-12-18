<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use stdClass;

/**
 * What the gateway does with what an upstream sends on its own: notifications, and requests to the client
 * (elicitation, sampling, roots). Frames come as decoded from the upstream's own line, so {} stays an object.
 */
interface UpstreamHandler
{
    public function notification(string $server, stdClass $frame): void;

    /**
     * @return stdClass the answer to send back: an object with `result` or `error`
     */
    public function request(string $server, stdClass $frame): stdClass;

    /**
     * The capabilities to declare to upstreams: what the session's client can answer.
     */
    public function clientCapabilities(): stdClass;
}
