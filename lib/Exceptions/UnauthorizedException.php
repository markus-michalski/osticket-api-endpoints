<?php

/**
 * The API key is missing, unknown, inactive or not valid for the client's
 * IP address (401)
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class UnauthorizedException extends ApiException
{
    public function __construct(string $message = 'API key not authorized', ?\Throwable $previous = null)
    {
        parent::__construct($message, 401, false, $previous);
    }
}
