<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/ApiBootstrap.php';

/**
 * The endpoint scripts only run while the plugin is active and its
 * "Enable API Endpoints" setting is on.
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

    private function setPluginConfig(?array $config): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
        ApiEndpointsPlugin::$cached_config = $config;
    }

    private function initializeResponseCode(): ?int
    {
        try {
            ApiBootstrap::initialize();
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        return Http::$lastResponse['code'] ?? null;
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function refusesWhenPluginWasNotBootstrapped(): void
    {
        // Plugin inactive: osTicket never loads or bootstraps it
        $this->assertFalse(class_exists('ApiEndpointsPlugin', false));

        $this->assertSame(404, $this->initializeResponseCode());
    }

    #[Test]
    public function refusesWhenEndpointsAreDisabledInConfig(): void
    {
        $this->setPluginConfig(['enabled' => false]);

        $this->assertSame(404, $this->initializeResponseCode());
    }

    #[Test]
    public function refusesWhenConfigIsMissing(): void
    {
        $this->setPluginConfig(null);

        $this->assertSame(404, $this->initializeResponseCode());
    }

    #[Test]
    public function errorResponseDoesNotNameThePlugin(): void
    {
        $this->setPluginConfig(['enabled' => false]);
        $this->initializeResponseCode();

        $body = json_decode((string)Http::$lastResponse['content'], true);
        $this->assertSame('Not found', $body['message']);
    }

    #[Test]
    public function reportsEnabledOnlyWhenConfigSaysSo(): void
    {
        $this->setPluginConfig(['enabled' => true]);
        $this->assertTrue(ApiBootstrap::isPluginEnabled());

        $this->setPluginConfig(['enabled' => '0']);
        $this->assertFalse(ApiBootstrap::isPluginEnabled());

        $this->setPluginConfig(null);
        $this->assertFalse(ApiBootstrap::isPluginEnabled());
    }
}
