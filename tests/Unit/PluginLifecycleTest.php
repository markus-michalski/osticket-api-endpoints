<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ApiEndpoints\Enums\Permission;

if (!defined('API_KEY_TABLE')) {
    define('API_KEY_TABLE', 'ost_api_key');
}

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

/**
 * Plugin with a persistent config, a packaged version and a temporary
 * directory in place of osTicket's /api/.
 */
class LifecycleTestPlugin extends ApiEndpointsPlugin
{
    public $info;
    public int $now = 1000000;
    private ApiEndpointsConfig $testConfig;

    public function __construct(private string $apiDir, ?string $packagedVersion, array $config)
    {
        $this->info = $packagedVersion === null ? [] : ['version' => $packagedVersion];
        $this->testConfig = new ApiEndpointsConfig();
        foreach ($config as $key => $value) {
            $this->testConfig->set($key, $value);
        }
    }

    public function getConfig()
    {
        return $this->testConfig;
    }

    protected function legacyApiDir(): string
    {
        return $this->apiDir;
    }

    protected function now(): int
    {
        return $this->now;
    }
}

/**
 * Install and upgrade: the plugin adds its API key columns, removes what
 * older versions wrote into /api/, and writes no file outside its own
 * directory.
 */
#[CoversClass(ApiEndpointsPlugin::class)]
class PluginLifecycleTest extends TestCase
{
    private const LEGACY_SCRIPT = "<?php\n\$bootstrap = ApiBootstrap::initialize();\n";

