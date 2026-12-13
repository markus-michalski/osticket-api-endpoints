<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A ticket update checks every requested change before it applies any, and
 * writes the ticket row with a single save() (a reopen makes osTicket save
 * in more steps).
 *
 * The status (osTicket's own status workflow), the priority (an answer of
 * the ticket form) and the note (a thread entry) are separate osTicket
 * operations; whatever osTicket can refuse is checked before anything is
 * applied.
 */
#[CoversClass(ExtendedTicketApiController::class)]
class AtomicTicketUpdateTest extends TestCase
{
    private Ticket $ticket;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = ['test-key' => new API(['key' => 'test-key', 'can_update_tickets' => true, 'can_manage_subtickets' => true])];
        TicketStatus::$mockData = [];
        Staff::$mockData = [];
        Dept::$mockData = [];
        Topic::$mockData = [];
        SLA::$mockData = [];
        Priority::$mockData = [];
        DynamicFormEntry::$withoutPriority = [];
        $_POST = [];

        $this->ticket = new Ticket(['id' => 10, 'number' => '100010', 'dept_id' => 1]);
        Ticket::$mockData[10] = $this->ticket;
        Ticket::$mockData[20] = new Ticket(['id' => 20, 'number' => '100020', 'dept_id' => 1]);
        Dept::$mockData[1] = new Dept(['id' => 1, 'name' => 'Support']);
        Dept::$mockData[2] = new Dept(['id' => 2, 'name' => 'Sales']);
        Topic::$mockData[4] = new Topic(['id' => 4, 'name' => 'Billing']);
        SLA::$mockData[5] = new SLA(['id' => 5, 'name' => 'Fast']);
        Staff::$mockData[7] = new Staff(['id' => 7, 'name' => 'Sales agent', 'departments' => [2]]);
        TicketStatus::$mockData[3] = new TicketStatus(['id' => 3, 'name' => 'Closed', 'state' => 'closed']);
        Priority::$mockData[1] = new Priority(['id' => 1, 'name' => 'Low']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        DynamicFormEntry::$withoutPriority = [];
        DynamicFormEntry::$failSave = false;
    }

    private function update(array $data): Ticket
    {
        return (new ExtendedTicketApiController())->update('100010', $data);
    }

    private function updateExpecting(string $class, array $data): Throwable
    {
        try {
            $this->update($data);
        } catch (Throwable $e) {
            $this->assertInstanceOf($class, $e);
            return $e;
        }
        $this->fail('the update was accepted');
    }

    #[Test]
    public function theTicketRowIsSavedOnce(): void
    {
        $this->update([
            'departmentId' => 2,
            'topicId' => 4,
            'parentTicketNumber' => '100020',
            'slaId' => 5,
            'staffId' => 7,
            'dueDate' => '2099-01-31',
        ]);

        $this->assertCount(1, $this->ticket->saves, 'the ticket must be saved exactly once');
        $saved = $this->ticket->saves[0];
        sort($saved);
        $this->assertSame(['dept_id', 'duedate', 'sla_id', 'staff_id', 'ticket_pid', 'topic_id'], $saved);
        $this->assertSame(2, $this->ticket->getDeptId());
        $this->assertSame(4, $this->ticket->getTopicId());
        $this->assertSame(20, $this->ticket->getPid());
        $this->assertSame(5, $this->ticket->getSLAId());
        $this->assertSame(7, $this->ticket->getStaffId());
    }

    /**
     * osTicket's ORM writes only the fields set through the model; a value
     * written into $ht directly is never saved
     */
    #[Test]
    public function theTopicIsSetThroughTheModel(): void
    {
        $this->update(['topicId' => 4]);

        $this->assertSame([['topic_id']], $this->ticket->saves);
    }

    #[Test]
    public function anUpdateWithoutChangesDoesNotSave(): void
    {
        $this->update(['departmentId' => 1]);

        $this->assertSame([], $this->ticket->saves);
    }

    #[Test]
    public function aStatusOsTicketRefusesLeavesTheTicketUnchanged(): void
    {
        $this->ticket->refuseStatus = 'This ticket cannot be closed';

        $e = $this->updateExpecting(ValidationException::class, ['statusId' => 3, 'departmentId' => 2, 'note' => 'n']);

        $this->assertSame('This ticket cannot be closed', $e->getMessage());
        $this->assertSame([], $this->ticket->saves);
        $this->assertFalse($this->ticket->noteWasPosted ?? false, 'the note was posted');
    }

    #[Test]
    public function aStatusChangeSavesTheFieldsTogetherWithTheStatus(): void
    {
        $this->update(['statusId' => 3, 'departmentId' => 2, 'slaId' => 5]);

        $this->assertCount(1, $this->ticket->saves);
        $saved = $this->ticket->saves[0];
        sort($saved);
        $this->assertSame(['dept_id', 'sla_id'], $saved);
        $this->assertSame(3, $this->ticket->getStatusId());
    }

    /**
     * osTicket can require a help topic to close a ticket; a topic sent
     * with the closing status counts
     */
    #[Test]
    public function aTopicSentAlongCountsForClosing(): void
    {
        $this->ticket->closeable = fn(Ticket $t) => $t->getTopicId()
            ? true
            : 'This ticket is missing a Help Topic and cannot be closed';

        $this->update(['statusId' => 3, 'topicId' => 4]);

        $this->assertSame(3, $this->ticket->getStatusId());
        $this->assertSame(4, $this->ticket->getTopicId());
        $this->assertSame([['topic_id']], $this->ticket->saves);
    }

