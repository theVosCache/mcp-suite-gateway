<?php

declare(strict_types=1);

namespace App\Commands;

final class SecretSetCommand extends GatewayCommand
{
    protected $signature = 'secret:set {name : The secret, such as traceway (config.yaml names it secret:traceway)}
        {--stdin : Read the value from stdin instead of asking}';

    protected $description = 'Set a secret in the token store (asked hidden; never shown again)';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $value = $this->option('stdin')
            ? rtrim((string) stream_get_contents(STDIN), "\r\n")
            : (string) $this->secret("The value of {$name} (hidden)");
        if ($value === '') {
            $this->sayError('No value given; nothing was set.');

            return self::FAILURE;
        }

        $answer = $this->callService('secret.set', ['name' => $name, 'value' => $value]);
        sodium_memzero($value);
        if ($answer === null) {
            return self::FAILURE;
        }
        $this->info("Set the secret {$name}.");

        return self::SUCCESS;
    }
}
