<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A CLI command that works through the service API, never on the files in the home. It starts the service when it
 * does not run. Errors go to stderr with exit code 1.
 */
abstract class GatewayCommand extends Command
{
    private ?ServiceClient $client = null;

    /**
     * Calls the service; null after an error (already said on stderr).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    protected function callService(string $method, array $params = []): ?array
    {
        try {
            return $this->client()->call($method, $params);
        } catch (ServiceError $error) {
            $this->sayError($error->getMessage());
        } catch (RuntimeException $exception) {
            $this->sayError($exception->getMessage());
        }

        return null;
    }

    /**
     * The next event of a subscription, or null after $timeout seconds.
     *
     * @return array<string, mixed>|null
     */
    protected function nextEvent(float $timeout): ?array
    {
        try {
            return $this->client()->nextEvent($timeout);
        } catch (RuntimeException) {
            return null;
        }
    }

    protected function sayError(string $message): void
    {
        $this->getOutput()->getErrorStyle()->writeln("<error>{$message}</error>");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): void
    {
        $this->getOutput()->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
    }

    private function client(): ServiceClient
    {
        return $this->client ??= $this->laravel->make(ServiceDefinition::class)
            ->client(['client' => 'cli', 'name' => 'mcp-gateway '.$this->getName()]);
    }
}
