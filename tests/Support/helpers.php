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