    #[Test]
    public function aTicketThatCannotBeClosedIsRejectedBeforeAnyChange(): void
    {
        $this->ticket->closeable = 'This ticket has 2 open tasks and cannot be closed';

        $e = $this->updateExpecting(ValidationException::class, ['statusId' => 3, 'departmentId' => 2]);

        $this->assertSame('This ticket has 2 open tasks and cannot be closed', $e->getMessage());
        $this->assertSame([], $this->ticket->saves);
        $this->assertSame(1, $this->ticket->getStatusId());
    }

    #[Test]
    public function aMissingPriorityFieldIsRejectedBeforeAnyChange(): void
    {
        DynamicFormEntry::$withoutPriority = [10];

        $e = $this->updateExpecting(ValidationException::class, ['priorityId' => 1, 'departmentId' => 2]);

        $this->assertSame('Ticket has no priority field', $e->getMessage());
        $this->assertSame([], $this->ticket->saves);
    }

    /**
     * Reopening a ticket makes osTicket assign an agent (and save it in a
     * step of its own); an agent named in the request wins
     */
    #[Test]
    public function anAgentNamedInTheRequestWinsOverTheOneOfAReopen(): void
    {
        TicketStatus::$mockData[1] = new TicketStatus(['id' => 1, 'name' => 'Open', 'state' => 'open']);
        $this->ticket->statusId = 3;
        $this->ticket->reopenAssigns = 99;

        $this->update(['statusId' => 1, 'departmentId' => 2, 'staffId' => 7]);

        $this->assertSame(7, $this->ticket->getStaffId());
        $this->assertSame(['staff_id'], end($this->ticket->saves));
    }

    #[Test]
    public function aReopenWithoutAgentKeepsTheOneOsTicketAssigned(): void
    {
        TicketStatus::$mockData[1] = new TicketStatus(['id' => 1, 'name' => 'Open', 'state' => 'open']);
        $this->ticket->statusId = 3;
        $this->ticket->reopenAssigns = 99;

        $this->update(['statusId' => 1]);

        $this->assertSame(99, $this->ticket->getStaffId());
        $this->assertCount(2, $this->ticket->saves, 'the assignment and the status, nothing more');
    }

    public static function wrongKinds(): array
    {
        return [
            'departmentId array' => ['departmentId', [1]],
            'topicId array' => ['topicId', [4]],
            'slaId float' => ['slaId', 2.5],
            'statusId boolean' => ['statusId', true],
            'staffId array' => ['staffId', [7]],
            'priorityId array' => ['priorityId', ['High']],
            'parentTicketNumber array' => ['parentTicketNumber', ['100020']],
            'dueDate number' => ['dueDate', 20250131],
        ];
    }

    /**
     * A value of the wrong kind is a bad request, not a server error
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongKinds')]
    public function aValueOfTheWrongKindIsRejectedBeforeAnyChange(string $name, mixed $value): void
    {
        $e = $this->updateExpecting(ValidationException::class, ['departmentId' => 2, $name => $value]);

        $this->assertStringContainsString("Invalid value for parameter '$name'", $e->getMessage());
        $this->assertSame([], $this->ticket->saves);
    }

    /**
     * osTicket refuses a note that is "empty" in PHP's sense; that is found
     * before anything is changed
     */
    #[Test]
    public function aNoteOsTicketWouldRefuseIsRejectedBeforeAnyChange(): void
    {
        $e = $this->updateExpecting(ValidationException::class, ['departmentId' => 2, 'note' => '0']);

        $this->assertSame('Note content is required', $e->getMessage());
        $this->assertSame([], $this->ticket->saves);
    }

    /**
     * After the checks only a failure can remain; the client is told so
     * (500) and not that its request was refused
     */
    #[Test]
    public function aNoteOsTicketRefusesAfterAllIsAServerFailure(): void
    {
        $this->ticket->noteRefusal = 'Note content is required';
        $_POST = ['format' => 'html'];

        $e = $this->updateExpecting(RuntimeException::class, ['departmentId' => 2, 'note' => 'Hello']);

        $this->assertSame('Failed to post note: Note content is required', $e->getMessage());
        $this->assertSame(['format' => 'html'], $_POST);
    }

    #[Test]
    public function aFailedSaveIsAServerFailure(): void
    {
        $this->ticket->failSave = true;

        $e = $this->updateExpecting(RuntimeException::class, ['departmentId' => 2]);

        $this->assertSame('Failed to save ticket 100010', $e->getMessage());
    }

    #[Test]
    public function aFailedPrioritySaveIsAServerFailure(): void
    {
        DynamicFormEntry::$failSave = true;

        $e = $this->updateExpecting(RuntimeException::class, ['priorityId' => 1]);

        $this->assertSame('Failed to save the priority of ticket 100010', $e->getMessage());
    }

    #[Test]
    public function postIsRestoredWhenTheNoteFails(): void
    {
        $_POST = ['format' => 'html', 'other' => 'x'];
        $this->ticket->noteFailure = new RuntimeException('database gone');

        $this->updateExpecting(RuntimeException::class, ['note' => 'Hello', 'noteFormat' => 'text']);

        // The Markdown plugin reads the note format from $_POST while the
        // note is posted; afterwards the request's own values are back
        $this->assertSame('text', $this->ticket->postDuringNote['format']);
        $this->assertSame('Hello', $this->ticket->postDuringNote['note']);
        $this->assertSame(['format' => 'html', 'other' => 'x'], $_POST);
    }

    #[Test]
    public function postIsRestoredAfterTheNote(): void
    {
        $_POST = ['note' => 'Hello'];

        $this->update(['note' => 'Hello']);

        $this->assertTrue($this->ticket->noteWasPosted);
        $this->assertSame(['note' => 'Hello'], $_POST);
    }
}
