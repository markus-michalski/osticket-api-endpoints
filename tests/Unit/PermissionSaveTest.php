<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ApiEndpoints\Enums\Permission;

if (!defined('API_KEY_TABLE')) {
    define('API_KEY_TABLE', 'ost_api_key');
}

require_once __DIR__ . '/../../config.php';

/**
 * Saving the plugin config writes the permission checkboxes of every API key
 * shown in the form, also when boxes were cleared.
 */
#[CoversClass(ApiEndpointsConfig::class)]
class PermissionSaveTest extends TestCase
{
    protected function setUp(): void
    {
        TestDb::reset();
        TestDb::$handler = function (string $sql) {
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [['Field' => 'x']];
            }
            if (str_starts_with($sql, 'SELECT id FROM')) {
                // key 3 was created after the form was opened
                return [['id' => 1], ['id' => 2], ['id' => 3]];
            }
            return true;
        };
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = [];
        TestDb::reset();
    }

    private function save(): void
    {
        $config = [];
        $errors = [];
        (new ApiEndpointsConfig())->pre_save($config, $errors);
    }

    #[Test]
    public function clearingAllBoxesWritesZeroForEveryKey(): void
    {
        $_POST = [ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1', 'api_key_permissions_shown' => ['1', '2']];

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(2, $updates);
        foreach ($updates as $sql) {
            $setClause = strstr($sql, ' WHERE', true);
            $this->assertStringNotContainsString('= 1', $setClause);
        }
    }

    #[Test]
    public function statsOnlySelectionIsSaved(): void
    {
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['1', '2'],
            'api_key_stats_permissions' => [1 => '1'],
        ];

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(2, $updates);
        $this->assertStringContainsString('`can_read_stats` = 1', $updates[0]);
        $this->assertStringContainsString('`can_create_tickets` = 0', $updates[0]);
        $this->assertStringContainsString('`can_read_stats` = 0', $updates[1]);
    }

    #[Test]
    public function checkedBoxesAreSavedPerKey(): void
    {
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['1', '2'],
            'api_key_create_permissions' => [2 => '1'],
        ];

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(2, $updates);
        $this->assertStringContainsString('`can_create_tickets` = 0', $updates[0]);
        $this->assertStringContainsString('`can_create_tickets` = 1', $updates[1]);
    }

    #[Test]
    public function keysNotShownInTheFormAreLeftUntouched(): void
    {
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['1', '2', 'x', '-4'],
        ];

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(2, $updates);
        $this->assertStringEndsWith('WHERE `id` = 1', $updates[0]);
        $this->assertStringEndsWith('WHERE `id` = 2', $updates[1]);
    }

    #[Test]
    public function nonScalarKeyIdsAreIgnored(): void
    {
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['2', [3], ['id' => '3']],
        ];

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(1, $updates);
        $this->assertStringEndsWith('WHERE `id` = 2', $updates[0]);
    }

    #[Test]
    public function formWithoutPermissionTableLeavesKeysUntouched(): void
    {
        $_POST = ['enabled' => '1'];

        $this->save();

        $this->assertSame([], TestDb::updates());
    }

    #[Test]
    public function everyPermissionIsSavedFromItsOwnCheckbox(): void
    {
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['7'],
        ];
        foreach (Permission::cases() as $permission) {
            $_POST['api_key_' . $permission->formKey() . '_permissions'] = [7 => '1'];
        }

        $this->save();

        $updates = TestDb::updates();
        $this->assertCount(1, $updates);
        foreach (Permission::cases() as $permission) {
            $this->assertStringContainsString('`' . $permission->value . '` = 1', $updates[0]);
        }
    }

    #[Test]
    public function missingPluginColumnsAreNeitherSavedNorShown(): void
    {
        TestDb::$handler = function (string $sql) {
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [];
            }
            if (str_starts_with($sql, 'SELECT id, ipaddr')) {
                $this->assertStringNotContainsString('can_update_tickets', $sql);
                return [[
                    'id' => 1, 'ipaddr' => '127.0.0.1', 'apikey' => 'ABCDEF0123456789',
                    'isactive' => 1, 'can_create_tickets' => 1,
                    'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00',
                ]];
            }
            return true;
        };
        $_POST = [
            ApiEndpointsConfig::PERMISSIONS_FORM_MARKER => '1',
            'api_key_permissions_shown' => ['1'],
            'api_key_update_permissions' => [1 => '1'],
        ];

        $this->save();
        $html = ApiEndpointsConfig::renderApiKeyPermissionsTable();

        $this->assertSame(['UPDATE ost_api_key SET `can_create_tickets` = 0 WHERE `id` = 1'], TestDb::updates());
        $this->assertStringContainsString('name="api_key_create_permissions[1]"', $html);
        $this->assertStringNotContainsString('api_key_update_permissions', $html);
    }

    #[Test]
    public function permissionTableShowsLabelAndEndpointOfEveryPermission(): void
    {
        TestDb::$handler = function (string $sql) {
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [['Field' => 'x']];
            }
            if (str_starts_with($sql, 'SELECT id, ipaddr')) {
                return [[
                    'id' => 1, 'ipaddr' => '127.0.0.1', 'apikey' => 'ABCDEF0123456789',
                    'isactive' => 1, 'can_create_tickets' => 0, 'can_update_tickets' => 0,
                    'can_read_tickets' => 0, 'can_search_tickets' => 0, 'can_delete_tickets' => 0,
                    'can_read_stats' => 1, 'can_manage_subtickets' => 0,
                    'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00',
                ]];
            }
            return true;
        };

        $html = ApiEndpointsConfig::renderApiKeyPermissionsTable();

        foreach (Permission::cases() as $permission) {
            $name = 'api_key_' . $permission->formKey() . '_permissions[1]';
            $this->assertStringContainsString('name="' . $name . '"', $html);
            $this->assertStringContainsString('<strong>' . $permission->label() . '</strong>', $html);
            $this->assertStringContainsString(
                '<span class="permission-endpoint">' . $permission->endpoint() . '</span>',
                $html
            );
        }
        $this->assertMatchesRegularExpression('/name="api_key_stats_permissions\[1\]"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="api_key_read_permissions\[1\]"[^>]*checked/', $html);
    }

    #[Test]
    public function permissionTableRendersFormMarker(): void
    {
        TestDb::$handler = function (string $sql) {
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [['Field' => 'x']];
            }
            if (str_starts_with($sql, 'SELECT id, ipaddr')) {
                return [[
                    'id' => 1, 'ipaddr' => '127.0.0.1', 'apikey' => 'ABCDEF0123456789',
                    'isactive' => 1, 'can_create_tickets' => 0, 'can_update_tickets' => 0,
                    'can_read_tickets' => 0, 'can_search_tickets' => 0, 'can_delete_tickets' => 0,
                    'can_read_stats' => 0, 'can_manage_subtickets' => 0,
                    'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00',
                ]];
            }
            return true;
        };

        $html = ApiEndpointsConfig::renderApiKeyPermissionsTable();

        $this->assertStringContainsString(
            'type="hidden" name="' . ApiEndpointsConfig::PERMISSIONS_FORM_MARKER . '" value="1"',
            $html
        );
        $this->assertStringContainsString(
            '<input type="hidden" name="api_key_permissions_shown[]" value="1" />',
            $html
        );
    }
}
