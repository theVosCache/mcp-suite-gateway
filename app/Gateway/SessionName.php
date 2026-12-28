<?php

declare(strict_types=1);

namespace App\Gateway;

use Normalizer;

/**
 * What a session is called on screen. An AI gives the name, so it is data: it is cleaned before it is kept.
 */
final class SessionName
{
    public const int MAX_WIDTH = 40;

    private const string ESCAPE_CODES = '/\e\[[0-9;?]*[ -\/]*[@-~]|\e\][^\x07\e]*(?:\x07|\e\\\\)?/';

    /** A terminal and the TUI do not agree on how wide these are, which would break the lines after them. */
    private const string EMOJI = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{20E3}]/u';

    /** One plain line of at most $width columns; null when nothing is left. */
    public static function clean(mixed $text, int $width = self::MAX_WIDTH): ?string
    {
        if (! is_string($text)) {
            return null;
        }
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace(self::ESCAPE_CODES, '', $text);
        $text = (string) preg_replace(self::EMOJI, '', $text);
        // An accent apart from its letter becomes one sign with it; what stays apart has no width of its own on screen.
        $text = (string) preg_replace('/[\p{Mn}\p{Me}]/u', '', Normalizer::normalize($text) ?: $text);
        $text = trim((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', $text));

        return $text === '' ? null : mb_strimwidth($text, 0, $width, '…', 'UTF-8');
    }

    /**
     * Its name. Without one the project folder or the client, with the id, as more sessions can have the same.
     *
     * @param  array<string, mixed>  $session  as session.list gives it
     */
    public static function title(array $session): string
    {
        $name = $session['name'] ?? null;

        return is_string($name) ? $name : (self::folder($session) ?? $session['client'] ?? '?').' · '.($session['id'] ?? '?');
    }

    /**
     * The last part of the project folder.
     *
     * @param  array<string, mixed>  $session
     */
    public static function folder(array $session): ?string
    {
        $folder = $session['folder'] ?? null;

        return is_string($folder) ? self::clean(basename($folder), 24) : null;
    }
}
