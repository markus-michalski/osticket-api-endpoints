<?php

/**
 * Ticket Service
 *
 * Centralizes ticket CRUD operations and business logic.
 * Extracted from ExtendedTicketApiController to follow Single Responsibility Principle.
 *
 * Handles:
 * - Get single ticket with full details
 * - Delete ticket
 * - Get ticket statistics
 * - Search tickets with filters
 */

declare(strict_types=1);

namespace ApiEndpoints\Services;

require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Exceptions\NotFoundException;
use RuntimeException;
use Staff;
use Ticket;
use TicketStatus;

class TicketService
{
    /**
     * Get ticket by number with full details including thread/messages
     *
     * @param string|int $ticketIdentifier Ticket number (e.g. ABC-123-456)
     * @return array Ticket data with all messages
     * @throws NotFoundException if ticket not found (404)
     */
    public function getTicket(string|int $ticketIdentifier): array
    {
        // Load ticket by number only (user provides the ticket NUMBER like "781258").
        // No fallback to internal ticket ID: a mistyped or already deleted number
        // must not silently resolve to the unrelated ticket whose internal ID
        // happens to equal that value (see issue #19).
        $ticket = Ticket::lookupByNumber((string)$ticketIdentifier);

        if (!$ticket) {
            throw new NotFoundException('Ticket not found');
        }

        return $this->buildTicketResponse($ticket);
    }

    /**
     * Build full ticket response array
     */
    private function buildTicketResponse(Ticket $ticket): array
    {
        $response = [
            'id' => $ticket->getId(),
            'number' => $ticket->getNumber(),
            'subject' => $ticket->getSubject(),
            'statusId' => $ticket->getStatusId(),
            'status' => (string)$ticket->getStatus(),
            'priorityId' => $ticket->getPriorityId(),
            'priority' => (string)$ticket->getPriority(),
            'departmentId' => $ticket->getDeptId(),
            'department' => $ticket->getDept()?->getName(),
            'topicId' => $ticket->getTopicId(),
            'topic' => $ticket->getTopic()?->getName(),
            'userId' => $ticket->getUserId(),
            'user' => [
                'name' => $ticket->getName(),
                'email' => $ticket->getEmail()
            ],
            'staffId' => $ticket->getStaffId(),
            'staff' => $ticket->getStaff()?->getName(),
            'teamId' => $ticket->getTeamId(),
            'team' => $ticket->getTeam()?->getName(),
            'slaId' => $ticket->getSLAId(),
            'sla' => $ticket->getSLA()?->getName(),
            'created' => $ticket->getCreateDate(),
            'updated' => $ticket->getUpdateDate(),
            'duedate' => $ticket->getDueDate(),
            'closed' => $ticket->isClosed() ? $ticket->getCloseDate() : null,
            'isOverdue' => $ticket->isOverdue(),
            'isAnswered' => $ticket->isAnswered(),
            'source' => $ticket->getSource(),
            'ip' => $ticket->getIP(),
            'children' => $this->getChildTicketIds($ticket),
            'thread' => $this->getThreadEntries($ticket)
        ];

        return $response;
    }

    /**
     * Get child ticket IDs for a parent ticket
     */
    private function getChildTicketIds(Ticket $ticket): array
    {
        $children = [];
        $ticketId = $ticket->getId();

        // Only query database if we're in production environment
        if (defined('TICKET_TABLE')) {
            $sql = sprintf(
                "SELECT ticket_id FROM %s WHERE ticket_pid = %d",
                TICKET_TABLE,
                (int)$ticketId
            );
            $result = db_query($sql);
            if ($result) {
                while ($row = db_fetch_array($result)) {
                    $children[] = (int)$row['ticket_id'];
                }
            }
        } else {
            // In test environment, get children from ticket object if method exists
            if (method_exists($ticket, 'getChildren')) {
                foreach ($ticket->getChildren() as $childId) {
                    $children[] = (int)$childId;
                }
            }
        }

        return $children;
    }

