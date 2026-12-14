<?php

declare(strict_types=1);

namespace Tests\Smoke;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * An HTTP response of the smoke test
 */
final class Response
{
    /**
     * @param array<string, string> $headers Lower-case names
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body
    ) {
    }

    public function contentType(): string
    {
        return $this->headers['content-type'] ?? '';
    }

    public function json(): mixed
    {
        return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function xml(): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($this->body);
        libxml_use_internal_errors($previous);
        if (!$xml instanceof SimpleXMLElement) {
            TestCase::fail('Response is no XML: ' . $this->body);
        }

        return $xml;
    }
}
