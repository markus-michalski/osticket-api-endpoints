<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ApiEndpoints\Services\TicketService;

/**
 * Ticket statistics come from one aggregated query instead of loading every
 * ticket. Runs in separate processes because the table constants switch
 * other TicketService methods to SQL as well.
 */
#[CoversClass(TicketService::class)]
class TicketStatsQueryTest extends TestCase
{
    private function defineTables(): void
    {
        define('TICKET_TABLE', 'ost_ticket');
        define('TICKET_STATUS_TABLE', 'ost_ticket_status');
        define('DEPT_TABLE', 'ost_department');
        define('STAFF_TABLE', 'ost_staff');
    }

    /**
     * Aggregated rows as the database returns them (strings, like mysqli);
     * unassigned tickets have staff_id 0
     */
    private function rows(): array
    {
        return [
            ['dept_name' => 'Support', 'staff_id' => '3', 'is_closed' => '0', 'is_overdue' => '1', 'cnt' => '2'],
            ['dept_name' => 'Support', 'staff_id' => '3', 'is_closed' => '1', 'is_overdue' => '0', 'cnt' => '1'],
            ['dept_name' => 'Sales', 'staff_id' => '4', 'is_closed' => '0', 'is_overdue' => '0', 'cnt' => '4'],
            ['dept_name' => 'Sales', 'staff_id' => '0', 'is_closed' => '1', 'is_overdue' => '0', 'cnt' => '3'],
            ['dept_name' => null, 'staff_id' => '0', 'is_closed' => '0', 'is_overdue' => '0', 'cnt' => '5'],
        ];
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function usesOneAggregatedQueryInsteadOfTicketObjects(): void
    {
        $this->defineTables();
        $rows = $this->rows();
        TestDb::reset();
        TestDb::$handler = fn(string $sql) => str_contains($sql, 'GROUP BY') ? $rows : [];

        // Any ticket object access would show up here
        Ticket::$mockData = [];
        for ($i = 1; $i <= 50; $i++) {
            Ticket::$mockData[$i] = new Ticket(['id' => $i, 'number' => (string)(900000 + $i)]);
        }

        $stats = TicketService::getInstance()->getTicketStats();

        $this->assertCount(1, TestDb::$queries);
        $this->assertStringContainsString('GROUP BY', TestDb::$queries[0]);
        $this->assertSame(15, $stats['total'], 'total must come from the query, not from the 50 ticket objects');
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function mapsAggregatedRowsToTheResponse(): void
    {
        $this->defineTables();
        $rows = $this->rows();
        TestDb::reset();
        TestDb::$handler = fn(string $sql) => $rows;
        Staff::$mockData = [
            3 => new Staff(['id' => 3, 'name' => 'Zoe Agent']),
            4 => new Staff(['id' => 4, 'name' => 'Adam Agent']),
        ];

        $stats = TicketService::getInstance()->getTicketStats();

        $this->assertSame([
            'total' => 15,
            'open' => 11,
            'closed' => 4,
            'overdue' => 2,
            'by_department' => [
                'Sales' => ['total' => 7, 'open' => 4, 'closed' => 3, 'overdue' => 0],
                'Support' => ['total' => 3, 'open' => 2, 'closed' => 1, 'overdue' => 2],
            ],
            'by_staff' => [
                [
                    'staff_id' => 4,
                    'staff_name' => 'Adam Agent',
                    'total' => 4,
                    'departments' => ['Sales' => ['open' => 4, 'closed' => 0, 'overdue' => 0]],
                ],
                [
                    'staff_id' => 3,
                    'staff_name' => 'Zoe Agent',
                    'total' => 3,
                    'departments' => ['Support' => ['open' => 2, 'closed' => 1, 'overdue' => 2]],
                ],
            ],
        ], $stats);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function agentNamesComeFromStaffObjects(): void
    {
        $this->defineTables();
        $rows = $this->rows();
        $rows[] = ['dept_name' => 'Sales', 'staff_id' => '8', 'is_closed' => '0', 'is_overdue' => '0', 'cnt' => '1'];
        TestDb::reset();
        TestDb::$handler = fn(string $sql) => $rows;
        // Names as osTicket formats them; agent 8 no longer exists
        Staff::$mockData = [
            3 => new Staff(['id' => 3, 'name' => 'Agent, Zoe']),
            4 => new Staff(['id' => 4, 'name' => 'Agent, Adam']),
        ];
        Staff::$lookups = [];

        $stats = TicketService::getInstance()->getTicketStats();

        $this->assertStringNotContainsString('firstname', TestDb::$queries[0]);
        $this->assertSame(['Agent, Adam', 'Agent, Zoe'], array_column($stats['by_staff'], 'staff_name'));
        $this->assertSame([3, 4, 8], array_map('intval', Staff::$lookups), 'one lookup per agent');
        $this->assertSame(16, $stats['total']);
    }
}
