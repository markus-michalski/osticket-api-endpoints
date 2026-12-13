<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Endpoint scripts that an older version copied into osTicket's /api/ and
 * that could not be removed must no longer serve requests: every endpoint
 * is a route of the api dispatcher.
 *
 * Scripts of 2.x call ApiBootstrap::initialize() from lib/ApiBootstrap.php;
 * scripts of 1.0.0 create ExtendedTicketApiController or
 * SubticketApiController from controllers/. Those three global names are
 * declared only by these legacy files, which only the old scripts load.
 * Each test runs in its own process, so the names never exist in the
 * process of the other tests.
 *
 * The answer is 404, not 410: osTicket's Http::response() sends a status
 * code it has no text for as 500.
 */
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

    /** @return array<string, array{string, string}> File and what the old scripts call */
    public static function legacyEntryPoints(): array
    {
        return [
            '2.x scripts' => ['lib/ApiBootstrap.php', 'initialize'],
            '1.0.0 ticket scripts' => ['controllers/ExtendedTicketApiController.php', 'ExtendedTicketApiController'],
            '1.0.0 subticket scripts' => ['controllers/SubticketApiController.php', 'SubticketApiController'],
        ];
    }

    #[Test]
    #[DataProvider('legacyEntryPoints')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function leftoverEndpointScriptsAnswerNotFound(string $file, string $entry): void
    {
        // The way the old scripts load it: with the plugin disabled osTicket
        // has not loaded the plugin, so the file must load what it needs.
        // The v1.0.0 ticket scripts also load lib/XmlHelper.php.
        require_once __DIR__ . '/../../' . $file;
        require_once __DIR__ . '/../../lib/XmlHelper.php';

        try {
            if ($entry === 'initialize') {
                ApiBootstrap::initialize();
            } else {
                new $entry(null);
            }
            $this->fail('the leftover script was served');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        $this->assertSame(404, Http::$lastResponse['code'] ?? null);
        $this->assertSame('404 Not Found', Http::$lastResponse['statusLine'] ?? null);
        $body = json_decode((string)Http::$lastResponse['content'], true);
        $this->assertStringContainsString('/api/tickets/', $body['message']);
        $this->assertStringNotContainsStringIgnoringCase('plugin', $body['message']);
    }

    /**
     * Scripts of 2.0.0 did not load osTicket before they called the plugin,
     * so osTicket's Http class does not exist there; the answer is still a
     * 404 with the pointer
     */
    #[Test]
    public function aLeftoverScriptOf200AnswersWithoutOsTicketLoaded(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'legacy-probe');
        file_put_contents($script, "<?php\nrequire " . var_export(dirname(__DIR__, 2) . '/lib/ApiBootstrap.php', true)
            . ";\nregister_shutdown_function(fn() => fwrite(STDERR, '[status ' . http_response_code() . ']'));\n"
            . "ApiBootstrap::initialize();\n");

        try {
            // The status goes to stderr through a shutdown function; the
            // body is on stdout
            $output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            unlink($script);
        }

        $this->assertStringEndsWith('[status 404]', $output, 'the answer is not a 404');
        $body = json_decode(substr($output, 0, -strlen('[status 404]')), true);
        $this->assertIsArray($body, $output);
        $this->assertTrue($body['error']);
        $this->assertStringContainsString('/api/tickets/', $body['message']);
    }

    /**
     * Without a leftover script, the plugin declares no generic global
     * class names
     */
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function thePluginDeclaresOnlyItsOwnGlobalClasses(): void
    {
        $before = array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits());
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
        require_once __DIR__ . '/../../lib/Controllers/SubticketApiController.php';
        $added = array_diff(
            array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()),
            $before
        );

        $global = array_values(array_filter($added, fn(string $c) => !str_contains($c, '\\')));
        sort($global);
        $this->assertSame(['ApiEndpointsConfig', 'ApiEndpointsPlugin'], $global);
    }
}
