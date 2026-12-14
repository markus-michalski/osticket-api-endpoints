<?php

/**
 * A ticket, file or referenced object does not exist (404)
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class NotFoundException extends ApiException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 404, false, $previous);
    }
}
