<?php

declare(strict_types=1);

namespace Tests\Smoke;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * What versions 1.0.0 and 2.x left in osTicket's /api/ directory: their
 * endpoint scripts and a block of rewrite rules in /api/.htaccess. A
 * leftover script answers 404, and the upgrade removes scripts and block.
 *
 * The scripts are the ones of tests/fixtures/legacy-scripts, put into the
 * real /api/ directory under their shipped names.
 */
#[CoversNothing]
final class LegacyScriptsSmokeTest extends SmokeTestCase
{
    private const API_DIR = self::OSTICKET_ROOT . 'api/';
    private const FIXTURES = __DIR__ . '/../fixtures/';

    /**
     * Shipped name => fixture whose content is put under that name (a 1.0.0
     * script also under a second shipped name)
     */
    private const SCRIPTS = [
        'tickets-get.php' => 'legacy-scripts/v2.5.0-tickets-get.txt',
        'tickets-delete.php' => 'legacy-scripts/v1.0.0-tickets-get.txt',
    ];

    private string $originalHtaccess = '';

    protected function setUp(): void
    {
        $this->originalHtaccess = (string)file_get_contents(self::API_DIR . '.htaccess');

        foreach (self::SCRIPTS as $name => $fixture) {
            copy(self::FIXTURES . $fixture, self::API_DIR . $name);
        }

        // The block the old installer put in front of </IfModule>
        $block = (string)file_get_contents(self::FIXTURES . 'legacy-htaccess.template');
        $position = strpos($this->originalHtaccess, '</IfModule>');
        $this->assertNotFalse($position);
        file_put_contents(
            self::API_DIR . '.htaccess',
            substr_replace($this->originalHtaccess, "\n" . $block . "\n", $position, 0)
        );
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::SCRIPTS) as $name) {
            @unlink(self::API_DIR . $name);
        }
        file_put_contents(self::API_DIR . '.htaccess', $this->originalHtaccess);
    }

    #[Test]
    public function aLeftoverScriptAnswers404WithAPointerToTheNewUrls(): void
    {
        $number = self::createTicket(self::uniqueSubject('Legacy'));

        foreach (array_keys(self::SCRIPTS) as $name) {
            $response = self::request('GET', "/{$name}/{$number}.json", self::keyWithAllPermissions());

            self::assertJsonError(404, $response);
            $this->assertStringContainsString('/api/tickets/', $response->json()['message'], $name);
        }

        // The ticket is still there: no leftover script served the request
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions());
        $this->assertSame(200, $ticket->status);
    }

    #[Test]
    public function theUpgradeRemovesTheScriptsAndTheRewriteBlock(): void
    {
        $current = self::pluginAction('installed-version');
        $this->assertNotSame('', $current, 'The plugin has not stored its version');
        self::pluginAction('set-installed-version', '2.4.0');

        // Any request runs the plugin's bootstrap and so the upgrade
        $response = self::request('GET', '/tickets/statuses.json', self::keyWithAllPermissions());
        $this->assertSame(200, $response->status, $response->body);

        clearstatcache();
        foreach (array_keys(self::SCRIPTS) as $name) {
            $this->assertFileDoesNotExist(self::API_DIR . $name);
        }
        $this->assertSame($this->originalHtaccess, file_get_contents(self::API_DIR . '.htaccess'));
        $this->assertSame($current, self::pluginAction('installed-version'));
    }

    #[Test]
    public function theUpgradeKeepsFilesThatAreNotThePlugins(): void
    {
        // A file with a shipped name but foreign content stays
        $current = self::pluginAction('installed-version');
        file_put_contents(self::API_DIR . 'tickets-stats.php', "<?php\n// written by the admin\n");
        try {
            self::pluginAction('set-installed-version', '2.4.0');
            $response = self::request('GET', '/tickets/statuses.json', self::keyWithAllPermissions());
            $this->assertSame(200, $response->status, $response->body);

            clearstatcache();
            // The upgrade ran: the plugin's own scripts are gone and the version moved on
            foreach (array_keys(self::SCRIPTS) as $name) {
                $this->assertFileDoesNotExist(self::API_DIR . $name);
            }
            $this->assertSame($current, self::pluginAction('installed-version'));
            // ... and left the file that is not the plugin's
            $this->assertFileExists(self::API_DIR . 'tickets-stats.php');
            $this->assertFileExists(self::API_DIR . 'index.php');
            $this->assertFileExists(self::API_DIR . 'http.php');
        } finally {
            @unlink(self::API_DIR . 'tickets-stats.php');
        }
    }
}
