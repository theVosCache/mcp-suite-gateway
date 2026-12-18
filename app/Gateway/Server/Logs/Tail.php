<?php

declare(strict_types=1);

namespace App\Gateway\Server\Logs;

/**
 * The last lines of a file, without reading all of a big one.
 */
final class Tail
{
    /**
     * @return list<string>
     */
    public static function lines(string $path, int $count): array
    {
        if (! is_file($path) || $count < 1) {
            return [];
        }
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }
        $size = (int) filesize($path);
        if ($size === 0) {
            fclose($handle);

            return [];
        }
        $chunk = max(1, min($size, max(4096, $count * 400)));
        fseek($handle, $size - $chunk);
        $text = (string) fread($handle, $chunk);
        fclose($handle);
        $lines = array_values(array_filter(explode("\n", $text), fn (string $line): bool => $line !== ''));
        if ($chunk < $size) {
            array_shift($lines);
        }

        return array_slice($lines, -$count);
    }
}
