<?php

declare(strict_types=1);

namespace App\Gateway\Mcp\Upstream;

use Laravel\Mcp\Client\Transport\StdioTransport;
use Symfony\Component\Process\Process;

/**
 * laravel/mcp's stdio transport, readable between calls: poll() takes the lines an upstream wrote while nothing was
 * asked (notifications), and pid() tells a restarted process from the old one.
 */
final class GatewayStdioTransport extends StdioTransport
{
    public function pid(): ?int
    {
        return $this->process instanceof Process && $this->process->isRunning() ? $this->process->getPid() : null;
    }

    /**
     * The complete lines the upstream wrote since the last read, without waiting.
     *
     * @return list<string>
     */
    public function poll(): array
    {
        if ($this->process instanceof Process) {
            $this->buffer .= $this->process->getIncrementalOutput();
            $this->process->clearOutput();
        }
        $lines = [];
        while (($line = $this->popLine()) !== null) {
            $lines[] = $line;
        }

        return $lines;
    }
}
