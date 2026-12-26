<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

/**
 * How long ago something was, in words. Times are as the service gives them (UTC, whole seconds).
 */
final class Elapsed
{
    public static function ago(string $at, int $now): string
    {
        $seconds = self::seconds($at, $now);

        return match (true) {
            $seconds < 60 => 'just now',
            $seconds < 3600 => intdiv($seconds, 60).' min ago',
            $seconds < 86400 => intdiv($seconds, 3600).' h ago',
            default => intdiv($seconds, 86400).' d ago',
        };
    }

    /** Of something that still goes on: 0:42, 12:05 or 1:02:03. */
    public static function clock(string $at, int $now): string
    {
        $seconds = self::seconds($at, $now);

        return $seconds < 3600
            ? sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60)
            : sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private static function seconds(string $at, int $now): int
    {
        return max(0, $now - (int) strtotime($at));
    }
}
