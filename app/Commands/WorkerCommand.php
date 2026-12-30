<?php

declare(strict_types=1);

namespace App\Commands;

use App\Gateway\Mcp\Session\ServiceLink;
use App\Gateway\Mcp\Session\SessionServer;
use App\Gateway\Mcp\Session\Worker;
use App\Gateway\Mcp\Upstream\UpstreamFactory;
use App\Gateway\Mcp\Upstream\Upstreams;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Service\Server\OwnFile;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use Throwable;

/**
 * Started by the service, never by hand: the worker of one session (the session's socket as fd 3), or with
 * --refresh a one-off that connects to a server once and fills its tool cache.
 */
final class WorkerCommand extends Command
{
    protected $signature = 'worker {--session= : The session this worker serves (its socket is fd 3)}
        {--allow= : The profiles the session may use, comma-separated}
        {--refresh= : Only fill the tool cache of this server}';

    protected $description = 'Serve one session (started by the service)';

    protected $hidden = true;

    public function handle(ServiceDefinition $definition): int
    {
        // An upgrade may remove the PHAR while this runs, and stopping the upstream processes still loads classes.
        OwnFile::hold();

        $refresh = $this->option('refresh');
        $session = $this->option('session');
        $client = $definition->client(['client' => 'worker', 'name' => 'mcp-gateway worker', 'session' => is_string($session) ? $session : null], false);
        $link = new ServiceLink($client, is_string($session) ? $session : null);
        $upstreams = new Upstreams($link, new UpstreamFactory((string) config('app.version')));

        if (is_string($refresh)) {
            return $this->refresh($refresh, $link, $upstreams);
        }
        if (! is_string($session)) {
            fwrite(STDERR, "worker needs --session or --refresh.\n");

            return self::FAILURE;
        }

        $socket = @fopen('php://fd/3', 'r+');
        if ($socket === false) {
            fwrite(STDERR, "worker {$session}: no session socket on fd 3.\n");

            return self::FAILURE;
        }
        $allow = $this->option('allow');
        $allow = is_string($allow) && $allow !== '' ? array_values(array_filter(explode(',', $allow))) : null;

        $server = new SessionServer($session, $allow, $upstreams, $link, (string) config('app.version'));
        (new Worker($socket, $server, $upstreams, $link))->run();
        $link->close();

        return self::SUCCESS;
    }

    private function refresh(string $server, ServiceLink $link, Upstreams $upstreams): int
    {
        try {
            $upstreams->reload();
            if ($upstreams->server($server)?->type === 'stdio' && function_exists('pcntl_async_signals')) {
                // Exit, not just die: the upstream process is then stopped too. Not for HTTP: there is no process,
                // and PHP would run this only after the request that hangs.
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, fn () => exit(self::FAILURE));
            }
            $upstreams->refresh($server);
        } catch (Throwable $exception) {
            $link->tell('refresh.failed', ['server' => $server, 'message' => "{$server} could not be reached: {$exception->getMessage()}"]);

            return self::FAILURE;
        } finally {
            $upstreams->disconnectAll();
        }

        return self::SUCCESS;
    }
}
