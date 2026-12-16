<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The fake OAuth-protected MCP server (tests/Support/fake-oauth.php) on a free local port, stopped after the test.
 */
final class FakeOAuthServer
{
    private Process $process;

    public readonly string $base;

    public readonly string $dir;

    public function __construct(int $expires = 3600)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port.');
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $this->dir = sys_get_temp_dir().'/mgw-oauth-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->base = "http://127.0.0.1:{$port}";
        $this->process = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/fake-oauth.php'], null, ['FAKE_OAUTH_DIR' => $this->dir, 'FAKE_OAUTH_EXPIRES' => (string) $expires]);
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

    public function url(): string
    {
        return $this->base.'/mcp';
    }

    /**
     * Plays the browser: opens the login link, follows the redirect to the gateway's loopback listener.
     *
     * @return string what the listener answered
     */
    public function browse(string $link): string
    {
        $context = stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true]]);
        @file_get_contents($link, false, $context);
        $location = null;
        foreach ($http_response_header ?? [] as $header) {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }
        if ($location === null) {
            throw new RuntimeException('The authorize endpoint did not redirect.');
        }

        return (string) @file_get_contents($location, false, stream_context_create(['http' => ['ignore_errors' => true]]));
    }

    /** How many refresh requests the token endpoint got. */
    public function refreshes(): int
    {
        $count = 0;
        foreach (file($this->dir.'/requests.jsonl') ?: [] as $line) {
            if ((json_decode($line, true)['grant_type'] ?? null) === 'refresh_token') {
                $count++;
            }
        }

        return $count;
    }

    public function revoke(): void
    {
        file_get_contents($this->base.'/control/revoke');
    }

    public function __destruct()
    {
        $this->process->stop(1);
        exec('rm -rf '.escapeshellarg($this->dir));
    }
}
