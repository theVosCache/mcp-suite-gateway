<?php

declare(strict_types=1);

namespace App\Commands;

final class StatusCommand extends GatewayCommand
{
    protected $signature = 'status {--json : The status as JSON}';

    protected $description = 'Show the service: version, servers, sessions and logins that need you';

    /**
     * A warning when the service runs another release than this command (after self-update, before a restart).
     * Build numbers (after +) do not count.
     */
    public static function versionNote(string $mine, string $service): ?string
    {
        $release = fn (string $version): string => explode('+', $version, 2)[0];
        if ($release($mine) === $release($service)) {
            return null;
        }

        return "The service still runs {$release($service)} (this is {$release($mine)}): `mcp-gateway serve:stop` and the next command, or launchd, starts the new one.";
    }

    public function handle(): int
    {
        $status = $this->callService('status');
        if ($status === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($status);

            return self::SUCCESS;
        }

        $this->line("mcp-gateway {$status['version']}, service pid {$status['pid']} since {$status['started_at']}");
        $note = self::versionNote((string) config('app.version'), (string) $status['version']);
        if ($note !== null) {
            $this->warn($note);
        }
        $this->line("Home: {$status['home']}");
        $this->line('Servers: '.count($status['servers']).($status['servers'] === [] ? '' : ' ('.implode(', ', array_column($status['servers'], 'name')).')'));
        $this->line("Sessions: {$status['sessions']}");
        if (($status['config']['problem'] ?? null) !== null) {
            $this->warn("config.yaml: {$status['config']['problem']}");
        }
        foreach ($status['logins_needed'] as $login) {
            $this->warn("{$login['server']} needs a new login: run `mcp-gateway login {$login['server']}`.");
        }

        return self::SUCCESS;
    }
}
