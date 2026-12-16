<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The one MCP entry in a client's config: connects to the service (starting it when needed), opens a session, then
 * copies bytes between stdin/stdout and the session's worker until either side closes. Nothing else is ever
 * written on stdout: it is the protocol.
 */
final class McpCommand extends Command
{
    protected $signature = 'mcp {--allow= : The profiles this entry may use, comma-separated (default: all)}';

    protected $description = 'The MCP server for Claude Code, Codex and other clients (stdio)';

    public function handle(ServiceDefinition $definition): int
    {
        $allow = $this->option('allow');
        $client = $definition->client(['client' => 'session', 'name' => 'mcp-gateway mcp']);
        try {
            $client->call('session.open', [
                'allow' => is_string($allow) ? $allow : null,
                'client_pid' => function_exists('posix_getppid') ? posix_getppid() : null,
            ]);
        } catch (ServiceError|RuntimeException $exception) {
            fwrite(STDERR, "mcp-gateway: {$exception->getMessage()}\n");

            return self::FAILURE;
        }

        $socket = $client->stream();
        $input = fopen('php://stdin', 'r');
        $output = fopen('php://stdout', 'w');
        if (! is_resource($socket) || $input === false || $output === false) {
            fwrite(STDERR, "mcp-gateway: the session has no connection.\n");

            return self::FAILURE;
        }
        stream_set_read_buffer($input, 0);
        stream_set_read_buffer($socket, 0);

        $this->relay($input, $output, $socket);

        return self::SUCCESS;
    }

    /**
     * @param  resource  $input
     * @param  resource  $output
     * @param  resource  $socket
     */
    private function relay($input, $output, $socket): void
    {
        while (true) {
            $read = [$input, $socket];
            $write = $except = null;
            if (@stream_select($read, $write, $except, null) === false) {
                continue;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        // stdin closed (the client ended the session) or the worker went away.
                        fclose($socket);

                        return;
                    }

                    continue;
                }
                $target = $stream === $input ? $socket : $output;
                if (! self::writeAll($target, $chunk)) {
                    fclose($socket);

                    return;
                }
                if ($target === $output) {
                    fflush($output);
                }
            }
        }
    }

    /**
     * @param  resource  $stream
     */
    private static function writeAll($stream, string $data): bool
    {
        while ($data !== '') {
            $written = @fwrite($stream, $data);
            if ($written === false || $written === 0) {
                return false;
            }
            $data = substr($data, $written);
        }

        return true;
    }
}
