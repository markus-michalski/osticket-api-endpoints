<?php

/**
 * The API key is valid but lacks the permission, or the resource may not be
 * accessed through the API (403)
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class ForbiddenException extends ApiException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 403, false, $previous);
    }
}
