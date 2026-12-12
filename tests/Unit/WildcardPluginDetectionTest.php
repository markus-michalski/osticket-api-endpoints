<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * API keys are validated by the API Key Wildcard plugin only while that
 * plugin is active, not merely because its files are installed.
 */
#[CoversClass(ExtendedTicketApiController::class)]
class WildcardPluginDetectionTest extends TestCase
{
    private const WILDCARD_DIR = INCLUDE_DIR . 'plugins/api-key-wildcard';
    private const WILDCARD_FILE = self::WILDCARD_DIR . '/api.wildcard.inc.php';

    protected function setUp(): void
    {
        // Installed plugin files; the fake controller accepts any key
        if (!is_dir(self::WILDCARD_DIR)) {
            mkdir(self::WILDCARD_DIR, 0777, true);
        }
        file_put_contents(self::WILDCARD_FILE, <<<'PHP'
<?php
class WildcardApiController {
    public static int $calls = 0;
    public function requireApiKey() {
        self::$calls++;
        return new API(['key' => 'wildcard-key']);
    }
}
PHP);
        API::$mockData = [];
        PluginManager::$extraActive = [];
    }

    protected function tearDown(): void
    {
        PluginManager::$extraActive = [];
        @unlink(self::WILDCARD_FILE);
        @rmdir(self::WILDCARD_DIR);
        @rmdir(dirname(self::WILDCARD_DIR));
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function installedButInactivePluginIsNotUsed(): void
    {
        $key = (new ExtendedTicketApiController())->requireApiKey();

        $this->assertNull($key);
        $this->assertFalse(
            class_exists('WildcardApiController', false) && WildcardApiController::$calls > 0,
            'Wildcard validation was used although the plugin is inactive'
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function activePluginValidatesTheKey(): void
    {
        eval('class ApiKeyWildcardPlugin {}');
        PluginManager::$extraActive = [new ApiKeyWildcardPlugin()];

        $key = (new ExtendedTicketApiController())->requireApiKey();

        $this->assertSame('wildcard-key', $key->getKey());
        $this->assertSame(1, WildcardApiController::$calls);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function activePluginWithoutEnabledInstanceIsNotUsed(): void
    {
        eval('class ApiKeyWildcardPlugin { function getActiveInstances() { return new ArrayObject([]); } }');
        PluginManager::$extraActive = [new ApiKeyWildcardPlugin()];

        $key = (new ExtendedTicketApiController())->requireApiKey();

        $this->assertNull($key);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function activePluginWithEnabledInstanceIsUsed(): void
    {
        eval('class ApiKeyWildcardPlugin { function getActiveInstances() { return new ArrayObject([new stdClass()]); } }');
        PluginManager::$extraActive = [new ApiKeyWildcardPlugin()];

        $key = (new ExtendedTicketApiController())->requireApiKey();

        $this->assertSame('wildcard-key', $key->getKey());
    }
}
