<?php
/**
 * API response helper
 *
 * Shared by the endpoint handlers behind the api dispatcher routes
 * (ApiEndpointHandlers): request body and query parsing, success responses
 * in JSON, XML or plain text, and error responses.
 *
 * Usage:
 *   ApiBootstrap::forFormat($format)->execute(function () use ($controller, $number) {
 *       return $controller->getTicket($number);
 *   });
 */

declare(strict_types=1);

require_once __DIR__ . '/XmlHelper.php';

class ApiBootstrap
{
    private const MAX_JSON_DEPTH = 512;

    private string $format = 'json';

    /**
     * @param string $format Response format (json or xml)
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
     * Entry point of the endpoint scripts that earlier versions copied into
     * osTicket's /api/ directory
     *
     * Every endpoint is now a route of osTicket's api dispatcher. A script
     * left behind (for example because /api/ was not writable during the
     * upgrade) must not serve requests any more; it answers 404 with a
     * pointer to the new URLs. 404 and not 410: osTicket's Http::response()
     * sends every status code it has no text for, 410 included, as 500.
     *
     * @return never
     */
    public static function initialize(): never
    {
        self::sendErrorResponse(
            404,
            'This URL is no longer supported. Use the /api/tickets/... endpoints instead.'
        );
    }

    /**
     * Parse JSON body from request
     *
     * @param bool $required Whether body is required
     * @return array<string, mixed> Parsed JSON data
     */
    public function parseJsonBody(bool $required = true): array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

        // Check for JSON content type
        if (str_contains($contentType, 'application/json')) {
            $body = $this->readBody();

            try {
                $data = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);

                if ($data !== null && !is_array($data)) {
                    self::sendErrorResponse(400, 'JSON body must be an object or an array');
                }

                if (empty($data) && $required) {
                    self::sendErrorResponse(400, 'No data provided in JSON body');
                }

                return $data ?? [];
            } catch (JsonException $e) {
                self::sendErrorResponse(400, 'Invalid JSON: ' . $e->getMessage());
            }
        }

        // Fallback to POST data
        if (!empty($_POST)) {
            return $_POST;
        }

        if ($required) {
            self::sendErrorResponse(400, 'No data provided');
        }

        return [];
    }

    /**
     * Raw request body
     *
     * @return string
     */
    protected function readBody(): string
    {
        return (string)file_get_contents('php://input');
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
            if ($this->format === 'xml' && class_exists('XmlHelper')) {
                // XmlHelper::arrayToXml() throws on failure. A failed
                // conversion must never be sent as a success response, so
                // surface it through the same error path the rest of the
                // API uses instead of emitting an empty body with status 200.
                try {
                    $xml = XmlHelper::arrayToXml($data, 'response');
                } catch (Throwable $e) {
                    self::logError($e);
                    self::sendErrorResponse(500, 'Internal server error');
                }
                Http::response($code, $xml, 'application/xml');
            } else {
                try {
                    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                } catch (JsonException $e) {
                    self::logError($e);
                    self::sendErrorResponse(500, 'Internal server error');
                }
                Http::response($code, $json, 'application/json');
            }
        } else {
            Http::response($code, (string)$data, 'text/plain');
        }

        exit;
    }

    /**
     * Handle exception and send appropriate error response
     *
     * Client errors (4xx) keep their message. PHP errors, internal server
     * errors and exceptions without an HTTP status code get a generic message;
     * their details go to the server log only.
     *
     * @param Throwable $e The exception or error to handle
     * @return never
     */
    public function handleException(Throwable $e): never
    {
        [$code, $message] = self::publicError($e);
        self::sendErrorResponse($code, $message);
    }

    /**
     * Status code and message that may be sent to the client for an error
     *
     * Client errors (4xx) keep their message, and so does 501 (an optional
     * plugin is not available). PHP errors and other server errors get a
     * generic message, exceptions without an HTTP status code a generic 400.
     * Replaced details are written to the server log.
     *
     * @param Throwable $e The exception or error
     * @return array{0: int, 1: string} HTTP status code and message
     */
    public static function publicError(Throwable $e): array
    {
        $code = $e->getCode();

        if ($e instanceof Error) {
            self::logError($e);
            return [500, 'Internal server error'];
        }

        if (!is_int($code) || $code < 100 || $code > 599) {
            self::logError($e);
            return [400, 'Request could not be processed'];
        }

        if ($code >= 500 && $code !== 501) {
            self::logError($e);
            return [$code, 'Internal server error'];
        }

        return [$code, $e->getMessage()];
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
     * Send error response as JSON and exit
     *
     * Returns a JSON object with "error" and "message" fields so that
     * API clients can reliably parse error details regardless of status code.
     *
     * @param int $code HTTP status code
     * @param string $message Error message
     * @return never
     */
    public static function sendErrorResponse(int $code, string $message): never
    {
        $body = json_encode([
            'error' => true,
            'message' => $message,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        Http::response($code, $body, 'application/json');
        exit;
    }
}
