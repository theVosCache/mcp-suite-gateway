<?php

declare(strict_types=1);

namespace App\Commands;

use App\Gateway\SessionName;

final class SessionListCommand extends GatewayCommand
{
    protected $signature = 'session:list {--json : The sessions as JSON}';

    protected $description = 'List the sessions: name, folder, client, profile, connected servers, last call';

    public function handle(): int
    {
        $answer = $this->callService('session.list');
        if ($answer === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($answer);

            return self::SUCCESS;
        }
        if ($answer['sessions'] === []) {
            $this->line('No sessions.');

            return self::SUCCESS;
        }
        $this->table(['Session', 'Name', 'Folder', 'Client', 'Profile', 'Connected', 'Started', 'Last call'], array_map(fn (array $session): array => [
            $session['id'],
            $session['name'] ?? '-',
            SessionName::folder($session) ?? '-',
            $session['client'] ?? '?',
            $session['profile'] ?? '-',
            implode(', ', $session['connected']),
            $session['started_at'],
            $session['last_call_at'] ?? '-',
        ], $answer['sessions']));

        return self::SUCCESS;
    }
}
