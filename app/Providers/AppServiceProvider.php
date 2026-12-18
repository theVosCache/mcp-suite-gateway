<?php

declare(strict_types=1);

namespace App\Providers;

use App\Gateway\Config\ConfigStore;
use App\Gateway\Gateway;
use App\Gateway\Lifecycle\GatewaySetup;
use App\Gateway\Lifecycle\StopServiceAfterUpdate;
use App\Gateway\Server\Cache\ToolCache;
use App\Gateway\Server\GatewayService;
use App\Gateway\Server\Logs\CallLog;
use App\Gateway\Server\Logs\GatewayLog;
use App\Gateway\Server\Logs\RefreshLog;
use App\Gateway\Server\OAuth\OAuthStore;
use App\Gateway\Server\OAuth\OAuthTokens;
use App\Gateway\Server\ServiceState;
use App\Gateway\Server\Sessions;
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
