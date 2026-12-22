<?php

declare(strict_types=1);

namespace App\Gateway\Server\Cache;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\File;
use stdClass;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * `<home>/cache/tools/<server>.json`: an upstream's tools exactly as it sent them (kept as JSON text, so an empty
 * object stays {}), and its instructions, written each time a server is connected. A session's tools/list answers
 * from here, so no upstream starts for it.
 */
final readonly class ToolCache
{
    public function __construct(private string $folder) {}

    /**
     * @return array{tools_json: string, names: list<string>, instructions: string|null, cached_at: string}|null
     */
    public function get(string $server): ?array
    {
        $path = $this->path($server);
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path));
        if (! $data instanceof stdClass || ! is_array($data->tools ?? null)) {
            return null;
        }
        $tools = array_values(array_filter($data->tools, fn (mixed $tool): bool => $tool instanceof stdClass && is_string($tool->name ?? null)));

        return [
            'tools_json' => (string) json_encode($tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'names' => array_map(fn (stdClass $tool): string => $tool->name, $tools),
            'instructions' => is_string($data->instructions ?? null) ? $data->instructions : null,
            'cached_at' => is_string($data->cached_at ?? null) ? $data->cached_at : '',
        ];
    }

    /**
     * @param  string  $toolsJson  the tools as a JSON list, as the upstream sent them
     * @return bool whether the tools differ from what was cached
     */
    public function store(string $server, string $toolsJson, ?string $instructions): bool
    {
        $tools = json_decode($toolsJson);
        if (! is_array($tools)) {
            $tools = [];
        }
        $normalised = (string) json_encode($tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $before = $this->get($server);

        $data = new stdClass;
        $data->tools = $tools;
        $data->instructions = $instructions;
        $data->cached_at = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        AtomicFile::write($this->path($server), (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 0600);

        return $before === null || $before['tools_json'] !== $normalised;
    }

    /** The cache follows a renamed server; what an earlier server of the new name left goes. */
    public function rename(string $from, string $to): void
    {
        if (is_file($this->path($from))) {
            rename($this->path($from), $this->path($to));
        } elseif (is_file($this->path($to))) {
            File::delete($this->path($to));
        }
    }

    public function count(string $server): ?int
    {
        $cached = $this->get($server);

        return $cached === null ? null : count($cached['names']);
    }

    private function path(string $server): string
    {
        return $this->folder.'/'.$server.'.json';
    }
}
