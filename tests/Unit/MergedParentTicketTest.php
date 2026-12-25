<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\ValidationException;
use ApiEndpoints\Services\TicketValidatorService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * parentTicketNumber on create and update: a merged ticket keeps its parent
 * and gets no subtickets (422), with or without Subticket Manager
 */
#[CoversClass(ExtendedTicketApiController::class)]
#[CoversClass(TicketValidatorService::class)]
#[CoversClass(ApiEndpointsPlugin::class)]
class MergedParentTicketTest extends TestCase
{
    private const REFUSED = 'Merged tickets cannot be linked';

    private string $previousErrorLog;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        $this->reset();
        API::$mockData = ['test-key' => new API(['key' => 'test-key', 'permissions' => [
            'can_create_tickets' => true,
            'can_update_tickets' => true,
            'can_manage_subtickets' => true,
        ]])];
        Dept::$mockData = [
            1 => new Dept(['id' => 1, 'name' => 'Support']),
            2 => new Dept(['id' => 2, 'name' => 'Sales']),
        ];
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');

        // 100 is a normal ticket; 300 was merged into 200
        $this->ticket(100);
        $this->ticket(200, null, 'combine', true);
        $this->ticket(300, 200, 'combine');
    }

    protected function tearDown(): void
    {
        $this->reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    private function reset(): void
    {
        API::$mockData = [];
        Dept::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        SubticketPlugin::$mockEnabled = true;
        TicketApiController::$lastResponse = null;
        TicketApiController::resetCalls();
        Http::reset();
        $_POST = [];
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function refusedUpdates(): iterable
    {
        yield from self::withAndWithoutPlugin([
            'merged child to another parent' => ['T300', 'T100'],
            'merged parent to another ticket' => ['T200', 'T100'],
            'ticket below a merged parent' => ['T100', 'T200'],
            'ticket below a merged child' => ['T100', 'T300'],
            // osTicket's setPid() would clear the parent
            'merged child below itself' => ['T300', 'T300'],
        ]);
    }

    /**
     * Every case with Subticket Manager active (2.1.1, which itself links
     * merged tickets) and without it: the refusal does not depend on it
     *
     * @param array<string, list<string>> $cases
     * @return iterable<string, list<string|bool>>
     */
    private static function withAndWithoutPlugin(array $cases): iterable
    {
        foreach ($cases as $name => $case) {
            yield "{$name}, without Subticket Manager" => [...$case, false];
            yield "{$name}, with Subticket Manager" => [...$case, true];
        }
    }

    #[Test]
    #[DataProvider('refusedUpdates')]
    public function anUpdateThatLinksAMergedTicketChangesNothing(
        string $number,
        string $parentNumber,
        bool $pluginActive
    ): void {
        SubticketPlugin::$mockEnabled = $pluginActive;
        $ticket = Ticket::lookupByNumber($number);
        $pid = $ticket->getPid();

        try {
            $this->update($number, ['parentTicketNumber' => $parentNumber, 'departmentId' => 2, 'note' => 'n']);
            $this->fail('the update was accepted');
        } catch (ConflictException $e) {
            $this->assertSame([self::REFUSED, 422], [$e->getMessage(), $e->getCode()]);
        }

        $this->assertSame([], $ticket->saves);
        $this->assertSame([], $ticket->dirty);
        $this->assertSame([$pid, 1], [$ticket->getPid(), $ticket->getDeptId()]);
        $this->assertFalse($ticket->noteWasPosted ?? false, 'the note was posted');
    }

    #[Test]
    public function aMergedChildCanBeUpdatedWithTheParentItHas(): void
    {
        $this->update('T300', ['parentTicketNumber' => 'T200', 'departmentId' => 2]);

        $ticket = Ticket::lookupByNumber('T300');
        $this->assertSame([['dept_id']], $ticket->saves);
        $this->assertSame([200, 2], [$ticket->getPid(), $ticket->getDeptId()]);
    }

    /**
     * Below a parent that has become a subticket itself: a new link is
     * refused, the one the ticket has is not
     */
    #[Test]
    public function theParentATicketHasIsAcceptedAlsoIfItIsASubticket(): void
    {
        $this->ticket(400, 100);
        $this->ticket(500, 400);
        $this->ticket(600);

        $this->update('T500', ['parentTicketNumber' => 'T400', 'departmentId' => 2]);
        $this->assertSame([['dept_id']], Ticket::lookup(500)->saves);

        $this->expectException(ValidationException::class);
        $this->update('T600', ['parentTicketNumber' => 'T400']);
    }

    /**
     * osTicket stores a mere link of two tickets like a subticket
     */
    #[Test]
    public function ticketsThatAreOnlyLinkedCanBeMoved(): void
    {
        $this->ticket(400, null, 'visual', true);
        $this->ticket(500, 400);
        $this->ticket(600);

        // Another ticket below the linked parent, a linked child and the linked parent
        foreach (['T600' => 'T400', 'T500' => 'T100', 'T400' => 'T100'] as $number => $parentNumber) {
            $this->update($number, ['parentTicketNumber' => $parentNumber]);
            $this->assertSame(
                Ticket::lookupByNumber($parentNumber)->getId(),
                Ticket::lookupByNumber($number)->getPid()
            );
        }
    }

    #[Test]
    #[DataProvider('refusedCreates')]
    public function noTicketIsCreatedBelowAMergedTicket(
        string $parentNumber,
        string $format,
        string $contentType,
        bool $pluginActive
    ): void {
        SubticketPlugin::$mockEnabled = $pluginActive;
        $before = count(Ticket::$mockData);

        $response = $this->create($parentNumber, $format);

        $this->assertSame([422, $contentType], [$response['code'], $response['contentType']]);
        $this->assertStringContainsString(self::REFUSED, $response['content']);
        $this->assertCount($before, Ticket::$mockData);
        $this->assertNull(TicketApiController::$lastResponse);
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function refusedCreates(): iterable
    {
        yield from self::withAndWithoutPlugin([
            'merged parent, JSON' => ['T200', 'json', 'application/json'],
            'merged parent, XML' => ['T200', 'xml', 'application/xml'],
            'merged child, JSON' => ['T300', 'json', 'application/json'],
        ]);
    }

    #[Test]
    public function createStillAnswersAnUnknownParentWith400(): void
    {
        $this->assertSame(400, $this->create('T999', 'json')['code']);
    }

    private function update(string $number, array $data): void
    {
        (new ExtendedTicketApiController())->update($number, $data);
    }

    /**
     * Run the create route; the Http mock throws where osTicket would exit
     */
    private function create(string $parentNumber, string $format): array
    {
        $_POST = [
            'subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm',
            'parentTicketNumber' => $parentNumber,
        ];
        Http::$throwOnResponse = true;
        try {
            (new ApiEndpointsPlugin())->handleTicketCreation($format);
        } catch (RuntimeException $e) {
            return Http::$lastResponse;
        }
        $this->fail('the ticket was created');
    }

    private function ticket(int $id, ?int $pid = null, string $mergeType = 'visual', bool $mergeParent = false): void
    {
        $ticket = new Ticket(['id' => $id, 'number' => "T{$id}", 'pid' => $pid, 'is_child' => $pid !== null]);
        $ticket->mergeType = $mergeType;
        $ticket->mergeParent = $mergeParent;
        Ticket::$mockData[$id] = $ticket;
    }
}
