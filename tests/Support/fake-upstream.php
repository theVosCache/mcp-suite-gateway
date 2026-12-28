<?php

declare(strict_types=1);

/*
 * The fake upstream MCP server of the tests (grown from the spike), over stdio (`php fake.php`) or HTTP (`php -S 127.0.0.1:8765 fake.php`, the
 * token in FAKE_TOKEN, as a bearer or an X-Api-Key header; `?sse=1` answers as an SSE stream). Tools:
 *   echo         returns its text
 *   slow         sleeps `seconds`, then answers
 *   notify       sends notifications/tools/list_changed and notifications/message before its answer
 *   elicit       sends an elicitation/create request to the client before its answer (and waits for a reply on stdio)
 *   die          exits the process without answering (stdio)
 *   remember     keeps `value` in this process
 *   recall       returns what this process remembered
 *   pid          returns this process's pid
 *   args         returns its arguments exactly as they came (empty objects stay {})
 *   meta         returns the _meta of its call
 *   nested       returns structuredContent with an empty object in it
 *   later        answers at once, then sends tools/list_changed `seconds` later (stdio)
 *   progress     sends two notifications/progress for the call's progressToken before its answer
 *   sample       sends a sampling/createMessage request to the client before its answer
 * After `notify` (stdio), tools/list also holds the tool `extra`.
 * Extra arguments (such as --marker=<home>) are ignored: tests use them to find the process with pgrep.
 */

const FAKE_LONG_TOOL = 'a_tool_whose_name_is_very_long_on_purpose_so_that_the_full_name_in_claude_code_would_pass_one_hundred_and_twenty_eight';

function fake_tools(): array
{
    $object = ['type' => 'object', 'properties' => new stdClass];

    return [
        ['name' => 'echo', 'description' => 'Returns text.', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => true], '_meta' => ['anthropic/maxResultSizeChars' => 100000]],
        ['name' => 'slow', 'description' => 'Sleeps.', 'inputSchema' => ['type' => 'object', 'properties' => ['seconds' => ['type' => 'number']]]],
        ['name' => 'notify', 'description' => 'Sends notifications first.', 'inputSchema' => $object],
        ['name' => 'elicit', 'description' => 'Asks the client a question first.', 'inputSchema' => $object],
        ['name' => 'die', 'description' => 'Exits.', 'inputSchema' => $object],
        ['name' => 'remember', 'description' => 'Keeps a value in this process.', 'inputSchema' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]]],
        ['name' => 'recall', 'description' => 'Returns the kept value.', 'inputSchema' => $object, 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'pid', 'description' => 'Returns the process id.', 'inputSchema' => $object, 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'args', 'description' => 'Returns its arguments as they came.', 'inputSchema' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'object', 'properties' => new stdClass]]], '_meta' => new stdClass],
        ['name' => 'meta', 'description' => 'Returns the _meta of its call.', 'inputSchema' => $object],
        ['name' => 'nested', 'description' => 'Returns an empty object inside structuredContent.', 'inputSchema' => $object, 'outputSchema' => ['type' => 'object', 'properties' => ['empty' => ['type' => 'object']]]],
        ['name' => 'later', 'description' => 'Sends tools/list_changed later.', 'inputSchema' => ['type' => 'object', 'properties' => ['seconds' => ['type' => 'number']]]],
        ['name' => 'progress', 'description' => 'Reports progress.', 'inputSchema' => $object],
        ['name' => 'sample', 'description' => 'Asks the client for a sampling request first.', 'inputSchema' => $object],
        ['name' => FAKE_LONG_TOOL, 'description' => 'A tool with a 120-character name.', 'inputSchema' => $object],
        ...(($GLOBALS['fake_extra'] ?? false) ? [['name' => 'extra', 'description' => 'Appears after notify.', 'inputSchema' => $object]] : []),
    ];
}

function fake_text(int|string $id, string $text, array $extra = []): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], ...$extra]];
}

/**
 * @param  callable(array): void  $send  sends one message
 * @param  callable(): ?array  $read  reads one message (stdio only)
 */