    /**
     * Get thread entries for a ticket
     */
    private function getThreadEntries(Ticket $ticket): array
    {
        $entries = [];
        $thread = $ticket->getThread();

        if (!$thread) {
            return $entries;
        }

        foreach ($thread->getEntries() as $entry) {
            $threadEntry = [
                'id' => $entry->getId(),
                'type' => $entry->getType(),
                'poster' => $entry->getPoster(),
                'timestamp' => $entry->getCreateDate(),
                'body' => $entry->getBody()
            ];

            // Add staff info if it's an internal note or response
            if ($entry->getStaffId()) {
                $threadEntry['staffId'] = $entry->getStaffId();
                $threadEntry['staff'] = $entry->getStaff()?->getName();
            }

            // Add user info if it's a user message
            if ($entry->getUserId()) {
                $threadEntry['userId'] = $entry->getUserId();
            }

            // Add attachment metadata if thread entry has attachments
            if (method_exists($entry, 'getAttachments')) {
                $attachments = $entry->getAttachments();
                if ($attachments) {
                    $attachmentMeta = [];
                    // ThreadEntry->attachments is an ORM InstrumentedList,
                    // not GenericAttachments — iterate directly and filter
                    foreach ($attachments as $attachment) {
                        $file = $attachment->getFile();
                        if ($file) {
                            $attachmentMeta[] = [
                                'id' => (int)$attachment->getId(),
                                'file_id' => (int)$file->getId(),
                                'filename' => $file->getName(),
                                'size' => (int)$file->getSize(),
                                'mime_type' => $file->getMimeType(),
                                // Attachment model has no isInline() — use ORM property
                                'inline' => (bool)$attachment->inline,
                            ];
                        }
                    }
                    if (!empty($attachmentMeta)) {
                        $threadEntry['attachments'] = $attachmentMeta;
                        $threadEntry['attachment_count'] = count($attachmentMeta);
                    }
                }
            }

            $entries[] = $threadEntry;
        }

        return $entries;
    }

    /**
     * Delete a ticket and all associated data
     *
     * @param string|int $ticketIdentifier Ticket number
     * @return string Deleted ticket number
     * @throws NotFoundException if ticket not found
     */
    public function deleteTicket(string|int $ticketIdentifier): string
    {
        // Lookup ticket by number only (user provides the ticket NUMBER).
        // No fallback to internal ticket ID: a mistyped or already deleted number
        // must not silently delete the unrelated ticket whose internal ID happens
        // to equal that value (see issue #19).
        $ticket = Ticket::lookupByNumber((string)$ticketIdentifier);

        if (!$ticket) {
            throw new NotFoundException('Ticket not found');
        }

        // Store ticket data BEFORE deletion (object will be destroyed)
        $ticketNumberToReturn = $ticket->getNumber();

        // Delete ticket using osTicket's delete() method
        $ticket->delete();

        return $ticketNumberToReturn;
    }

    /**
     * Get comprehensive ticket statistics
     *
     * @return array Statistics data structure
     */
    public function getTicketStats(): array
    {
        return $this->buildStatsFromRows($this->fetchStatsRows());
    }

    /**
     * Fetch ticket counts grouped by department, agent, closed and overdue
     *
     * Each row: dept_name, staff_id (0 = unassigned), is_closed, is_overdue, cnt.
     * osTicket always defines the table constants; without them (test
     * environment) the rows are derived from the ticket objects instead.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchStatsRows(): array
    {
        if (!defined('TICKET_TABLE') || !defined('TICKET_STATUS_TABLE') || !defined('DEPT_TABLE')) {
            return $this->statsRowsFromTicketObjects();
        }

        $sql = sprintf(
            "SELECT d.name AS dept_name, t.staff_id AS staff_id,"
            . " CASE WHEN st.state = 'closed' THEN 1 ELSE 0 END AS is_closed,"
            . " t.isoverdue AS is_overdue, COUNT(*) AS cnt"
            . " FROM %s t"
            . " LEFT JOIN %s st ON st.id = t.status_id"
            . " LEFT JOIN %s d ON d.id = t.dept_id"
            . " GROUP BY d.id, d.name, t.staff_id, is_closed, t.isoverdue",
            TICKET_TABLE,
            TICKET_STATUS_TABLE,
            DEPT_TABLE
        );

        $rows = [];
        $result = db_query($sql);
        if (!$result) {
            throw new RuntimeException('Failed to read ticket statistics');
        }
        while ($row = db_fetch_array($result)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Build one stats row per ticket from the ORM objects
     *
     * @return array<int, array<string, mixed>>
     */
    private function statsRowsFromTicketObjects(): array
    {
        $rows = [];
        foreach (Ticket::objects() as $ticket) {
            $dept = $ticket->getDept();

            $rows[] = [
                'dept_name' => $dept ? $dept->getName() : null,
                'staff_id' => (int)$ticket->getStaffId(),
                'is_closed' => $ticket->isClosed() ? 1 : 0,
                'is_overdue' => $ticket->isOverdue() ? 1 : 0,
                'cnt' => 1,
            ];
        }

        return $rows;
    }

