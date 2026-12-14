<?php

/**
 * API response helper
 *
 * Shared by the plugin's routes (ApiEndpointHandlers and the ticket create
 * route): query parsing, success responses in JSON, XML or plain text, and
 * the one error renderer of the plugin. Request bodies are parsed by
 * ApiRequestParser.
 *
 * Errors answer in the format of the request:
 * - json: {"error":true,"message":"..."}
 * - xml:  <response><error>true</error><message>...</message></response>
 * - any other (email): the message as plain text
 *
 * The status comes from the exception (ApiEndpoints\Exceptions); any other
 * error is an internal error (500) whose details go to the server log only.
 *
 * Usage:
 *   ApiBootstrap::forFormat($format)->execute(function () use ($controller, $number) {
 *       return $controller->getTicket($number);
 *   });
 */

declare(strict_types=1);

namespace ApiEndpoints\Http;

require_once __DIR__ . '/../XmlHelper.php';
require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\XmlHelper;
use Http;
use Throwable;

class ApiBootstrap
{
    private const INTERNAL_ERROR = 'Internal server error';

    private string $format = 'json';

    /**
     * @param string $format Response format (json, xml or email)
     */
    public function __construct(string $format = 'json')
    {
        $this->format = $format;
    }

    /**
     * Helper for a response in the given format
     *
     * @param string $format Response format (json or xml)
     * @return self
     */
    public static function forFormat(string $format): self
    {
        return new self($format);
    }

    /**
     * Answer of the endpoint scripts that earlier versions copied into
     * osTicket's /api/ directory
     *
     * Called by the global legacy entry points those scripts load
     * (lib/ApiBootstrap.php for 2.x, controllers/ for 1.0.0). Every
     * endpoint is now a route of osTicket's api dispatcher. A script
     * left behind (for example because /api/ was not writable during the
     * upgrade) must not serve requests any more; it answers 404 with a
     * pointer to the new URLs. 404 and not 410: osTicket's Http::response()
     * sends every status code it has no text for, 410 included, as 500.
     *
     * @return never
     */
    public static function rejectLegacyScript(): never
    {
        // Scripts of 2.0.0 did not load osTicket before they called the
        // plugin, so osTicket's Http class may not exist
        if (!class_exists('Http')) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => true,
                'message' => 'This URL is no longer supported. Use the /api/tickets/... endpoints instead.',
            ]);
            exit;
        }

        self::sendErrorResponse(
            404,
            'This URL is no longer supported. Use the /api/tickets/... endpoints instead.'
        );
    }

    /**
     * Parse query parameters for GET requests
     *
     * @param array<string, mixed> $defaults Default values for parameters
     * @return array<string, mixed> Query parameters with defaults applied
     */
    public function parseQueryParams(array $defaults = []): array
    {
        $params = [];

        foreach ($_GET as $key => $value) {
            // Skip empty values
            if ($value === '' || $value === null) {
                continue;
            }

            // Trim string values
            $params[$key] = is_string($value) ? trim($value) : $value;
        }

        return array_merge($defaults, $params);
    }

    /**
     * Get the response format (json or xml)
     *
     * @return string
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Execute callback with standardized error handling
     *
     * @param callable $callback Function to execute
     * @return void
     */
    public function execute(callable $callback): void
    {
        try {
            $result = $callback();
        } catch (Throwable $e) {
            $this->handleException($e);
        }

        // Outside the try: sending the response ends the request
        $this->sendSuccessResponse($result);
    }

    /**
     * Send success response
     *
     * @param mixed $data Response data (array for JSON/XML, string for plain text)
     * @param int $code HTTP status code
     * @return never
     */
    public function sendSuccessResponse(mixed $data, int $code = 200): never
    {
        if (is_array($data)) {
            // A body that cannot be encoded must never be sent as a success
            // response; it goes through the error path instead
            try {
                if ($this->format === 'xml') {
                    $body = XmlHelper::arrayToXml($data, 'response');
                    $contentType = 'application/xml';
                } else {
                    $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $contentType = 'application/json';
                }
            } catch (Throwable $e) {
                $this->handleException($e);
            }
            Http::response($code, $body, $contentType);
        } else {
            Http::response($code, (string)$data, 'text/plain');
        }

        exit;
    }

    /**
     * Send the error response for an exception or PHP error
     *
     * @param Throwable $e The exception or error to handle
     * @return never
     */
    public function handleException(Throwable $e): never
    {
        [$code, $message] = self::publicError($e);
        $this->sendError($code, $message);
    }

    /**
     * Status code and message that may be sent to the client for an error
     *
     * An ApiException keeps its status. Its message is sent for client
     * errors (4xx) and for server errors marked public; other server errors
     * get a generic message. Any other exception or PHP error is an
     * internal error (500) with a generic message. Replaced details are
     * written to the server log.
     *
     * @param Throwable $e The exception or error
     * @return array{0: int, 1: string} HTTP status code and message
     */
    public static function publicError(Throwable $e): array
    {
        if (!$e instanceof ApiException) {
            self::logError($e);
            return [500, self::INTERNAL_ERROR];
        }

        if (!$e->isPublic()) {
            self::logError($e);
            return [$e->getStatus(), self::INTERNAL_ERROR];
        }

        return [$e->getStatus(), $e->getMessage()];
    }

    /**
     * Write error details to the server log
     *
     * @param Throwable $e The exception or error
     * @return void
     */
    private static function logError(Throwable $e): void
    {
        error_log(sprintf(
            '[API-ENDPOINTS-ERROR] %s: %s in %s:%d',
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }

    /**
     * Send an error response in the format of the request and exit
     *
     * @param int $code HTTP status code
     * @param string $message Error message
     * @return never
     */
    public function sendError(int $code, string $message): never
    {
        self::sendErrorResponse($code, $message, $this->format);
    }

    /**
     * Send an error response in the given format and exit
     *
     * JSON and XML carry "error" and "message" fields, so clients can read
     * the error details whatever the status code; email requests get the
     * message as plain text. A message that cannot be encoded is replaced,
     * so an error always has a well-formed body.
     *
     * @param int $code HTTP status code
     * @param string $message Error message
     * @param string $format Format of the request (json, xml or email)
     * @return never
     */
    public static function sendErrorResponse(int $code, string $message, string $format = 'json'): never
    {
        switch (strtolower($format)) {
            case 'xml':
                try {
                    $body = XmlHelper::arrayToXml(['error' => 'true', 'message' => $message], 'response');
                } catch (Throwable $e) {
                    $body = '<?xml version="1.0"?>' . "\n"
                        . '<response><error>true</error><message>' . self::INTERNAL_ERROR . '</message></response>';
                }
                Http::response($code, $body, 'application/xml');
                break;

            case 'json':
                $body = json_encode(
                    ['error' => true, 'message' => $message],
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                );
                Http::response($code, (string)$body, 'application/json');
                break;

            default:
                Http::response($code, $message, 'text/plain');
        }

        exit;
    }
}
