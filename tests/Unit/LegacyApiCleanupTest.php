<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ApiEndpoints\LegacyApiCleanup;

require_once __DIR__ . '/../../lib/LegacyApiCleanup.php';

/**
 * Removing what earlier versions wrote into osTicket's /api/: the
 * endpoint scripts and the rewrite block in /api/.htaccess. Nothing else in
 * that directory may be touched.
 */
#[CoversClass(LegacyApiCleanup::class)]
class LegacyApiCleanupTest extends TestCase
{
    /** osTicket v1.18.5 api/.htaccess */
    private const CORE_HTACCESS = "<IfModule mod_rewrite.c>\n\nRewriteEngine On\n\n"
        . "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\n"
        . "RewriteCond %{REQUEST_URI} (.*/api)\n\nRewriteRule ^(.*)$ %1/http.php/\$1 [L]\n\n</IfModule>";

    /** What an old version copied into /api/ */
    private const LEGACY_SCRIPT = "<?php\nrequire_once '../main.inc.php';\n"
        . "require_once INCLUDE_DIR . 'plugins/api-endpoints/lib/ApiBootstrap.php';\n"
        . "\$bootstrap = ApiBootstrap::initialize();\n";

    private string $apiDir;

    protected function setUp(): void
    {
        $this->apiDir = sys_get_temp_dir() . '/api-cleanup-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->apiDir);
    }

    protected function tearDown(): void
    {
        chmod($this->apiDir, 0755);
        foreach (glob($this->apiDir . '{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                chmod($file, 0644);
                unlink($file);
            }
        }
        rmdir($this->apiDir);
    }

    /**
     * .htaccess with the old block inserted the way addHtaccessRule() did it
     */
    private function htaccessWithLegacyBlock(string $core = self::CORE_HTACCESS): string
    {
        $template = (string)file_get_contents(__DIR__ . '/../fixtures/legacy-htaccess.template');
        $pos = strpos($core, '</IfModule>');

        return substr_replace($core, "\n" . $template . "\n", $pos, 0);
    }

    private function cleanup(): LegacyApiCleanup
    {
        return new LegacyApiCleanup($this->apiDir);
    }

    #[Test]
    public function removesTheScriptsOlderVersionsDeployed(): void
    {
        foreach (LegacyApiCleanup::SCRIPTS as $script) {
            file_put_contents($this->apiDir . $script, self::LEGACY_SCRIPT);
        }
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame([], $errors);
        foreach (LegacyApiCleanup::SCRIPTS as $script) {
            $this->assertFileDoesNotExist($this->apiDir . $script);
        }
    }

    #[Test]
    public function listsEveryScriptOlderVersionsShipped(): void
    {
        $this->assertSame([
            'tickets-attachment-download.php',
            'tickets-delete.php',
            'tickets-get.php',
            'tickets-search.php',
            'tickets-stats.php',
            'tickets-statuses.php',
            'tickets-subtickets-create.php',
            'tickets-subtickets-list.php',
            'tickets-subtickets-parent.php',
            'tickets-subtickets-unlink.php',
            'tickets-update.php',
        ], LegacyApiCleanup::SCRIPTS);
    }

    #[Test]
    public function keepsFilesThePluginDidNotWrite(): void
    {
        file_put_contents($this->apiDir . 'tickets-custom.php', self::LEGACY_SCRIPT);
        file_put_contents($this->apiDir . 'http.php', "<?php // core\n");
        file_put_contents($this->apiDir . 'tickets-get.php', "<?php // the admin's own script\n");
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertFileExists($this->apiDir . 'tickets-custom.php');
        $this->assertFileExists($this->apiDir . 'http.php');
        $this->assertFileExists($this->apiDir . 'tickets-get.php');
    }

    #[Test]
    public function removesTheRewriteBlockAndKeepsTheCoreRules(): void
    {
        file_put_contents($this->apiDir . '.htaccess', $this->htaccessWithLegacyBlock());
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $content = (string)file_get_contents($this->apiDir . '.htaccess');
        $this->assertStringNotContainsString('API Endpoints Plugin', $content);
        $this->assertStringNotContainsString('tickets-', $content);
        $this->assertSame(self::CORE_HTACCESS, $content);
    }

    public static function shippedScripts(): array
    {
        return [
            'v1.0.0' => ['v1.0.0-tickets-get.txt'],
            'v2.5.0' => ['v2.5.0-tickets-get.txt'],
        ];
    }

    #[Test]
    #[DataProvider('shippedScripts')]
    public function removesTheScriptsOfEveryShippedVersion(string $fixture): void
    {
        copy(__DIR__ . '/../fixtures/legacy-scripts/' . $fixture, $this->apiDir . 'tickets-get.php');
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertFileDoesNotExist($this->apiDir . 'tickets-get.php');
    }

