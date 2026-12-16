<?php

declare(strict_types=1);

namespace App\Worker;

use stdClass;

/**
 * A session's worker loop: reads JSON-RPC lines from the session's socket, lets the session server answer, writes
 * the answers back. Ends when the session closes (EOF) or on SIGTERM, and then closes its upstream processes at once.
 */
final class Worker
{
    private bool $stopping = false;

    /**
     * @param  resource  $session  the session's socket (fd 3)
     */
    public function __construct(
        private $session,
        private readonly SessionServer $server,
        private readonly Upstreams $upstreams,
    ) {}

    public function run(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function (): void {
                $this->stopping = true;
            });
            pcntl_signal(SIGINT, function (): void {
                $this->stopping = true;
            });
        }
        stream_set_read_buffer($this->session, 0);

        $buffer = '';
        while (! $this->stopping) {
            $read = [$this->session];
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 1);
            if ($ready === false || $ready === 0) {
                continue; // a signal, or a second without input
            }
            $chunk = fread($this->session, 65536);
            if ($chunk === false || $chunk === '') {
                if (feof($this->session)) {
                    break;
                }

                continue;
            }
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);
                if ($line !== '') {
                    $this->handle($line);
                }
            }
        }

        $this->upstreams->disconnectAll();
    }

    private function handle(string $line): void
    {
        $message = json_decode($line, true);
        $raw = json_decode($line);
        if (! is_array($message) || ! $raw instanceof stdClass) {
            $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error: one JSON-RPC message per line.']]);

            return;
        }
        foreach ($this->server->handle($message, $raw) as $answer) {
            $this->send($answer);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function send(array $message): void
    {
        $line = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        $offset = 0;
        while ($offset < strlen($line)) {
            $written = @fwrite($this->session, substr($line, $offset));
            if ($written === false || $written === 0) {
                $this->stopping = true;

                return;
            }
            $offset += $written;
        }
    }
}
