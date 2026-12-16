<?php

declare(strict_types=1);

/*
 * The fake upstream MCP server of the tests (grown from the spike), over stdio (`php fake.php`) or HTTP (`php -S 127.0.0.1:8765 fake.php`, bearer
 * token in FAKE_TOKEN). Tools:
 *   echo         returns its text
 *   slow         sleeps `seconds`, then answers
 *   notify       sends notifications/tools/list_changed and notifications/message before its answer
 *   elicit       sends an elicitation/create request to the client before its answer (and waits for a reply on stdio)
 *   die          exits the process without answering (stdio)
 */

function fake_tools(): array
{
    $object = ['type' => 'object', 'properties' => new stdClass];

    return [
        ['name' => 'echo', 'description' => 'Returns text.', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => true], '_meta' => ['anthropic/maxResultSizeChars' => 100000]],
        ['name' => 'slow', 'description' => 'Sleeps.', 'inputSchema' => ['type' => 'object', 'properties' => ['seconds' => ['type' => 'number']]]],
        ['name' => 'notify', 'description' => 'Sends notifications first.', 'inputSchema' => $object],
        ['name' => 'elicit', 'description' => 'Asks the client a question first.', 'inputSchema' => $object],
        ['name' => 'die', 'description' => 'Exits.', 'inputSchema' => $object],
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
                default:
                    $send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tool']]);
            }
            break;
        default:
            $send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => "Method not found: {$method}"]]);
    }
}

if (PHP_SAPI === 'cli') {
    $send = function (array $m): void {
        fwrite(STDOUT, json_encode($m, JSON_UNESCAPED_SLASHES)."\n");
        fflush(STDOUT);
    };
    $read = function (): ?array {
        $line = fgets(STDIN);

        return $line === false ? null : json_decode(trim($line), true);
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
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== "Bearer {$token}") {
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
