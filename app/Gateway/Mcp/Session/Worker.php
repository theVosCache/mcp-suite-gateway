<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Session;

use App\Gateway\Mcp\Upstream\Upstreams;
use stdClass;
use Throwable;

/**
 * A session's worker loop: reads JSON-RPC lines from the session's socket, lets the session server answer, writes
 * the answers back. Between messages it reads what upstreams sent on their own and the service's events, so a
 * notification reaches the session within a fraction of a second. Ends when the session closes (EOF) or on
 * SIGTERM, and then closes its upstream processes at once.
 */
final class Worker
{
    private bool $stopping = false;

    /** A message is being handled, which can take as long as an upstream's call. */
    private bool $busy = false;

    private string $buffer = '';

    /** @var list<string> lines that came while the worker waited for the client's answer to a request */
    private array $pending = [];

    private int $nextRequest = 1;

    /**
     * @param  resource  $session  the session's socket (fd 3)
     */
    public function __construct(
        private $session,
        private readonly SessionServer $server,
        private readonly Upstreams $upstreams,
        private readonly ServiceLink $link,
    ) {}

    public function run(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, $this->stop(...));
            pcntl_signal(SIGINT, $this->stop(...));
        }
        stream_set_read_buffer($this->session, 0);
        $this->server->connect($this->send(...), $this->ask(...));
        try {
            $this->link->subscribe(['tools.changed']);
        } catch (Throwable $exception) {
            fwrite(STDERR, "worker {$this->link->session}: cannot subscribe to service events: {$exception->getMessage()}\n");
        }

        while (! $this->stopping) {
            while ($this->pending !== [] && ! $this->stopping) {
                $this->handle((string) array_shift($this->pending));
            }

            $service = $this->link->stream();
            $read = $service === null ? [$this->session] : [$this->session, $service];
            $write = $except = null;
            $wait = $this->upstreams->connected() === [] ? 500_000 : 100_000;
            $ready = @stream_select($read, $write, $except, 0, $wait);

            if ($ready !== false && in_array($this->session, $read, true)) {
                foreach ($this->readSession() as $line) {
                    $this->handle($line);
                }
            }
            foreach ($this->link->events() as $event) {
                $this->server->serviceEvent($event);
            }
            $this->server->tick();
            $this->server->flush();
        }

        $this->upstreams->disconnectAll();
    }

    /** The user closed the session, or the service stops: also in the middle of a call. */
    private function stop(): void
    {
        $this->stopping = true;
        if ($this->busy) {
            $this->upstreams->disconnectAll();
            exit(0);
        }
    }

    /**
     * Complete lines from the session; sets stopping at EOF.
     *
     * @return list<string>
     */
    private function readSession(): array
    {
        $chunk = fread($this->session, 65536);
        if ($chunk === false || $chunk === '') {
            if (feof($this->session)) {
                $this->stopping = true;
            }

            return [];
        }
        $this->buffer .= $chunk;
        $lines = [];
        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = trim(substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 1);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function handle(string $line): void
    {
        $message = json_decode($line, true);
        $raw = json_decode($line);
        if (! is_array($message) || ! $raw instanceof stdClass) {
            $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error: one JSON-RPC message per line.']]);

            return;
        }
        $this->busy = true;
        try {
            $answers = $this->server->handle($message, $raw);
        } finally {
            $this->busy = false;
        }
        foreach ($answers as $answer) {
            $this->send($answer);
        }
    }

    /**
     * Sends a request to the session's client (an upstream's elicitation or sampling) and waits for its answer.
     * Other messages that come meanwhile are handled afterwards.
     *
     * @return stdClass with `result` or `error`
     */
    private function ask(string $method, stdClass $params): stdClass
    {
        $id = 'gateway-'.$this->nextRequest++;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);

        while (! $this->stopping) {
            $read = [$this->session];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) < 1) {
                continue;
            }
            foreach ($this->readSession() as $line) {
                $message = json_decode($line);
                if ($message instanceof stdClass && ($message->id ?? null) === $id && ! isset($message->method)) {
                    return property_exists($message, 'error')
                        ? (object) ['error' => $message->error]
                        : (object) ['result' => $message->result ?? new stdClass];
                }
                $this->pending[] = $line;
            }
        }

        return (object) ['error' => (object) ['code' => -32000, 'message' => 'The session ended before its client answered.']];
    }

    /**
     * @param  array<string, mixed>|stdClass  $message
     */
    private function send(array|stdClass $message): void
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
