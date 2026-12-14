<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Services\TicketValidatorService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which fields an update or create request may set, depending on the key's
 * permissions: subticket links need the subtickets permission, statuses are
 * limited to open/closed states, and assigned agents must have access to the
 * ticket's department.
 */
#[CoversClass(ExtendedTicketApiController::class)]
#[CoversClass(TicketValidatorService::class)]
class UpdatePermissionScopeTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = [];
        TicketStatus::$mockData = [];
        Staff::$mockData = [];
        Dept::$mockData = [];
        Http::reset();
        TicketApiController::resetCalls();
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

        Ticket::$mockData[10] = new Ticket(['id' => 10, 'number' => '100010', 'dept_id' => 1]);
        Ticket::$mockData[20] = new Ticket(['id' => 20, 'number' => '100020', 'dept_id' => 2]);
        Dept::$mockData[1] = new Dept(['id' => 1, 'name' => 'Support']);
        Dept::$mockData[2] = new Dept(['id' => 2, 'name' => 'Sales']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        Http::reset();
    }

    private function giveKey(array $permissions): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'permissions' => $permissions]);
    }

    private function updateExpectingError(array $data): Exception
    {
        try {
            (new ExtendedTicketApiController())->update('100010', $data);
        } catch (Exception $e) {
            return $e;
        }
        $this->fail('Update was accepted');
    }

    // ---- rejected requests change nothing --------------------------------

    private function assertDeptAndTopicUnchanged(): void
    {
        $this->assertSame(1, (int)Ticket::$mockData[10]->getDeptId(), 'department was changed');
        $this->assertSame(1, (int)Ticket::$mockData[10]->getTopicId(), 'help topic was changed');
    }

    #[Test]
    public function refusedParentLeavesDepartmentAndTopicUnchanged(): void
    {
        Topic::$mockData = [7 => new Topic(['id' => 7, 'name' => 'Billing'])];
        $this->giveKey(['can_update_tickets' => true]);

        $e = $this->updateExpectingError(['departmentId' => 2, 'topicId' => 7, 'parentTicketNumber' => '100020']);

        $this->assertSame(403, $e->getCode());
        $this->assertDeptAndTopicUnchanged();
    }

    #[Test]
    public function refusedStatusLeavesDepartmentAndTopicUnchanged(): void
    {
        Topic::$mockData = [7 => new Topic(['id' => 7, 'name' => 'Billing'])];
        TicketStatus::$mockData[9] = new TicketStatus(['id' => 9, 'name' => 'Archived', 'state' => 'archived']);
        $this->giveKey(['can_update_tickets' => true]);

        $e = $this->updateExpectingError(['departmentId' => 2, 'topicId' => 7, 'statusId' => 9]);

        $this->assertSame(400, $e->getCode());
        $this->assertDeptAndTopicUnchanged();
    }

    #[Test]
    public function refusedAgentLeavesDepartmentAndTopicUnchanged(): void
    {
        Topic::$mockData = [7 => new Topic(['id' => 7, 'name' => 'Billing'])];
        Staff::$mockData[7] = new Staff(['id' => 7, 'name' => 'Agent', 'active' => true, 'departments' => [1]]);
        $this->giveKey(['can_update_tickets' => true]);

        $e = $this->updateExpectingError(['departmentId' => 2, 'topicId' => 7, 'staffId' => 7]);

        $this->assertSame(400, $e->getCode());
        $this->assertDeptAndTopicUnchanged();
    }

    public static function invalidNotes(): array
    {
        return [
            'array note' => [['note' => ['x']]],
            'array note format' => [['note' => 'Hello', 'noteFormat' => ['html']]],
            'unknown note format' => [['note' => 'Hello', 'noteFormat' => 'pdf']],
        ];
    }

    #[Test]
    #[DataProvider('invalidNotes')]
    public function refusedNoteLeavesTicketUnchanged(array $note): void
    {
        TicketStatus::$mockData[3] = new TicketStatus(['id' => 3, 'name' => 'Closed', 'state' => 'closed']);
        $this->giveKey(['can_update_tickets' => true]);
        $statusBefore = Ticket::$mockData[10]->getStatusId();

        $e = $this->updateExpectingError(['departmentId' => 2, 'statusId' => 3] + $note);

        $this->assertSame(400, $e->getCode());
        $this->assertSame(1, (int)Ticket::$mockData[10]->getDeptId(), 'department was changed');
        $this->assertSame($statusBefore, Ticket::$mockData[10]->getStatusId(), 'status was changed');
    }

    // ---- parent ticket on update -----------------------------------------

    #[Test]
    public function updateKeyWithoutSubticketPermissionCannotSetParent(): void
    {
        $this->giveKey(['can_update_tickets' => true]);

        $e = $this->updateExpectingError(['parentTicketNumber' => '100020']);

        $this->assertSame(403, $e->getCode());
        $this->assertNull(Ticket::$mockData[10]->getPid());
    }

    #[Test]
    public function parentPermissionIsCheckedBeforeTheParentLookup(): void
    {
        $this->giveKey(['can_update_tickets' => true]);

        $e = $this->updateExpectingError(['parentTicketNumber' => '999999']);

        $this->assertSame(403, $e->getCode());
    }

    #[Test]
    public function updateKeyWithSubticketPermissionSetsParent(): void
    {
        $this->giveKey(['can_update_tickets' => true, 'can_manage_subtickets' => true]);

        (new ExtendedTicketApiController())->update('100010', ['parentTicketNumber' => '100020']);

        $this->assertSame(20, Ticket::$mockData[10]->getPid());
    }

    // ---- status ------------------------------------------------------------

    public static function rejectedStates(): array
    {
        return [
            'deleted' => ['deleted'],
            'archived' => ['archived'],
        ];
    }

    #[Test]
    #[DataProvider('rejectedStates')]
    public function statusInStateIsRejected(string $state): void
    {
        $this->giveKey(['can_update_tickets' => true]);
        TicketStatus::$mockData[9] = new TicketStatus(['id' => 9, 'name' => ucfirst($state), 'state' => $state]);

        $e = $this->updateExpectingError(['statusId' => 9]);

        $this->assertSame(400, $e->getCode());
        $this->assertSame(1, Ticket::$mockData[10]->getStatusId());
    }

    #[Test]
    public function closedStatusIsAccepted(): void
    {
        $this->giveKey(['can_update_tickets' => true]);
        TicketStatus::$mockData[3] = new TicketStatus(['id' => 3, 'name' => 'Closed', 'state' => 'closed']);

        (new ExtendedTicketApiController())->update('100010', ['statusId' => 3]);

        $this->assertSame(3, Ticket::$mockData[10]->getStatusId());
    }

    // ---- assigned agent ----------------------------------------------------

    #[Test]
    public function agentWithoutAccessToDepartmentIsRejected(): void
    {
        $this->giveKey(['can_update_tickets' => true]);
        Staff::$mockData[7] = new Staff(['id' => 7, 'name' => 'Sales agent', 'departments' => [2]]);

        $e = $this->updateExpectingError(['staffId' => 7]);

        $this->assertSame(400, $e->getCode());
        $this->assertNull(Ticket::$mockData[10]->getStaffId());
    }

    #[Test]
    public function agentWithAccessToDepartmentIsAssigned(): void
    {
        $this->giveKey(['can_update_tickets' => true]);
        Staff::$mockData[7] = new Staff(['id' => 7, 'name' => 'Support agent', 'departments' => [1]]);

        (new ExtendedTicketApiController())->update('100010', ['staffId' => 7]);

        $this->assertSame(7, Ticket::$mockData[10]->getStaffId());
    }

    #[Test]
    public function agentIsCheckedAgainstTheNewDepartment(): void
    {
        $this->giveKey(['can_update_tickets' => true]);
        Staff::$mockData[7] = new Staff(['id' => 7, 'name' => 'Sales agent', 'departments' => [2]]);

        (new ExtendedTicketApiController())->update('100010', ['departmentId' => 2, 'staffId' => 7]);

        $this->assertSame(2, Ticket::$mockData[10]->getDeptId());
        $this->assertSame(7, Ticket::$mockData[10]->getStaffId());
    }

    // ---- parent ticket on create -------------------------------------------

    private function createWithParent(string $parentNumber): void
    {
        $_POST = [
            'subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm',
            'parentTicketNumber' => $parentNumber,
        ];
        // Errors are sent through the Http mock, which throws where osTicket
        // would exit; a created ticket is answered by the controller mock
        Http::$throwOnResponse = true;
        try {
            (new ApiEndpointsPlugin())->handleTicketCreation('json');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }
    }

    /** @return array<Ticket> */
    private function createdTickets(): array
    {
        return array_values(array_filter(
            Ticket::$mockData,
            fn($t) => !in_array($t->getId(), [10, 20], true)
        ));
    }

    #[Test]
    public function createKeyWithoutSubticketPermissionCannotSetParent(): void
    {
        $this->giveKey(['can_create_tickets' => true]);

        $this->createWithParent('100020');

        $this->assertSame(403, Http::$lastResponse['code']);
        $this->assertSame([], $this->createdTickets());
    }

    #[Test]
    public function createKeyWithoutSubticketPermissionGetsSameAnswerForUnknownParent(): void
    {
        $this->giveKey(['can_create_tickets' => true]);

        $this->createWithParent('999999');

        $this->assertSame(403, Http::$lastResponse['code']);
    }

    #[Test]
    public function createKeyWithSubticketPermissionSetsParent(): void
    {
        $this->giveKey(['can_create_tickets' => true, 'can_manage_subtickets' => true]);

        $this->createWithParent('100020');

        $created = $this->createdTickets();
        $this->assertCount(1, $created);
        $this->assertSame(20, $created[0]->getPid());
    }
}
