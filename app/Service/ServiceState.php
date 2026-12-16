<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\ConfigStore;
use App\Config\GatewayConfig;
use App\Support\GatewayLog;
use TheVosCache\McpSuite\Service\Server\Service;

/**
 * What the service holds once for every client: the configuration (and, in later phases, the tool cache, the token
 * store and the sessions). Only the service reads and writes the files behind it.
 */
final readonly class ServiceState
{
    public function __construct(
        public string $home,
        public ConfigStore $config,
        public GatewayLog $log,
    ) {}

    /**
     * The configuration, read again when config.yaml was changed by hand (subscribers hear of it).
     */
    public function config(Service $service): GatewayConfig
    {
        $this->pickUpHandEdit($service);

        return $this->config->current();
    }

    public function pickUpHandEdit(Service $service): void
    {
        $before = $this->config->problem();
        if ($this->config->refresh()) {
            $this->log->write('config.yaml was changed by hand; picked up.');
            $service->emit('config.changed', ['by' => 'hand']);
        }
        $problem = $this->config->problem();
        if ($problem !== null && $problem !== $before) {
            $this->log->write("config.yaml has a problem: {$problem}");
        }
    }

    public function save(Service $service, GatewayConfig $config, string $by): void
    {
        $this->config->save($config);
        $service->emit('config.changed', ['by' => $by]);
    }
}
