<?php

/**
 * A plugin the endpoint needs is not installed or not active (500)
 *
 * A server configuration problem whose message the client may see, so the
 * admin can be told what is missing. 500 because osTicket's Http::response()
 * sends 501 and 503 as 500 anyway.
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class UnavailableException extends ApiException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 500, true, $previous);
    }
}
