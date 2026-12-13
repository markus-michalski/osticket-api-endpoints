<?php

declare(strict_types=1);

use ApiEndpoints\Enums\Permission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config.php';

/**
 * The plugin's settings form: its fields, their defaults, and the API key
 * permission table that is rendered anew on every display.
 */
#[CoversClass(ApiEndpointsConfig::class)]
class ConfigOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        TestDb::reset();
        TestDb::$handler = function (string $sql) {
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [['Field' => 'x']];
            }
            if (str_starts_with($sql, 'SELECT id, ipaddr')) {
                return [array_merge(
                    ['id' => 1, 'ipaddr' => '127.0.0.1', 'apikey' => 'ABCDEF0123456789', 'isactive' => 1,
                        'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00'],
                    array_fill_keys(Permission::columnNames(), 0)
                )];
            }
            return true;
        };
    }

    protected function tearDown(): void
    {
        TestDb::reset();
    }

    #[Test]
    public function theFormHasItsFieldsInOrder(): void
    {
        $options = (new ApiEndpointsConfig())->getOptions();

        $this->assertSame([
            'enabled',
            'section_endpoints',
            'endpoints_info',
            'section_permissions',
            'api_key_permissions_table',
            'section_markdown',
            'require_markdown_plugin',
            'installed_version',
        ], array_keys($options));
    }

    #[Test]
    public function theEndpointsAreOnAndMarkdownIsNotRequiredByDefault(): void
    {
        $options = (new ApiEndpointsConfig())->getOptions();

        $this->assertInstanceOf(BooleanField::class, $options['enabled']);
        $this->assertTrue($options['enabled']->get('default'));
        $this->assertInstanceOf(BooleanField::class, $options['require_markdown_plugin']);
        $this->assertFalse($options['require_markdown_plugin']->get('default'));
        $this->assertSame('', $options['installed_version']->get('default'));
    }

    /**
     * The table shows the keys as they are when the form is displayed, not
     * as they were when the form was built
     */
    #[Test]
    public function thePermissionTableIsRenderedOnEveryDisplay(): void
    {
        $field = (new ApiEndpointsConfig())->getOptions()['api_key_permissions_table'];

        $first = $field->getConfiguration()['content'];
        $queriesAfterFirst = count(TestDb::$queries);
        $second = $field->getConfiguration()['content'];

        $this->assertSame($first, $second);
        $this->assertGreaterThan($queriesAfterFirst, count(TestDb::$queries), 'the table was not read again');
        foreach (Permission::cases() as $permission) {
            $this->assertStringContainsString(htmlspecialchars($permission->label()), $first);
        }
        $this->assertStringContainsString(ApiEndpointsConfig::PERMISSIONS_FORM_MARKER, $first);
    }

    /**
     * Without osTicket's translation support the texts stay as they are
     */
    #[Test]
    public function textsStayUntranslatedWithoutTranslationSupport(): void
    {
        [$translate, $plural] = ApiEndpointsConfig::translate();

        $this->assertSame('Enable API Endpoints', $translate('Enable API Endpoints'));
        $this->assertSame('key', $plural('key', 'keys', 1));
        $this->assertSame('keys', $plural('key', 'keys', 2));
    }
}
