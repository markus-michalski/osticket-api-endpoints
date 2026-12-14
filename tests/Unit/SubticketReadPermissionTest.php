<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\SubticketApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Reading parent/child tickets needs the read permission in addition to the
 * subtickets permission.
 */
#[CoversClass(SubticketApiController::class)]
class SubticketReadPermissionTest extends TestCase
{
    private SubticketApiController $controller;

    protected function setUp(): void
    {
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = [];
        TicketStatus::$mockData = [];
        SubticketPlugin::$mockEnabled = true;

        Ticket::$mockData[20] = new Ticket(['id' => 20, 'number' => '100020', 'subject' => 'Parent', 'dept_id' => 1]);
        Ticket::$mockData[10] = new Ticket(['id' => 10, 'number' => '100010', 'subject' => 'Child', 'dept_id' => 1, 'pid' => 20]);

        $this->controller = new SubticketApiController();
    }

    private function useKey(array $data): void
    {
        $this->controller->setTestApiKey(new API(['key' => 'k'] + $data));
    }

    private function errorCode(callable $call): ?int
    {
        try {
            $call();
        } catch (Exception $e) {
            return $e->getCode();
        }
        return null;
    }

    #[Test]
    public function getParentNeedsReadPermission(): void
    {
        $this->useKey(['can_manage_subtickets' => true]);

        $this->assertSame(403, $this->errorCode(fn() => $this->controller->getParent('100010')));
    }

    #[Test]
    public function getListNeedsReadPermission(): void
    {
        $this->useKey(['can_manage_subtickets' => true]);

        $this->assertSame(403, $this->errorCode(fn() => $this->controller->getList('100020')));
    }

    #[Test]
    public function keyWithBothPermissionsReadsParentAndChildren(): void
    {
        $this->useKey(['can_manage_subtickets' => true, 'can_read_tickets' => true]);

        $parent = $this->controller->getParent('100010');
        $children = $this->controller->getList('100020');

        $this->assertSame('100020', $parent['parent']['number']);
        $this->assertSame('100010', $children['children'][0]['number']);
    }

    #[Test]
    public function apiKeyIsResolvedOncePerRequest(): void
    {
        API::$mockData['test-key'] = new API(['key' => 'k', 'can_manage_subtickets' => true, 'can_read_tickets' => true]);
        $controller = new class extends SubticketApiController {
            public int $keyLookups = 0;

            public function requireApiKey()
            {
                $this->keyLookups++;
                return parent::requireApiKey();
            }
        };

        $controller->getParent('100010');

        $this->assertSame(1, $controller->keyLookups);
    }
}