    #[Test]
    public function removesTheBlockFromAnHtaccessWithWindowsLineEndings(): void
    {
        file_put_contents($this->apiDir . '.htaccess', str_replace("\n", "\r\n", $this->htaccessWithLegacyBlock()));
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame(
            str_replace("\n", "\r\n", self::CORE_HTACCESS),
            file_get_contents($this->apiDir . '.htaccess')
        );
    }

    #[Test]
    public function leavesAMarkerWithoutRulesAlone(): void
    {
        $template = (string)file_get_contents(__DIR__ . '/../fixtures/legacy-htaccess.template');
        $marker = implode("\n", array_slice(explode("\n", $template), 0, 2)) . "\n# rules removed by the admin\n";
        $content = str_replace('</IfModule>', $marker . "</IfModule>", self::CORE_HTACCESS);
        file_put_contents($this->apiDir . '.htaccess', $content);
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame($content, file_get_contents($this->apiDir . '.htaccess'));
    }

    #[Test]
    public function replacesTheHtaccessAtomicallyAndKeepsItsPermissions(): void
    {
        file_put_contents($this->apiDir . '.htaccess', $this->htaccessWithLegacyBlock());
        chmod($this->apiDir . '.htaccess', 0640);
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame(0640, fileperms($this->apiDir . '.htaccess') & 0777);
        $this->assertSame([], glob($this->apiDir . '*.tmp') ?: []);
        $this->assertSame([], glob($this->apiDir . '.*.tmp') ?: []);
    }

    #[Test]
    public function reportsAnHtaccessItCannotRead(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores file permissions');
        }
        file_put_contents($this->apiDir . '.htaccess', $this->htaccessWithLegacyBlock());
        chmod($this->apiDir . '.htaccess', 0000);
        $errors = [];

        $this->assertFalse($this->cleanup()->run($errors));

        $this->assertSame(['Could not read /api/.htaccess'], $errors);
    }

    #[Test]
    public function keepsAdminLinesAfterTheBlock(): void
    {
        $core = str_replace('</IfModule>', "# admin note\nRewriteRule ^custom\\.php - [L]\n</IfModule>", self::CORE_HTACCESS);
        $template = (string)file_get_contents(__DIR__ . '/../fixtures/legacy-htaccess.template');
        $pos = strpos($core, '# admin note');
        file_put_contents($this->apiDir . '.htaccess', substr_replace($core, "\n" . $template . "\n", $pos, 0));
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $content = (string)file_get_contents($this->apiDir . '.htaccess');
        $this->assertStringContainsString("# admin note\nRewriteRule ^custom\\.php - [L]\n</IfModule>", $content);
        $this->assertStringNotContainsString('tickets-', $content);
    }

    #[Test]
    public function leavesAnHtaccessWithoutTheBlockUnchanged(): void
    {
        file_put_contents($this->apiDir . '.htaccess', self::CORE_HTACCESS);
        $errors = [];

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame(self::CORE_HTACCESS, file_get_contents($this->apiDir . '.htaccess'));
    }

    #[Test]
    public function succeedsWhenThereIsNothingToClean(): void
    {
        $errors = [];

        $this->assertTrue((new LegacyApiCleanup($this->apiDir . 'missing/'))->run($errors));
        $this->assertTrue($this->cleanup()->run($errors));
        $this->assertSame([], $errors);
    }

    #[Test]
    public function isIdempotent(): void
    {
        file_put_contents($this->apiDir . 'tickets-get.php', self::LEGACY_SCRIPT);
        file_put_contents($this->apiDir . '.htaccess', $this->htaccessWithLegacyBlock());
        $errors = [];
        $this->cleanup()->run($errors);
        $after = file_get_contents($this->apiDir . '.htaccess');

        $this->assertTrue($this->cleanup()->run($errors));

        $this->assertSame($after, file_get_contents($this->apiDir . '.htaccess'));
        $this->assertSame([], $errors);
    }

    #[Test]
    public function reportsAnHtaccessItCannotWrite(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores file permissions');
        }
        file_put_contents($this->apiDir . '.htaccess', $this->htaccessWithLegacyBlock());
        chmod($this->apiDir . '.htaccess', 0444);
        $errors = [];

        $this->assertFalse($this->cleanup()->run($errors));

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('API Endpoints Plugin', (string)file_get_contents($this->apiDir . '.htaccess'));
    }

    #[Test]
    public function reportsAScriptItCannotRemove(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores file permissions');
        }
        file_put_contents($this->apiDir . 'tickets-get.php', self::LEGACY_SCRIPT);
        chmod($this->apiDir, 0555);
        $errors = [];

        $this->assertFalse($this->cleanup()->run($errors));

        $this->assertNotEmpty($errors);
        $this->assertFileExists($this->apiDir . 'tickets-get.php');
    }
}
