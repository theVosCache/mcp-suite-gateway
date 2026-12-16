<?php

declare(strict_types=1);

namespace App\Commands;

final class SessionCloseCommand extends GatewayCommand
{
    protected $signature = 'session:close {session : The session id (see session:list)}';

    protected $description = 'End a session: its worker and its upstream processes stop';

    public function handle(): int
    {
        if ($this->callService('session.close', ['session' => $this->argument('session')]) === null) {
            return self::FAILURE;
        }
        $this->info("Closed session {$this->argument('session')}.");

        return self::SUCCESS;
    }
}
