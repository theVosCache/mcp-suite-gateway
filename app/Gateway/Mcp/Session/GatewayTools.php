<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Session;

use stdClass;

/**
 * The gateway's own tools, always present and always loaded (Claude Code defers the upstream tools to tool search).
 */
final class GatewayTools
{
    private const string NAME = 'What this session works on, in two to five words the user recognises, at most 40 characters, such as "LAN-1200 order mapping" or "Gateway session cards". Not the name of the AI or the profile; when the work is not clear yet, give no name and call gateway_name as soon as it is. No secrets or personal data.';

    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        $empty = ['type' => 'object', 'properties' => new stdClass];
        $meta = ['anthropic/alwaysLoad' => true];

        return [
            [
                'name' => 'gateway_profiles',
                'title' => 'Gateway profiles',
                'description' => 'The profiles this session may use, with their servers and whether each is connected.',
                'inputSchema' => $empty,
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                '_meta' => $meta,
            ],
            [
                'name' => 'gateway_use',
                'title' => 'Use a profile',
                'description' => 'Pick the profile (or profiles) this session uses. Give session_name too, so the user can tell their sessions apart. The servers\' tools are then listed as <server>__<tool>; the answer names them and gives the servers\' instructions.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => [
                            'description' => 'One profile name, or a list of names to join.',
                            'anyOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]],
                        ],
                        'session_name' => ['type' => 'string', 'description' => self::NAME],
                    ],
                    'required' => ['profile'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
                '_meta' => $meta,
            ],
            [
                'name' => 'gateway_name',
                'title' => 'Name this session',
                'description' => 'Give this session a name, or a new one when its work changes. The user sees it in the gateway\'s screen, where several sessions run side by side.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string', 'description' => self::NAME]],
                    'required' => ['name'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
                '_meta' => $meta,
            ],
            [
                'name' => 'gateway_status',
                'title' => 'Gateway status',
                'description' => 'What this session uses: its profile, the connected servers and the logins that are needed.',
                'inputSchema' => $empty,
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                '_meta' => $meta,
            ],
            [
                'name' => 'gateway_login',
                'title' => 'Log in to a server',
                'description' => 'Start the OAuth login of a server of this session\'s profile and get the link the user opens in a browser. The login finishes there; then the server\'s tools work.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['server' => ['type' => 'string', 'description' => 'The server, such as crm.']],
                    'required' => ['server'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true],
                '_meta' => $meta,
            ],
            [
                'name' => 'gateway_call',
                'title' => 'Call an upstream tool',
                'description' => 'Run a tool of this session\'s profile by server and tool name, for clients that do not refresh their tool list. Prefer the <server>__<tool> tools when they are listed.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'server' => ['type' => 'string', 'description' => 'The server, such as aibus.'],
                        'tool' => ['type' => 'string', 'description' => 'The tool\'s own name on that server, such as bus_post.'],
                        'arguments' => ['type' => 'object', 'description' => 'The tool\'s arguments.'],
                    ],
                    'required' => ['server', 'tool'],
                ],
                'annotations' => ['readOnlyHint' => false, 'openWorldHint' => true],
                '_meta' => $meta,
            ],
        ];
    }
}
