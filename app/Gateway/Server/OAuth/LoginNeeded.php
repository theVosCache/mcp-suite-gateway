<?php

declare(strict_types=1);

namespace App\Gateway\Server\OAuth;

use RuntimeException;

/**
 * A server's OAuth login is missing or no longer works; the message says what to do.
 */
final class LoginNeeded extends RuntimeException
{
    public function __construct(public readonly string $server, bool $before = true)
    {
        parent::__construct($before
            ? "{$server} needs a new login: run `mcp-gateway login {$server}`, or call gateway_login."
            : "{$server} needs a login: run `mcp-gateway login {$server}`, or call gateway_login.");
    }
}
