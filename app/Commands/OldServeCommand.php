<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;

/**
 * `serve`, the name of `serve:start` up to 0.5.0. A launchd agent that an older version installed still runs it after an
 * update; without it launchd would start the gateway over and over without a service.
 */
final class OldServeCommand extends Command
{
    protected $signature = 'serve';

    protected $description = 'The old name of serve:start';

    protected $hidden = true;

    public function handle(): int
    {
        return $this->call('serve:start');
    }
}