    private string $apiDir;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        TestDb::reset();
        Signal::reset();
        $this->apiDir = sys_get_temp_dir() . '/api-lifecycle-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->apiDir);
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->apiDir . '{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->apiDir);
        TestDb::reset();
        Signal::reset();
        ApiEndpointsPlugin::$cached_config = null;
        ini_set('error_log', $this->previousErrorLog);
    }

    private function plugin(?string $packaged, ?string $installed): LifecycleTestPlugin
    {
        return new LifecycleTestPlugin($this->apiDir, $packaged, [
            'enabled' => false,
            'installed_version' => $installed,
        ]);
    }

    /**
     * Every column already exists
     */
    private function columnsExist(): void
    {
        TestDb::$handler = fn(string $sql) => str_starts_with($sql, 'SHOW COLUMNS') ? [['Field' => 'x']] : true;
    }

    /**
     * Columns are missing and cannot be added
     */
    private function alterFails(): void
    {
        TestDb::$handler = fn(string $sql) => str_starts_with($sql, 'SHOW COLUMNS') ? [] : !str_starts_with($sql, 'ALTER');
    }

    /** @return list<string> */
    private function apiDirListing(): array
    {
        $files = array_map('basename', glob($this->apiDir . '{,.}*', GLOB_BRACE) ?: []);
        $files = array_values(array_diff($files, ['.', '..']));
        sort($files);

        return $files;
    }

    #[Test]
    public function addsEveryPluginPermissionColumnAfterThePreviousOne(): void
    {
        TestDb::$handler = fn(string $sql) => str_starts_with($sql, 'SHOW COLUMNS') ? [] : true;
        $errors = [];

        $this->assertTrue($this->plugin('3.0.0', null)->extendApiKeyTable($errors));

        $alters = array_values(array_filter(TestDb::$queries, fn($q) => str_starts_with($q, 'ALTER')));
        $expected = [];
        foreach (Permission::pluginColumns() as $permission) {
            $expected[] = sprintf(
                'ALTER TABLE `ost_api_key` ADD COLUMN `%s` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 AFTER `%s`',
                $permission->value,
                $permission->previous()->value
            );
        }
        $this->assertSame($expected, $alters);
        $this->assertSame([], $errors);
    }

    #[Test]
    public function upgradesOnceWhenThePackagedVersionIsNew(): void
    {
        $this->columnsExist();
        file_put_contents($this->apiDir . 'tickets-get.php', self::LEGACY_SCRIPT);
        $plugin = $this->plugin('3.0.0', '2.5.0');

        $plugin->bootstrap();

        $this->assertSame('3.0.0', $plugin->getConfig()->get('installed_version'));
        $this->assertFileDoesNotExist($this->apiDir . 'tickets-get.php');
        $this->assertNotEmpty(TestDb::$queries);
    }

    #[Test]
    public function keepsTheStoredVersionWhenTheUpgradeFails(): void
    {
        $this->alterFails();
        $plugin = $this->plugin('3.0.0', '2.5.0');

        $plugin->bootstrap();

        $this->assertSame('2.5.0', $plugin->getConfig()->get('installed_version'));
    }

    #[Test]
    public function legacyFilesThatCannotBeRemovedDoNotBlockTheUpgrade(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores file permissions');
        }
        $this->columnsExist();
        file_put_contents($this->apiDir . 'tickets-get.php', self::LEGACY_SCRIPT);
        chmod($this->apiDir, 0555);
        $log = tempnam(sys_get_temp_dir(), 'api-log');
        ini_set('error_log', $log);
        $plugin = $this->plugin('3.0.0', '2.5.0');

        try {
            @$plugin->bootstrap();
        } finally {
            chmod($this->apiDir, 0755);
            ini_set('error_log', '/dev/null');
        }

        // Left-over scripts answer 404 and do no harm; a retry on every
        // request would cost more than they do
        $this->assertSame('3.0.0', $plugin->getConfig()->get('installed_version'));
        $this->assertStringContainsString('/api/tickets-get.php', (string)file_get_contents($log));
        unlink($log);
    }

    #[Test]
    public function doesNothingWhileTheStoredVersionIsCurrent(): void
    {
        file_put_contents($this->apiDir . 'tickets-get.php', self::LEGACY_SCRIPT);
        $plugin = $this->plugin('3.0.0', '3.0.0');

        $plugin->bootstrap();

        $this->assertSame([], TestDb::$queries);
        $this->assertFileExists($this->apiDir . 'tickets-get.php');
    }

    #[Test]
    public function doesNothingWithoutAKnownPackagedVersion(): void
    {
        $plugin = $this->plugin(null, '2.5.0');

        $plugin->bootstrap();

        $this->assertSame([], TestDb::$queries);
        $this->assertSame('2.5.0', $plugin->getConfig()->get('installed_version'));
    }

    #[Test]
    public function enableWritesNothingIntoTheApiDirectory(): void
    {
        $this->columnsExist();
        $htaccess = "<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>";
        file_put_contents($this->apiDir . '.htaccess', $htaccess);
        file_put_contents($this->apiDir . 'http.php', "<?php // core\n");

        $result = $this->plugin('3.0.0', null)->enable();

        $this->assertTrue($result);
        $this->assertSame(['.htaccess', 'http.php'], $this->apiDirListing());
        $this->assertSame($htaccess, file_get_contents($this->apiDir . '.htaccess'));
    }

    #[Test]
    public function enableRemovesLeftoversOfAnOlderInstall(): void
    {
        $this->columnsExist();
        file_put_contents($this->apiDir . 'tickets-stats.php', self::LEGACY_SCRIPT);

        $this->assertTrue($this->plugin('3.0.0', null)->enable());

        $this->assertFileDoesNotExist($this->apiDir . 'tickets-stats.php');
    }

    #[Test]
    public function aFailedUpgradeIsNotRetriedBeforeTheWaitTimeIsOver(): void
    {
        $this->alterFails();
        $plugin = $this->plugin('3.0.0', '2.5.0');
        $plugin->bootstrap();
        $this->assertNotEmpty(TestDb::$queries);
        TestDb::$queries = [];

        $plugin->now += ApiEndpointsPlugin::UPGRADE_RETRY_SECONDS - 1;
        $plugin->bootstrap();

        $this->assertSame([], TestDb::$queries);
        $this->assertSame('2.5.0', $plugin->getConfig()->get('installed_version'));
    }

    #[Test]
    public function aFailedUpgradeIsRetriedAfterTheWaitTime(): void
    {
        $this->alterFails();
        $plugin = $this->plugin('3.0.0', '2.5.0');
        $plugin->bootstrap();
        TestDb::$queries = [];

        $plugin->now += ApiEndpointsPlugin::UPGRADE_RETRY_SECONDS;
        $this->columnsExist();
        $plugin->bootstrap();

        $this->assertNotEmpty(TestDb::$queries);
        $this->assertSame('3.0.0', $plugin->getConfig()->get('installed_version'));
        $this->assertEmpty($plugin->getConfig()->get('upgrade_failed_at'));
    }

    #[Test]
    public function aFailedUpgradeLogsOncePerAttempt(): void
    {
        $this->alterFails();
        $log = tempnam(sys_get_temp_dir(), 'api-log');
        ini_set('error_log', $log);
        $plugin = $this->plugin('3.0.0', '2.5.0');

        $plugin->bootstrap();
        $plugin->bootstrap();
        $plugin->bootstrap();
        ini_set('error_log', '/dev/null');

        $this->assertSame(1, substr_count((string)file_get_contents($log), 'Upgrade to 3.0.0 failed'));
        unlink($log);
    }

    #[Test]
    public function registersTheApiRoutesOnlyWhileEnabled(): void
    {
        $this->columnsExist();
        $enabled = new LifecycleTestPlugin($this->apiDir, '3.0.0', ['enabled' => true, 'installed_version' => '3.0.0']);
        $enabled->bootstrap();
        $dispatcher = patterns('');
        Signal::send('api', $dispatcher);
        $this->assertNotEmpty($dispatcher->urls);

        Signal::reset();
        $disabled = new LifecycleTestPlugin($this->apiDir, '3.0.0', ['enabled' => false, 'installed_version' => '3.0.0']);
        $disabled->bootstrap();
        $dispatcher = patterns('');
        Signal::send('api', $dispatcher);

        $this->assertSame([], $dispatcher->urls);
    }
}