    /**
     * Aggregate grouped rows into the statistics response
     *
     * @param array<int, array<string, mixed>> $rows Rows from fetchStatsRows()
     * @return array Statistics data structure
     */
    private function buildStatsFromRows(array $rows): array
    {
        $stats = [
            'total' => 0,
            'open' => 0,
            'closed' => 0,
            'overdue' => 0,
            'by_department' => [],
            'by_staff' => []
        ];
        $deptStats = [];
        $staffStats = [];
        $staffNames = [];

        foreach ($rows as $row) {
            $count = (int)$row['cnt'];
            $state = (int)$row['is_closed'] ? 'closed' : 'open';
            $overdue = (int)$row['is_overdue'] ? $count : 0;
            $deptName = $row['dept_name'] !== null ? (string)$row['dept_name'] : null;

            $stats['total'] += $count;
            $stats[$state] += $count;
            $stats['overdue'] += $overdue;

            if ($deptName !== null) {
                $deptStats[$deptName] ??= ['total' => 0, 'open' => 0, 'closed' => 0, 'overdue' => 0];
                $deptStats[$deptName]['total'] += $count;
                $deptStats[$deptName][$state] += $count;
                $deptStats[$deptName]['overdue'] += $overdue;
            }

            $staffId = (int)$row['staff_id'];
            if ($staffId > 0 && !array_key_exists($staffId, $staffNames)) {
                // Formatted like everywhere else in osTicket; null if the agent was deleted
                $staff = Staff::lookup($staffId);
                $staffNames[$staffId] = $staff ? (string)$staff->getName() : null;
            }

            if ($staffId > 0 && $staffNames[$staffId] !== null) {
                $staffStats[$staffId] ??= [
                    'staff_id' => $staffId,
                    'staff_name' => $staffNames[$staffId],
                    'total' => 0,
                    'departments' => []
                ];
                $staffStats[$staffId]['total'] += $count;

                if ($deptName !== null) {
                    $staffStats[$staffId]['departments'][$deptName] ??= ['open' => 0, 'closed' => 0, 'overdue' => 0];
                    $staffStats[$staffId]['departments'][$deptName][$state] += $count;
                    $staffStats[$staffId]['departments'][$deptName]['overdue'] += $overdue;
                }
            }
        }

        // Sort departments alphabetically
        ksort($deptStats);
        $stats['by_department'] = $deptStats;

        // Sort staff by name and convert to indexed array
        usort($staffStats, fn($a, $b) => strcmp($a['staff_name'], $b['staff_name']));
        $stats['by_staff'] = array_values($staffStats);

        return $stats;
    }

    /**
     * Search tickets with filters, pagination and sorting
     *
     * @param array $params Search parameters
     * @return array Array of tickets (without thread entries for performance)
     */
    public function searchTickets(array $params): array
    {
        $query = isset($params['query']) ? trim($params['query']) : null;

        // Status filter
        $statusFilter = $this->resolveStatusFilter($params['status'] ?? null);

        // Department filter
        $deptFilter = $this->resolveDepartmentFilter($params['department'] ?? null);

        //Email filter
        $emailFilter = isset($params['email']) ? trim($params['email']) : null;

        // Pagination
        $limit = $this->resolvePaginationLimit($params['limit'] ?? null);
        $offset = max(0, (int)($params['offset'] ?? 0));

        // Sorting
        $sort = $this->resolveSortField($params['sort'] ?? null);

        // Build database query
        $tickets = Ticket::objects();

        // Filter by query (search in subject)
        if ($query !== null && $query !== '') {
            $tickets = $tickets->filter(['cdata__subject__contains' => $query]);
        }

        // Filter by email (associated user email)
        if ($emailFilter !== null && $emailFilter !== '') {
            $tickets = $tickets->filter(['user__emails__address' => $emailFilter]);
        }

        // Filter by status
        if ($statusFilter !== null) {
            $tickets = $tickets->filter(['status_id' => $statusFilter]);
        }

        // Filter by department
        if ($deptFilter !== null) {
            $tickets = $tickets->filter(['dept_id' => $deptFilter]);
        }

        // Apply sorting
        $tickets = match ($sort) {
            'updated' => $tickets->order_by('-updated'),
            'number' => $tickets->order_by('number'),
            default => $tickets->order_by('-created'),
        };

        // Apply pagination
        $tickets = $tickets->limit($limit)->offset($offset);

        // Build response array
        return array_map(
            fn($ticket) => $this->buildSearchResultItem($ticket),
            iterator_to_array($tickets)
        );
    }

    /**
     * Resolve status filter from parameter
     */
    private function resolveStatusFilter(mixed $status): ?int
    {
        if ($status === null) {
            return null;
        }

        $statusParam = is_string($status) ? trim($status) : $status;

        if (is_numeric($statusParam)) {
            return (int)$statusParam;
        }

        // String: lookup status by name
        if (defined('TICKET_STATUS_TABLE')) {
            $sql = sprintf(
                "SELECT id FROM %s WHERE LOWER(name) = '%s'",
                TICKET_STATUS_TABLE,
                db_real_escape(strtolower((string)$statusParam))
            );
            $result = db_query($sql);
            if ($result && ($row = db_fetch_array($result))) {
                return (int)$row['id'];
            }
        }

        return null;
    }

