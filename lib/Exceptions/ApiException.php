<?php

/**
 * Base of the errors the API answers with a specific HTTP status
 *
 * The exception code is the HTTP status. Client errors (4xx) send their
 * message to the client. Server errors (5xx) send a generic message and log
 * the details, unless they are marked public.
 *
 * Only status codes osTicket's Http::response() has a text for reach the
 * client as they are; any other goes out as 500.
 */

declare(strict_types=1);

namespace ApiEndpoints\Exceptions;

class ApiException extends \Exception
{
    /**
     * @param string $message Message for the client (client errors and public server errors)
     * @param int $status HTTP status code
     * @param bool $public Whether a server error's message may be sent to the client
     * @param \Throwable|null $previous
     */
    public function __construct(
        string $message,
        int $status,
        private bool $public = false,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $status, $previous);
    }

    /**
     * HTTP status code
     */
    public function getStatus(): int
    {
        return (int)$this->getCode();
    }

    /**
     * Whether the message may be sent to the client
     */
    public function isPublic(): bool
    {
        return $this->getStatus() < 500 || $this->public;
    }
}
