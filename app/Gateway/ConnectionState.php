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
}
