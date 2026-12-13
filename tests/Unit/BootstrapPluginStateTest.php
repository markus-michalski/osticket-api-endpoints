<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/ApiBootstrap.php';

/**
 * Endpoint scripts that an older version copied into osTicket's /api/ and
 * that could not be removed still call ApiBootstrap::initialize(). They must
 * no longer serve requests: every endpoint is a route of the api dispatcher.
 *
 * The answer is 404, not 410: osTicket's Http::response() sends a status
 * code it has no text for as 500.
 */
#[CoversClass(ApiBootstrap::class)]
class BootstrapPluginStateTest extends TestCase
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

    private function initialize(): void
    {
        try {
            ApiBootstrap::initialize();
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }
    }

    #[Test]
    public function leftoverEndpointScriptsAnswerNotFound(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
        ApiEndpointsPlugin::$cached_config = ['enabled' => true];

        $this->initialize();

        $this->assertSame(404, Http::$lastResponse['code'] ?? null);
        $this->assertSame('404 Not Found', Http::$lastResponse['statusLine'] ?? null);
        ApiEndpointsPlugin::$cached_config = null;
    }

    #[Test]
    public function notFoundResponsePointsToTheNewUrlsWithoutNamingThePlugin(): void
    {
        $this->initialize();

        $body = json_decode((string)Http::$lastResponse['content'], true);
        $this->assertStringContainsString('/api/tickets/', $body['message']);
        $this->assertStringNotContainsStringIgnoringCase('plugin', $body['message']);
    }
}
