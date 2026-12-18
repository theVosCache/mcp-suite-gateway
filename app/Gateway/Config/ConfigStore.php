<?php

declare(strict_types=1);

namespace App\Gateway\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * config.yaml: read and written only by the service. A hand edit is picked up when the file's mtime changes; a broken
 * one keeps the last good config and says what is wrong (problem()) until the file is fixed.
 */
final class ConfigStore
{
    private ?GatewayConfig $config = null;

    private ?int $mtime = null;

    private ?string $problem = null;

    public function __construct(public readonly string $path) {}

    public function current(): GatewayConfig
    {
        if ($this->config === null) {
            $this->refresh();
        }

        return $this->config ?? new GatewayConfig;
    }

    /**
     * Reads the file again when it changed on disk.
     *
     * @return bool whether the config changed
     */
    public function refresh(): bool
    {
        clearstatcache(true, $this->path);
        $mtime = is_file($this->path) ? (int) filemtime($this->path) : null;
        if ($this->config !== null && $mtime === $this->mtime) {
            return false;
        }
        $this->mtime = $mtime;

        try {
            $loaded = $mtime === null ? new GatewayConfig : $this->read();
        } catch (ConfigProblem $problem) {
            $this->problem = $problem->getMessage().' The last good configuration is still used.';
            $this->config ??= new GatewayConfig;

            return false;
        }

        $changed = $this->config === null || $loaded->toArray() !== $this->config->toArray();
        $this->config = $loaded;
        $this->problem = null;

        return $changed;
    }

    public function save(GatewayConfig $config): void
    {
        $yaml = "# mcp-gateway's servers and profiles. Change them with `mcp-gateway server:*` and `profile:*`, or here:\n"
            ."# the service picks a change up. Never a secret here: secrets go in the token store (secret:<name>).\n"
            .Yaml::dump($config->toArray(), 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        AtomicFile::write($this->path, $yaml, 0600);

        clearstatcache(true, $this->path);
        $this->config = $config;
        $this->mtime = (int) filemtime($this->path);
        $this->problem = null;
    }

    /** What is wrong with the file on disk, or null. */
    public function problem(): ?string
    {
        return $this->problem;
    }

    private function read(): GatewayConfig
    {
        try {
            $data = Yaml::parseFile($this->path);
        } catch (ParseException $exception) {
            throw new ConfigProblem('config.yaml is not valid YAML: '.$exception->getMessage(), 0, $exception);
        }
        if ($data === null) {
            return new GatewayConfig;
        }
        throw_if(! is_array($data) || array_is_list($data), ConfigProblem::class, 'config.yaml holds no servers and profiles.');

        return GatewayConfig::fromArray($data);
    }
}
