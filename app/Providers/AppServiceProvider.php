<?php

declare(strict_types=1);

namespace App\Providers;

use App\Gateway;
use App\Setup\GatewaySetup;
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(Tool::class, Gateway::tool());
        $this->app->bind(SetupDefinition::class, GatewaySetup::class);
    }
}
