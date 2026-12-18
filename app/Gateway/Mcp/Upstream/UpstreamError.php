<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use RuntimeException;

/**
 * A JSON-RPC error for the session: an upstream's own error passed on, or one of the gateway's front (method not
 * found).
 */
final class UpstreamError extends RuntimeException {}