function fake_handle(array $msg, callable $send, ?callable $read = null): void
{
    $id = $msg['id'] ?? null;
    $method = $msg['method'] ?? '';
    if ($id === null) {
        return;
    }

    switch ($method) {
        case 'initialize':
            $send(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => $msg['params']['protocolVersion'] ?? '2025-11-25',
                'capabilities' => ['tools' => ['listChanged' => true], 'logging' => new stdClass],
                'serverInfo' => ['name' => 'fake-upstream', 'version' => '0.0.1'],
                'instructions' => 'Fake upstream for the gateway tests.',
            ]]);
            break;
        case 'server/discover':
            // Only with --discover: a server on the protocol without an initialize (2026-07-28).
            $send(in_array('--discover', $_SERVER['argv'] ?? [], true)
                ? ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass], 'resultType' => 'complete']]
                : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]);
            break;
        case 'ping':
            $send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass]);
            break;
        case 'tools/list':
            $send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => fake_tools()]]);
            break;
        case 'tools/call':
            $args = $msg['params']['arguments'] ?? [];
            switch ($msg['params']['name'] ?? '') {
                case 'echo':
                    $send(fake_text($id, (string) ($args['text'] ?? ''), ['structuredContent' => ['text' => (string) ($args['text'] ?? '')], '_meta' => ['fake/seen' => true]]));
                    break;
                case 'slow':
                    usleep((int) (((float) ($args['seconds'] ?? 1)) * 1_000_000));
                    $send(fake_text($id, 'slept'));
                    break;
                case 'notify':
                    $GLOBALS['fake_extra'] = true;
                    $send(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']);
                    $send(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['level' => 'info', 'data' => 'hello from upstream']]);
                    $send(fake_text($id, 'notified'));
                    break;
                case 'elicit':
                    $send(['jsonrpc' => '2.0', 'id' => 'elicit-1', 'method' => 'elicitation/create', 'params' => ['message' => 'Sure?', 'requestedSchema' => ['type' => 'object', 'properties' => new stdClass]]]);
                    $reply = $read ? $read() : null;
                    $send(fake_text($id, 'client answered: '.json_encode($reply)));
                    break;
                case 'die':
                    exit(3);
                case 'remember':
                    $GLOBALS['fake_memory'] = (string) ($args['value'] ?? '');
                    $send(fake_text($id, 'remembered'));
                    break;
                case 'recall':
                    $send(fake_text($id, (string) ($GLOBALS['fake_memory'] ?? '')));
                    break;
                case FAKE_LONG_TOOL:
                    $send(fake_text($id, 'long name works'));
                    break;
                case 'pid':
                    $send(fake_text($id, (string) getmypid()));
                    break;
                case 'args':
                    $raw = json_decode($GLOBALS['fake_raw'] ?? '{}', false);
                    $send(fake_text($id, json_encode($raw->params->arguments ?? new stdClass, JSON_UNESCAPED_SLASHES)));
                    break;
                case 'meta':
                    $send(fake_text($id, json_encode($msg['params']['_meta'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                    break;
                case 'later':
                    $GLOBALS['fake_scheduled'][] = [microtime(true) + (float) ($args['seconds'] ?? 1), ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']];
                    $send(fake_text($id, 'later'));
                    break;
                case 'progress':
                    $token = $msg['params']['_meta']['progressToken'] ?? null;
                    if ($token !== null) {
                        $send(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => $token, 'progress' => 1, 'total' => 2]]);
                        $send(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => $token, 'progress' => 2, 'total' => 2]]);
                    }
                    $send(fake_text($id, 'progressed'));
                    break;
                case 'sample':
                    $send(['jsonrpc' => '2.0', 'id' => 'sample-1', 'method' => 'sampling/createMessage', 'params' => ['messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hi?']]], 'maxTokens' => 10]]);
                    $reply = $read ? $read() : null;
                    $send(fake_text($id, 'client answered: '.json_encode($reply)));
                    break;
                case 'nested':
                    $send(fake_text($id, 'nested', ['structuredContent' => ['empty' => new stdClass, 'list' => []], '_meta' => new stdClass]));
                    break;
                default:
                    $send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tool']]);
            }
            break;
        default:
            $send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => "Method not found: {$method}"]]);
    }
}

if (defined('FAKE_UPSTREAM_LIBRARY')) {
    return; // included for its functions (fake-oauth.php)
}

if (PHP_SAPI === 'cli') {
    $send = function (array $m): void {
        fwrite(STDOUT, json_encode($m, JSON_UNESCAPED_SLASHES)."\n");
        fflush(STDOUT);
    };
    // Unbuffered: a second line must never wait in PHP's buffer where stream_select cannot see it.
    stream_set_read_buffer(STDIN, 0);
    // Reads one message; meanwhile sends what `later` scheduled when its time comes.
    $read = function () use ($send): ?array {
        while (true) {
            foreach ($GLOBALS['fake_scheduled'] ?? [] as $index => [$at, $message]) {
                if (microtime(true) >= $at) {
                    $send($message);
                    unset($GLOBALS['fake_scheduled'][$index]);
                }
            }
            $streams = [STDIN];
            $none = null;
            if (stream_select($streams, $none, $none, 0, 50_000) > 0) {
                break;
            }
        }
        $line = fgets(STDIN);
        if ($line === false) {
            return null;
        }
        $GLOBALS['fake_raw'] = trim($line);

        return json_decode(trim($line), true);
    };
    while (($msg = $read()) !== null) {
        if (is_array($msg)) {
            fake_handle($msg, $send, $read);
        }
    }
    exit(0);
}

// HTTP (php -S): one POST is one message. Answers as JSON, or as an SSE stream when the request asks for
// ?sse=1, so notifications and server requests can go out before the answer.
$token = getenv('FAKE_TOKEN') ?: 'spike-token';
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== "Bearer {$token}" && ($_SERVER['HTTP_X_API_KEY'] ?? '') !== $token) {
    http_response_code(401);
    header('WWW-Authenticate: Bearer realm="fake"');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    http_response_code(204);
    exit;
}
$msg = json_decode((string) file_get_contents('php://input'), true);
if (! is_array($msg) || ! isset($msg['id'])) {
    http_response_code(202);
    exit;
}
$sse = isset($_GET['sse']);
$out = [];
fake_handle($msg, function (array $m) use (&$out): void {
    $out[] = $m;
});
if (($msg['method'] ?? '') === 'initialize') {
    header('Mcp-Session-Id: fake-session-1');
}
if ($sse) {
    header('Content-Type: text/event-stream');
    foreach ($out as $m) {
        echo 'data: '.json_encode($m, JSON_UNESCAPED_SLASHES)."\n\n";
    }
} else {
    header('Content-Type: application/json');
    echo json_encode(end($out), JSON_UNESCAPED_SLASHES);
}
