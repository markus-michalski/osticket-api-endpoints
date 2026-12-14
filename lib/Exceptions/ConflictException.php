<?php

/**
 * The request conflicts with the current state, for example an existing
 * subticket link (422)
 *
 * 422 and not 409: osTicket's Http::response() has no text for 409 and
 * sends it as 500.
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class ConflictException extends ApiException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 422, false, $previous);
    }
}
