<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;

/**
 * `stop`, the name of `serve:stop` up to 0.5.0. Without it `mcp-gateway stop` only prints the list of commands and
 * succeeds, while the service goes on; the `status` of an older version still says to run it.
 */
final class OldStopCommand extends Command
{
    protected $signature = 'stop';

    protected $description = 'The old name of serve:stop';

    protected $hidden = true;

    public function handle(): int
    {
        return $this->call('serve:stop');
    }
}
