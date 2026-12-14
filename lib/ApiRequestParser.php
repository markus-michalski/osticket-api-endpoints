<?php

/**
 * Request body parser of the plugin's routes
 *
 * Ticket create, ticket update and subticket link read their body here, so
 * every route accepts the same body formats and rejects a bad body the same
 * way (ValidationException, 400):
 *
 * - form-encoded and multipart bodies: PHP has already put them in $_POST
 *   (a form-encoded body that starts like the URL's format is not treated as
 *   a form, see isFormBody(); a form-encoded body on PATCH or PUT, which PHP
 *   does not parse, is parsed from the body, see formFields())
 * - otherwise the URL's format decides, as in osTicket's own create route:
 *   .json is decoded here and then passed through osTicket's JSON fixup
 *   (attachments given as data URIs become name/type/data entries); .xml
 *   is parsed by osTicket's XML parser, which applies its own fixup; that
 *   fixup unwraps a <ticket> root element only, any other root stays a key
 *   of the result, so routes other than ticket creation ask for the root
 *   to be unwrapped (<update>…</update> and <ticket>…</ticket> both work)
 *
 * The JSON body is decoded here rather than by osTicket's parser, because
 * that parser answers an invalid or empty body itself, with a plain text
 * response and an unhelpful message ("No errors"). Email bodies are left to
 * osTicket's create path, which reads php://input itself.
 *
 * php://input is read at most once per parser; parse a request with one
 * parser only.
 */

declare(strict_types=1);

namespace ApiEndpoints;

require_once __DIR__ . '/Exceptions.php';

use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ValidationException;
use ApiJsonDataParser;
use ApiXmlDataParser;
use Closure;
use JsonException;
use RuntimeException;
use Throwable;

class ApiRequestParser
{
    private const MAX_JSON_DEPTH = 512;

    /** @var Closure(): string */
    private Closure $readBody;

    private ?string $body = null;

    /**
     * @param Closure(): string|null $readBody Source of the raw body (php://input by default)
     */
    public function __construct(?Closure $readBody = null)
    {
        $this->readBody = $readBody ?? fn(): string => (string)file_get_contents('php://input');
    }

    /**
     * Whether the request body is a form, which PHP has put in $_POST
     *
     * A multipart body always is. A form-encoded content type is also what
     * curl sends for a body when the client names no content type, osTicket's
     * own sample client (scripts/api_ticket_create.php) among them, and
     * osTicket's create route reads such a body in the URL's format. So a
     * form-encoded body that looks like the URL's format is read in that
     * format: JSON starts with { or [, XML with <. A form field never starts
     * that way: its name comes first, and form encoding escapes <.
     *
     * @param string $format Format of the URL (json or xml)
     */
    public function isFormBody(string $format): bool
    {
        $contentType = strtolower(trim((string)($_SERVER['CONTENT_TYPE'] ?? '')));

        if (str_starts_with($contentType, 'multipart/form-data')) {
            return true;
        }
        if (!str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
            return false;
        }

        $first = substr(ltrim($this->body()), 0, 1);

        return match (strtolower($format)) {
            'json' => $first !== '{' && $first !== '[',
            'xml' => $first !== '<',
            default => true,
        };
    }

    /**
     * Parse the request body
     *
     * @param string $format Format of the URL (json or xml)
     * @param bool $required Whether an empty body is a bad request
     * @param bool $anyXmlRoot Unwrap the root element of an XML body whatever
     *        its name; osTicket's parser only unwraps <ticket>
     * @return array<string|int, mixed>
     * @throws ValidationException If the body cannot be parsed or is empty although required
     * @throws ApiException 415 for a format this parser does not read
     */
    public function parse(string $format, bool $required = true, bool $anyXmlRoot = false): array
    {
        if ($this->isFormBody($format)) {
            $data = $this->formFields();
        } else {
            $data = match (strtolower($format)) {
                'json' => $this->parseJson($this->body()),
                'xml' => $this->parseXml($this->body()),
                default => throw new ApiException('Unsupported data format', 415),
            };
            if ($anyXmlRoot && strtolower($format) === 'xml') {
                $data = self::unwrapRoot($data);
            }
        }

        if ($required && $data === []) {
            throw new ValidationException('No data provided');
        }

        return $data;
    }

    /**
     * The fields of a form body
     *
     * PHP fills $_POST for POST requests only (and for a POST that osTicket
     * turns into another method through `_method`). A form-encoded body on
     * PATCH or PUT, which openapi.yaml lists for update, is parsed from the
     * body. Multipart bodies of those methods are not parsed by PHP and stay
     * empty.
     *
     * @return array<mixed>
     */
    private function formFields(): array
    {
        if ($_POST !== []) {
            return $_POST;
        }

        $contentType = strtolower(trim((string)($_SERVER['CONTENT_TYPE'] ?? '')));
        if (!str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
            return [];
        }

        parse_str($this->body(), $fields);
        // osTicket's dispatcher has taken the method override out of $_POST
        // and turned the request into the method it names
        unset($fields['_method']);

        return $fields;
    }

    /**
     * The raw request body, read on first use
     */
    private function body(): string
    {
        return $this->body ??= ($this->readBody)();
    }

    /**
     * The children of a single root element that osTicket's parser kept
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    private static function unwrapRoot(array $data): array
    {
        if (count($data) !== 1 || !is_string(array_key_first($data))) {
            return $data;
        }
        $children = reset($data);

        return is_array($children) ? $children : $data;
    }

    /**
     * @return array<string|int, mixed>
     */
    private function parseJson(string $body): array
    {
        if (trim($body) === '') {
            return [];
        }

        try {
            $data = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ValidationException('Invalid JSON: ' . $e->getMessage(), $e);
        }

        if (!is_array($data)) {
            throw new ValidationException('JSON body must be an object or an array');
        }

        if (class_exists('ApiJsonDataParser')) {
            // osTicket's fixup assumes the documented structure (for
            // example every attachment an object) and fails with a PHP error
            // on anything else
            try {
                $data = ApiJsonDataParser::fixup($data);
            } catch (Throwable $e) {
                throw new ValidationException('Request body could not be parsed', $e);
            }
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Whether osTicket's XML parser and PHP's XML extension are available
     */
    protected function xmlSupported(): bool
    {
        return class_exists('ApiXmlDataParser') && function_exists('xml_parser_create');
    }

    /**
     * @return array<string|int, mixed>
     */
    private function parseXml(string $body): array
    {
        if (trim($body) === '') {
            return [];
        }

        if (!$this->xmlSupported()) {
            // A server condition, not a fault of the request
            throw new ApiException('XML extension not supported', 500, true);
        }

        // Spills to a temporary file beyond 1 MiB, so a large body (a ticket
        // with attachments) is not held in memory a second time
        $stream = fopen('php://temp/maxmemory:1048576', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Unable to buffer the request body');
        }
        fwrite($stream, $body);
        rewind($stream);

        $parser = new ApiXmlDataParser();
        try {
            $data = $parser->parse($stream);
        } catch (Throwable $e) {
            throw new ValidationException('Request body could not be parsed', $e);
        } finally {
            fclose($stream);
        }

        if ($data === false || $data === null) {
            throw new ValidationException((string)$parser->lastError());
        }

        return is_array($data) ? $data : [];
    }
}
