<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use App\Gateway\Tui\Tabs\LogsTab;
use App\Gateway\Tui\Tabs\OverviewTab;
use App\Gateway\Tui\Tabs\ProfilesTab;
use App\Gateway\Tui\Tabs\SecretsTab;
use App\Gateway\Tui\Tabs\ServersTab;
use App\Gateway\Tui\Tabs\SessionsTab;
use Closure;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * The tabs of `mcp-gateway tui`, as agreed (docs/gateway/build_plan/mcp_gateway/tui_sketch.md).
 */
final class GatewayScreen
{
    /**
     * @param  (Closure(): int)|null  $clock  the time now (tests set their own)
     */
    public static function viewer(Backend $backend, ?TimingLog $timing = null, ?Closure $clock = null): TabbedViewer
    {
        $status = new StatusMessage;
        $data = new GatewayData($backend, $status, $clock);

        return new TabbedViewer('mcp-gateway', fn (): array => [
            new OverviewTab($data),
            new SessionsTab($data),
            new ServersTab($data),
            new ProfilesTab($data),
            new SecretsTab($data),
            new LogsTab($data),
        ], $status, $timing);
    }
}
