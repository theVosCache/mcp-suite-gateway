<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The fake upstream over HTTP (`php -S` on a free local port), stopped after the test.
 */
final class FakeHttpUpstream
{
    private Process $process;

    public readonly string $url;

    public function __construct(string $token)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port.');
        }
        $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);

        $this->url = "http://127.0.0.1:{$port}/mcp";
        $this->process = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Support/fake-upstream.php'], null, ['FAKE_TOKEN' => $token]);
        $this->process->start();
        GatewayProcesses::waitFor(function () use ($port): bool {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if ($socket === false) {
                return false;
            }
            fclose($socket);

            return true;
        }, 5);
    }

    public function __destruct()
    {
        $this->process->stop(1);
    }
}
