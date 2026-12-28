<?php

declare(strict_types=1);

use App\Commands\StatusCommand;

it('says when the running service is another version than this command', function (): void {
    expect(StatusCommand::versionNote('0.1.1', '0.1.0'))->toBe('The service still runs 0.1.0 (this is 0.1.1): `mcp-gateway serve:stop` and the next command, or launchd, starts the new one.')
        ->and(StatusCommand::versionNote('0.1.1', '0.1.1'))->toBeNull()
        ->and(StatusCommand::versionNote('0.1.1+2026.12.16.1', '0.1.1+2026.12.16.2'))->toBeNull();
});
