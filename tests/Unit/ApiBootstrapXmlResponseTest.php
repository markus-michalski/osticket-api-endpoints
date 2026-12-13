<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ApiEndpoints\Http\ApiBootstrap;

require_once __DIR__ . '/../../lib/XmlHelper.php';
require_once __DIR__ . '/../../lib/Http/ApiBootstrap.php';

/**
 * Tests for the XML branch of ApiBootstrap::sendSuccessResponse().
 *
 * A failed XML conversion must be surfaced as an error response, never sent
 * with HTTP status 200.
 */
#[CoversClass(ApiBootstrap::class)]
class ApiBootstrapXmlResponseTest extends TestCase
{
    protected function setUp(): void
    {
        Http::reset();
        Http::$throwOnResponse = true;
    }

    protected function tearDown(): void
    {
        Http::reset();
    }

    private function xmlBootstrap(): ApiBootstrap
    {
        $bootstrap = new ApiBootstrap();

        $property = new ReflectionProperty(ApiBootstrap::class, 'format');
        $property->setValue($bootstrap, 'xml');

        return $bootstrap;
    }

    #[Test]
    public function sendsValidXmlWithStatus200OnSuccess(): void
    {
        $bootstrap = $this->xmlBootstrap();

        try {
            $bootstrap->sendSuccessResponse(['by_department' => ['IT Support' => 5]]);
        } catch (RuntimeException) {
            // Http mock throws instead of exit()
        }

        $this->assertNotNull(Http::$lastResponse);
        $this->assertSame(200, Http::$lastResponse['code']);
        $this->assertSame('application/xml', Http::$lastResponse['contentType']);

        // Body must be well-formed XML.
        $parsed = new SimpleXMLElement(Http::$lastResponse['content']);
        $this->assertSame('5', (string)$parsed->by_department->item);
        $this->assertSame('IT Support', (string)$parsed->by_department->item['name']);
    }

    #[Test]
    public function failedConversionIsSurfacedAsErrorNotStatus200(): void
    {
        $bootstrap = $this->xmlBootstrap();

        try {
            // An object without __toString() makes the conversion throw.
            $bootstrap->sendSuccessResponse(['bad' => new stdClass()]);
        } catch (RuntimeException) {
            // Http mock throws instead of exit()
        }

        $this->assertNotNull(Http::$lastResponse);
        $this->assertSame(500, Http::$lastResponse['code']);
        // The error of an XML request is answered in XML as well
        $this->assertSame('application/xml', Http::$lastResponse['contentType']);

        $parsed = new SimpleXMLElement(Http::$lastResponse['content']);
        $this->assertSame('true', (string)$parsed->error);
        $this->assertSame('Internal server error', (string)$parsed->message);
    }
}
