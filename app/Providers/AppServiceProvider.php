<?php

declare(strict_types=1);

namespace App\Providers;

use App\Cache\ToolCache;
use App\Config\ConfigStore;
use App\Gateway;
use App\OAuth\OAuthStore;
use App\OAuth\OAuthTokens;
use App\Service\GatewayService;
use App\Service\ServiceState;
use App\Service\Sessions;
use App\Setup\GatewaySetup;
use App\Support\CallLog;
use App\Support\GatewayLog;
use App\Support\RefreshLog;
use App\Update\StopServiceAfterUpdate;
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(Tool::class, Gateway::tool());
        $this->app->bind(SetupDefinition::class, GatewaySetup::class);
        $this->app->bind(AfterUpdate::class, StopServiceAfterUpdate::class);

        $this->app->singleton(ServiceState::class, function (): ServiceState {
            $home = $this->app->make(HomeFolder::class);

            return new ServiceState(
                $home->path,
                new ConfigStore($home->in('config.yaml')),
                new GatewayLog($home->in('log', 'gateway.log')),
                new ToolCache($home->in('cache', 'tools')),
                new CallLog($home->in('log', 'calls.jsonl')),
                new Sessions(Gateway::command(), $home->path),
                $secrets = SecretStore::inFolder($home->path, Gateway::tool()->name, Gateway::tool()->name.' secret:forget <name>'),
                new OAuthTokens(new OAuthStore($secrets), new RefreshLog($home->in('log', 'refresh.jsonl'))),
            );
        });
        $this->app->singleton(ServiceDefinition::class, fn (): GatewayService => new GatewayService(
            $this->app->make(ServiceState::class),
            (string) config('app.version'),
        ));
    }
}