    /**
     * Resolve department filter from parameter
     */
    private function resolveDepartmentFilter(mixed $department): ?int
    {
        if ($department === null) {
            return null;
        }

        $deptParam = is_string($department) ? trim($department) : $department;

        if (is_numeric($deptParam)) {
            return (int)$deptParam;
        }

        if (!is_string($deptParam)) {
            return null;
        }

        // Path format: "Development / osTicket"
        if (strpos($deptParam, '/') !== false) {
            return $this->resolveDepartmentPath($deptParam);
        }

        // Simple name lookup
        return $this->resolveDepartmentByName($deptParam);
    }

    /**
     * Resolve department from path format
     */
    private function resolveDepartmentPath(string $path): ?int
    {
        if (!defined('DEPT_TABLE')) {
            return null;
        }

        $parts = array_map('trim', explode('/', $path));
        $currentDeptId = null;

        foreach ($parts as $index => $partName) {
            if ($index === 0) {
                $sql = sprintf(
                    "SELECT id FROM %s WHERE LOWER(name) = '%s' AND pid IS NULL",
                    DEPT_TABLE,
                    db_real_escape(strtolower($partName))
                );
            } else {
                $sql = sprintf(
                    "SELECT id FROM %s WHERE LOWER(name) = '%s' AND pid = %d",
                    DEPT_TABLE,
                    db_real_escape(strtolower($partName)),
                    $currentDeptId
                );
            }

            $result = db_query($sql);
            if ($result && ($row = db_fetch_array($result))) {
                $currentDeptId = (int)$row['id'];
            } else {
                return null;
            }
        }

        return $currentDeptId;
    }

    /**
     * Resolve department by name
     */
    private function resolveDepartmentByName(string $name): ?int
    {
        if (!defined('DEPT_TABLE')) {
            return null;
        }

        $sql = sprintf(
            "SELECT id FROM %s WHERE LOWER(name) = '%s' LIMIT 1",
            DEPT_TABLE,
            db_real_escape(strtolower($name))
        );
        $result = db_query($sql);

        if ($result && ($row = db_fetch_array($result))) {
            return (int)$row['id'];
        }

        return null;
    }

    /**
     * Resolve pagination limit
     *
     * Invalid values (null, negative, zero) default to 20
     * Values above 100 are capped at 100
     */
    private function resolvePaginationLimit(mixed $limit): int
    {
        if ($limit === null) {
            return 20;
        }

        $value = (int)$limit;

        // Negative or zero defaults to 20
        if ($value < 1) {
            return 20;
        }

        // Cap at 100
        return min($value, 100);
    }

    /**
     * Resolve sort field
     */
    private function resolveSortField(?string $sort): string
    {
        $allowedSorts = ['created', 'updated', 'number'];
        $sortValue = strtolower(trim($sort ?? 'created'));
        return in_array($sortValue, $allowedSorts, true) ? $sortValue : 'created';
    }

    /**
     * Build search result item
     */
    private function buildSearchResultItem(Ticket $ticket): array
    {
        return [
            'id' => $ticket->getId(),
            'number' => $ticket->getNumber(),
            'subject' => $ticket->getSubject(),
            'statusId' => $ticket->getStatusId(),
            'status' => (string)$ticket->getStatus(),
            'priorityId' => $ticket->getPriorityId(),
            'priority' => (string)$ticket->getPriority(),
            'departmentId' => $ticket->getDeptId(),
            'department' => $ticket->getDept()?->getName(),
            'topicId' => $ticket->getTopicId(),
            'topic' => $ticket->getTopic()?->getName(),
            'created' => $ticket->getCreateDate(),
            'updated' => $ticket->getUpdateDate(),
            'dueDate' => $ticket->getDueDate(),
            'staffId' => $ticket->getStaffId(),
            'staff' => $ticket->getStaff()?->getName(),
            'teamId' => $ticket->getTeamId(),
            'team' => $ticket->getTeam()?->getName(),
            'slaId' => $ticket->getSLAId(),
            'sla' => $ticket->getSLA()?->getName(),
            'isOverdue' => $ticket->isOverdue(),
            'isAnswered' => $ticket->isAnswered()
        ];
    }

    /**
     * Get all ticket statuses
     *
     * @return array Array of status objects
     */
    public function getTicketStatuses(): array
    {
        $statuses = TicketStatus::objects()
            ->order_by('sort')
            ->all();

        $results = [];
        foreach ($statuses as $status) {
            $results[] = [
                'id' => $status->getId(),
                'name' => $status->getName(),
                'state' => $status->getState()
            ];
        }

        return $results;
    }

    // =========================================================================
    // Singleton Pattern
    // =========================================================================

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
