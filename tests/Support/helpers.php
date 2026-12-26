<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/** The name of the fake upstream's tool whose name is 118 characters long. */
const FAKE_LONG_TOOL_NAME = 'a_tool_whose_name_is_very_long_on_purpose_so_that_the_full_name_in_claude_code_would_pass_one_hundred_and_twenty_eight';

/**
 * The fake upstream as a stdio server, marked with the test's home so pgrep finds only this test's processes.
 */
function fakeServer(string $home, string $name = 'fake'): array
{
    return ['name' => $name, 'type' => 'stdio', 'command' => PHP_BINARY, 'args' => [__DIR__.'/fake-upstream.php', "--marker={$home}/{$name}"]];
}

/** How many fake upstream processes of this test (and server) run. */
function fakeProcesses(string $home, string $name = 'fake'): int
{
    $pgrep = new Process(['pgrep', '-f', "marker={$home}/{$name}"]);
    $pgrep->run();

    return count(array_filter(explode("\n", trim($pgrep->getOutput()))));
}

/** The fake upstream's own answer to tools/list. */
function fakeToolsDirect(): array
{
    $process = new Process([PHP_BINARY, __DIR__.'/fake-upstream.php'], null, null, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])."\n");
    $process->run();

    return json_decode(trim($process->getOutput()), true)['result']['tools'];
}

/** The moment "now" is in the tests of the TUI. */
const TUI_NOW = 1_798_279_200;

/** A time as the service gives it, this many seconds before TUI_NOW. */
function secondsAgo(int $seconds): string
{
    return gmdate('Y-m-d\TH:i:s\Z', TUI_NOW - $seconds);
}

/**
 * A session as session.list gives it: opened $number minutes before the first, with two calls.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function listedSession(int $number, array $values = []): array
{
    return [
        'id' => sprintf('s-%06d', $number), 'name' => "Session {$number}", 'folder' => '/code/shop', 'client' => 'claude-code', 'pid' => 10, 'client_pid' => 11,
        'allow' => null, 'profile' => 'mdv', 'connected' => ['fake'], 'started_at' => secondsAgo(7200 - $number * 60), 'last_call_at' => secondsAgo(120), 'running' => null, 'calls' => 2, 'errors' => 1,
        'recent_calls' => [
            ['at' => secondsAgo(120), 'server' => 'fake', 'tool' => 'echo', 'ok' => true, 'duration_ms' => 5],
            ['at' => secondsAgo(4000), 'server' => 'other', 'tool' => 'search', 'ok' => false, 'duration_ms' => 5],
        ],
        ...$values,
    ];
}
