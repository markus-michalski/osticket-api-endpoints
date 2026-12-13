<?php

declare(strict_types=1);

use ApiEndpoints\Enums\Permission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/Enums/Permission.php';

/**
 * The Permission enum is the single list of the API key permission columns.
 */
#[CoversClass(Permission::class)]
class PermissionEnumTest extends TestCase
{
    #[Test]
    public function createTicketsIsOsTicketsOwnColumn(): void
    {
        $this->assertTrue(Permission::CreateTickets->isCoreColumn());
        foreach (Permission::pluginColumns() as $permission) {
            $this->assertFalse($permission->isCoreColumn(), $permission->value);
        }
    }

    #[Test]
    public function pluginColumnsAreEveryCaseButTheCoreColumn(): void
    {
        $this->assertSame(
            [
                'can_update_tickets',
                'can_read_tickets',
                'can_search_tickets',
                'can_delete_tickets',
                'can_read_stats',
                'can_manage_subtickets',
            ],
            array_map(fn(Permission $p) => $p->value, Permission::pluginColumns())
        );
    }

    #[Test]
    public function eachPluginColumnFollowsThePreviousColumn(): void
    {
        $previous = Permission::CreateTickets;
        foreach (Permission::pluginColumns() as $permission) {
            $this->assertSame($previous, $permission->previous(), $permission->value);
            $previous = $permission;
        }
        $this->assertNull(Permission::CreateTickets->previous());
    }

    #[Test]
    public function formKeysAreUniqueAndStable(): void
    {
        $this->assertSame(
            ['create', 'update', 'read', 'search', 'delete', 'stats', 'subticket'],
            array_map(fn(Permission $p) => $p->formKey(), Permission::cases())
        );
    }

    #[Test]
    public function columnNamesListEveryCase(): void
    {
        $this->assertSame(
            array_map(fn(Permission $p) => $p->value, Permission::cases()),
            Permission::columnNames()
        );
    }
}
