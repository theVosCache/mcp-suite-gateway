<?php

declare(strict_types=1);

namespace App\Commands;

final class LogTailCommand extends GatewayCommand
{
    protected $signature = 'log:tail {kind=calls : calls or gateway} {--lines=30 : How many lines}';

    protected $description = 'Show the end of the call log or the gateway log';

    public function handle(): int
    {
        $answer = $this->callService('log.tail', ['kind' => $this->argument('kind'), 'lines' => (int) $this->option('lines')]);
        if ($answer === null) {
            return self::FAILURE;
        }
        if ($answer['lines'] === []) {
            $this->line("The {$answer['kind']} log is empty.");
        }
        foreach ($answer['lines'] as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
