<?php

declare(strict_types=1);

namespace App\Commands;

final class LoginCommand extends GatewayCommand
{
    protected $signature = 'login {server : An OAuth server, such as conneqt} {--no-open : Only print the link}';

    protected $description = 'Log in to an OAuth server in the browser; the gateway keeps the tokens fresh';

    public function handle(): int
    {
        $server = (string) $this->argument('server');
        if ($this->callService('subscribe', ['events' => ['login.done', 'login.failed']]) === null) {
            return self::FAILURE;
        }
        $answer = $this->callService('login.start', ['server' => $server]);
        if ($answer === null) {
            return self::FAILURE;
        }

        $this->line("Log in to {$server} in your browser:");
        $this->line($answer['link']);
        if (! $this->option('no-open')) {
            $opener = PHP_OS_FAMILY === 'Darwin' ? 'open' : 'xdg-open';
            exec($opener.' '.escapeshellarg((string) $answer['link']).' > /dev/null 2>&1');
        }
        $this->line('Waiting for the login (five minutes at most)…');

        $deadline = microtime(true) + 310;
        while (microtime(true) < $deadline) {
            $event = $this->nextEvent(5);
            if ($event === null || ($event['data']['server'] ?? null) !== $server) {
                continue;
            }
            if ($event['event'] === 'login.done') {
                $this->info("Logged in to {$server}.");

                return self::SUCCESS;
            }
            $this->sayError((string) ($event['data']['message'] ?? 'The login failed.'));

            return self::FAILURE;
        }
        $this->sayError('The login was not finished in time.');

        return self::FAILURE;
    }
}
