<?php

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use PHPUnit\Framework\TestCase;

/**
 * RED Phase: ParentTicket Parameter Tests (Subtickets)
 */
class ParentTicketParameterTest extends TestCase
{
    protected function setUp(): void
    {
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
    }

    public function testAcceptsValidParentTicketNumber(): void
    {
        // Parent ticket (not a child) - looked up by its NUMBER
        $parent = new Ticket([
            'id' => 100,
            'number' => 'TICKET-100',
            'dept_id' => 2,
            'is_child' => false
        ]);
        Ticket::$mockData[100] = $parent;
        Ticket::$mockDataByNumber['TICKET-100'] = $parent;

        $controller = $this->createController();
        // Pass the ticket NUMBER; the internal ID is returned
        $result = $controller->validateParentTicketId('TICKET-100');

        $this->assertEquals(100, $result);
    }

    public function testRejectsNonExistentParentTicket(): void
    {
        $controller = $this->createController();

        $this->expectException(Exception::class);
        $this->expectExceptionCode(404);

        $controller->validateParentTicketId('999');
    }

    public function testRejectsParentThatIsChild(): void
    {
        // Child ticket (already has parent) - looked up by its NUMBER
        $child = new Ticket([
            'id' => 200,
            'number' => 'TICKET-200',
            'is_child' => true
        ]);
        Ticket::$mockData[200] = $child;
        Ticket::$mockDataByNumber['TICKET-200'] = $child;

        $controller = $this->createController();

        $this->expectException(Exception::class);
        $this->expectExceptionCode(400);

        $controller->validateParentTicketId('TICKET-200');
    }

    /**
     * Regression test for #19: an unknown parent ticket number must NOT fall
     * back to an internal ticket ID. Passing "123" must not resolve to the
     * unrelated ticket whose internal ID happens to equal 123.
     */
    public function testUnknownNumberDoesNotFallBackToInternalId(): void
    {
        // A ticket whose INTERNAL ID is 123, reachable only by its number
        $ticket = new Ticket([
            'id' => 123,
            'number' => 'TICKET-123',
            'is_child' => false
        ]);
        Ticket::$mockData[123] = $ticket;
        Ticket::$mockDataByNumber['TICKET-123'] = $ticket;

        $controller = $this->createController();

        $this->expectException(Exception::class);
        $this->expectExceptionCode(404);

        // The NUMBER "123" does not exist; it must not resolve to internal ID 123
        $controller->validateParentTicketId('123');
    }

    private function createController()
    {
        require_once __DIR__ . '/../../lib/Controllers/ExtendedTicketApiController.php';
        return new ExtendedTicketApiController();
    }
}
