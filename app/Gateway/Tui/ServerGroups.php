<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

/**
 * The servers in the groups the user gave them, the same on every tab: the groups by name, those without one last. In
 * a group the servers keep the order of config.yaml.
 */
final class ServerGroups
{
    private const string NONE = 'no group';

    /**
     * @param  array<array<string, mixed>>  $servers  as server.list gives them
     * @return list<array<string, mixed>>
     */
    public static function sorted(array $servers): array
    {
        usort($servers, fn (array $a, array $b): int => [self::of($a) === null, mb_strtolower((string) self::of($a)), self::of($a)]
            <=> [self::of($b) === null, mb_strtolower((string) self::of($b)), self::of($b)]);

        return $servers;
    }

    /**
     * The heading above this server when it is the first of its group; null without groups.
     *
     * @param  list<array<string, mixed>>  $servers  sorted
     */
    public static function heading(array $servers, int $index): ?string
    {
        // Sorted, the first one has a group when any has.
        if (! isset($servers[$index]) || self::of($servers[0]) === null) {
            return null;
        }
        $group = self::of($servers[$index]);

        return $index > 0 && self::of($servers[$index - 1]) === $group ? null : $group ?? self::NONE;
    }

    /**
     * @param  list<array<string, mixed>>  $servers  sorted
     * @return list<string>
     */
    public static function names(array $servers): array
    {
        return array_values(array_unique(array_filter(array_map(self::of(...), $servers), fn (?string $group): bool => $group !== null)));
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function of(array $server): ?string
    {
        return isset($server['group']) ? (string) $server['group'] : null;
    }
}
