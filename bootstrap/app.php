<?php

declare(strict_types=1);

use App\Console\Kernel;
use App\Gateway\Gateway;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use LaravelZero\Framework\Application;
use TheVosCache\McpSuite\Common\Home\PharEnvironment;

$app = Application::configure(basePath: dirname(__DIR__))->create();

// The built PHAR reads its .env from the home (~/.mcp-gateway, or MCP_GATEWAY_HOME); a checkout reads its own.
PharEnvironment::apply($app, Gateway::tool());

$app->singleton(KernelContract::class, Kernel::class);

return $app;
