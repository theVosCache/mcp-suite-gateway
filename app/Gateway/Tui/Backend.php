<?php

declare(strict_types=1);

namespace App\Gateway\Tui;

use RuntimeException;

/**
 * Everything the TUI does goes through here: the service API (as a `tui` client) and the browser for logins. Never
 * the files in the home.
 */
interface Backend
{
    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws RuntimeException a ServiceError (with the service's message) or a lost connection
     */
    public function call(string $method, array $params = []): array;

    /**
     * The events that arrived since the last call (does not wait).
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array;

    public function openBrowser(string $link): void;
}
