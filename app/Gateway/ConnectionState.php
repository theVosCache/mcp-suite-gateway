<?php

declare(strict_types=1);

namespace App\Gateway;

/**
 * How the last contact with an upstream server went. Workers report all but Checking.
 */
enum ConnectionState: string
{
    case Connected = 'connected';

    /** The server is there, but it wants a login, or refused (or misses) its secret. */
    case Login = 'login';

    case Failed = 'failed';

    case Checking = 'checking';

    /** A server that was not there is tried again after this long (while somebody looks). */
    public const int RETRY_SECONDS = 60;

    /** What is known of a server that was there is this old at most (while somebody looks). */
    public const int RECHECK_SECONDS = 300;

    /**
     * Whether it is time to try a server: nothing is known of it, or what is known is too old. One that needs a login or
     * secret waits for the user.
     *
     * @param  array<string, mixed>|null  $connection  as server.list gives it
     */
    public static function isDue(?array $connection): bool
    {
        $age = time() - (int) strtotime((string) ($connection['at'] ?? ''));

        return match (self::tryFrom((string) ($connection['state'] ?? ''))) {
            null => true,
            self::Failed => $age >= self::RETRY_SECONDS,
            self::Connected => $age >= self::RECHECK_SECONDS,
            self::Login, self::Checking => false,
        };
    }
}
