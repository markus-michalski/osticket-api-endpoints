<?php

/**
 * The request is malformed or a parameter is invalid (400)
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class ValidationException extends ApiException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 400, false, $previous);
    }
}
