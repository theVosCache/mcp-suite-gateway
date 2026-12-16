<?php

declare(strict_types=1);

namespace App\Commands;

final class SecretListCommand extends GatewayCommand
{
    protected $signature = 'secret:list {--json : The list as JSON}';

    protected $description = 'List the secrets: names, when they were set, the last four characters';

    public function handle(): int
    {
        $answer = $this->callService('secret.list');
        if ($answer === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($answer);

            return self::SUCCESS;
        }
        if ($answer['secrets'] === []) {
            $this->line('No secrets yet. Set one with `mcp-gateway secret:set <name>`.');

            return self::SUCCESS;
        }
        $this->table(['Secret', 'Set at', 'Ends in', 'Readable'], array_map(fn (array $secret): array => [
            $secret['name'],
            $secret['set_at'],
            $secret['last4'] ?? '-',
            $secret['readable'] ? 'yes' : 'no: set it again',
        ], $answer['secrets']));

        return self::SUCCESS;
    }
}
