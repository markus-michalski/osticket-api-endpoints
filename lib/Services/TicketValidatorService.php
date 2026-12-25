<?php

/**
 * Ticket Validator Service
 *
 * Centralizes all validation logic for ticket-related entities.
 * Extracted from ExtendedTicketApiController to follow Single Responsibility Principle.
 *
 * Handles validation for:
 * - Format (markdown, html, text)
 * - Department ID/name
 * - Topic ID/name
 * - Status ID/name
 * - Priority ID/name
 * - SLA ID/name
 * - Staff ID/username
 * - Parent ticket (for subtickets)
 */

declare(strict_types=1);

namespace ApiEndpoints\Services;

require_once __DIR__ . '/../Enums/MessageFormat.php';
require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Enums\MessageFormat;
use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\ValidationException;
use DateTime;
use Dept;
use Exception;
use Priority;
use SLA;
use Staff;
use Ticket;
use TicketStatus;
use Topic;

class TicketValidatorService
{
    /** Status states that may be set via the API */
    private const SETTABLE_STATUS_STATES = ['open', 'closed'];

    /**
     * Validate format parameter
     *
     * @param string|null $format Format to validate
     * @return string Validated and normalized format
     * @throws ValidationException If format is invalid (400)
     */
    public function validateFormat(?string $format): string
    {
        $formatEnum = MessageFormat::tryFromString($format);

        if ($formatEnum === null) {
            if ($format === null || trim($format) === '') {
                throw new ValidationException('Format cannot be empty');
            }
            throw new ValidationException('Invalid format. Allowed: ' . MessageFormat::allowedList());
        }

        return $formatEnum->value;
    }

    /**
     * Validate department ID or name
     *
     * Accepts both ID (int) and name (string).
     * If name is provided, looks up ID by name (case-insensitive).
     *
     * @param int|string $deptId Department ID or name
     * @return int Validated department ID
     * @throws ApiException If department not found (404) or inactive (400)
     */
    public function validateDepartmentId(int|string $deptId): int
    {
        // If string provided, try to lookup by name first
        if (is_string($deptId) && !is_numeric($deptId)) {
            $deptId = $this->resolveDepartmentByName($deptId);
        }

        // Now lookup by ID
        $dept = Dept::lookup($deptId);

        if (!$dept) {
            throw new NotFoundException('Department not found');
        }

        if (!$dept->isActive()) {
            throw new ValidationException('Department is not active');
        }

        return (int)$deptId;
    }

    /**
     * Resolve department ID from name
     *
     * @param string $name Department name
     * @return int Resolved department ID
     * @throws NotFoundException If department not found (404)
     */
    private function resolveDepartmentByName(string $name): int
    {
        // Search all active departments by name (case-insensitive)
        // Note: Dept::getIdByName() filters by pid=null, which excludes
        // sub-departments, so we do our own lookup instead.
        foreach (Dept::objects() as $dept) {
            if (strcasecmp(trim($dept->getName()), trim($name)) === 0) {
                return (int)$dept->getId();
            }
        }

        throw new NotFoundException("Department '{$name}' not found");
    }

    /**
     * Validate topic (Help Topic) ID or name
     *
     * @param int|string $topicId Topic ID or name
     * @return int Validated topic ID
     * @throws ApiException If topic not found (404) or inactive (400)
     */
    public function validateTopicId(int|string $topicId): int
    {
        // If string provided, try to lookup by name first
        if (is_string($topicId) && !is_numeric($topicId)) {
            $topicId = $this->resolveTopicByName($topicId);
        }

        // Now lookup by ID
        $topic = Topic::lookup($topicId);

        if (!$topic) {
            throw new NotFoundException('Help Topic not found');
        }

        if (!$topic->isActive()) {
            throw new ValidationException('Help Topic is not active');
        }

        return (int)$topicId;
    }

    /**
     * Resolve topic ID from name
     *
     * @param string $name Topic name
     * @return int Resolved topic ID
     * @throws NotFoundException If topic not found (404)
     */
    private function resolveTopicByName(string $name): int
    {
        // Try exact match first
        $resolvedId = Topic::getIdByName($name);

        // If no exact match, try case-insensitive search
        if (!$resolvedId) {
            foreach (Topic::objects()->filter(['isactive' => 1]) as $topic) {
                if (strcasecmp($topic->getName(), $name) === 0) {
                    return (int)$topic->getId();
                }
            }
        }

        if ($resolvedId) {
            return (int)$resolvedId;
        }

        throw new NotFoundException("Help Topic '{$name}' not found");
    }

    /**
     * Validate status ID or name
     *
     * @param int|string $statusId Status ID or name
     * @return int Validated status ID
     * @throws NotFoundException If status not found (404)
     */
    public function validateStatusId(int|string $statusId): int
    {
        // If string provided, try to lookup by name first
        if (is_string($statusId) && !is_numeric($statusId)) {
            $statusId = $this->resolveStatusByName($statusId);
        }

        // Now lookup by ID
        $status = TicketStatus::lookup($statusId);

        if (!$status) {
            throw new NotFoundException('Status not found');
        }

        // Only open and closed statuses can be set via the API; archived and
        // deleted states are left to agents in the staff panel
        $state = method_exists($status, 'getState') ? $status->getState() : null;
        if (!in_array($state, self::SETTABLE_STATUS_STATES, true)) {
            throw new ValidationException('Status cannot be set via the API');
        }

        return (int)$statusId;
    }

    /**
     * Resolve status ID from name
     *
     * @param string $name Status name
     * @return int Resolved status ID
     * @throws NotFoundException If status not found (404)
     */
    private function resolveStatusByName(string $name): int
    {
        foreach (TicketStatus::objects() as $status) {
            if (strcasecmp($status->getName(), $name) === 0) {
                return (int)$status->getId();
            }
        }

        throw new NotFoundException("Status '{$name}' not found");
    }

    /**
     * Validate priority ID or name
     *
     * @param int|string $priorityId Priority ID or name (e.g. "High")
     * @return int Validated priority ID
     * @throws NotFoundException If priority not found (404)
     */
    public function validatePriorityId(int|string $priorityId): int
    {
        if (is_string($priorityId) && !is_numeric($priorityId)) {
            $priorityId = $this->resolvePriorityByName($priorityId);
        }

        $priority = Priority::lookup((int)$priorityId);

        if (!$priority) {
            throw new NotFoundException('Priority not found');
        }

        return (int)$priorityId;
    }

    /**
     * Resolve priority ID from name
     *
     * Matches the description shown in the staff panel ("High") and the
     * internal tag ("high"), both case-insensitive.
     *
     * @param string $name Priority name
     * @return int Resolved priority ID
     * @throws NotFoundException If priority not found (404)
     */
    private function resolvePriorityByName(string $name): int
    {
        foreach (Priority::objects() as $priority) {
            if (
                strcasecmp((string)$priority->getDesc(), $name) === 0
                || strcasecmp((string)$priority->getTag(), $name) === 0
            ) {
                return (int)$priority->getId();
            }
        }

        throw new NotFoundException("Priority '{$name}' not found");
    }

    /**
     * Validate SLA ID or name
     *
     * @param int|string $slaId SLA ID or name
     * @return int Validated SLA ID
     * @throws ApiException If SLA not found (404) or inactive (400)
     */
    public function validateSlaId(int|string $slaId): int
    {
        // If string provided, try to lookup by name first
        if (is_string($slaId) && !is_numeric($slaId)) {
            $slaId = $this->resolveSlaByName($slaId);
        }

        // Now lookup by ID
        $sla = SLA::lookup($slaId);

        if (!$sla) {
            throw new NotFoundException('SLA not found');
        }

        if (!$sla->isActive()) {
            throw new ValidationException('SLA is not active');
        }

        return (int)$slaId;
    }

    /**
     * Resolve SLA ID from name
     *
     * @param string $name SLA name
     * @return int Resolved SLA ID
     * @throws NotFoundException If SLA not found (404)
     */
    private function resolveSlaByName(string $name): int
    {
        // Try exact match first
        $resolvedId = SLA::getIdByName($name);

        // If no exact match, try case-insensitive search
        if (!$resolvedId) {
            foreach (SLA::objects()->filter(['isactive' => 1]) as $sla) {
                if (strcasecmp($sla->getName(), $name) === 0) {
                    return (int)$sla->getId();
                }
            }
        }

        if ($resolvedId) {
            return (int)$resolvedId;
        }

        throw new NotFoundException("SLA '{$name}' not found");
    }

    /**
     * Validate staff ID or username
     *
     * Staff::lookup() already handles username, email, or ID.
     *
     * @param int|string $staffId Staff ID or username
     * @return int Validated staff ID
     * @throws ApiException If staff not found (404) or inactive (400)
     */
    public function validateStaffId(int|string $staffId, ?int $deptId = null): int
    {
        // Staff::lookup() already handles username, email, or ID
        $staff = Staff::lookup($staffId);

        if (!$staff) {
            throw new NotFoundException('Staff member not found');
        }

        if (!$staff->isActive()) {
            throw new ValidationException('Staff member is not active');
        }

        if ($deptId !== null && !$this->staffHasDepartmentAccess($staff, $deptId)) {
            throw new ValidationException('Staff member has no access to the ticket department');
        }

        return (int)$staff->getId();
    }

    /**
     * Whether the agent can access the department (primary or extended access)
     *
     * @param Staff $staff The agent
     * @param int $deptId Department ID
     * @return bool
     */
    private function staffHasDepartmentAccess(Staff $staff, int $deptId): bool
    {
        if (!method_exists($staff, 'getDepartments')) {
            return false;
        }

        $departments = array_map('intval', (array)$staff->getDepartments());

        return in_array($deptId, $departments, true);
    }

    /**
     * Validate a parent ticket (for subtickets)
     *
     * Merged tickets are refused with or without Subticket Manager: osTicket
     * keeps the messages of a merged ticket in its parent, so the connection
     * must not change.
     *
     * @param int|string $parentId Ticket NUMBER of the parent
     * @param Ticket|null $child The ticket to be linked; null for one that is yet to be created
     * @return int Internal ID of the parent
     * @throws NotFoundException If the parent does not exist (404)
     * @throws ConflictException If one of the tickets is merged (422)
     * @throws ValidationException If the parent is itself a child (400)
     */
    public function validateParentTicketId(int|string $parentId, ?Ticket $child = null): int
    {
        // Lookup by number only (user provides the ticket NUMBER like "191215").
        // No fallback to internal ticket ID: a mistyped number must not silently
        // set the parent to the unrelated ticket whose internal ID happens to
        // equal that value (see issue #19).
        $parent = Ticket::lookupByNumber((string)$parentId);

        if (!$parent) {
            throw new NotFoundException('Parent ticket not found');
        }

        // The parent the ticket already has: nothing to link
        if ($child !== null && (int)$child->getPid() === (int)$parent->getId()) {
            return (int)$parent->getId();
        }

        if (self::hasMergedThreads($parent) || ($child !== null && self::hasMergedThreads($child))) {
            throw new ConflictException('Merged tickets cannot be linked');
        }

        // Check if parent is not itself a child
        if (method_exists($parent, 'isChild') && $parent->isChild()) {
            throw new ValidationException('Parent ticket cannot be a child of another ticket');
        }

        // Return the INTERNAL ID (ticket_id), not the number
        return (int)$parent->getId();
    }

    /**
     * Whether osTicket merged the ticket with others, as parent or child
     *
     * Not Ticket::isMerged(): that is also true for tickets that are only linked.
     */
    public static function hasMergedThreads(Ticket $ticket): bool
    {
        return $ticket->getMergeType() !== 'visual';
    }

    /**
     * Validate and parse due date
     *
     * Accepts various date formats:
     * - ISO 8601 date: "2025-01-31"
     * - ISO 8601 datetime: "2025-01-31T17:30:00"
     * - ISO 8601 with timezone: "2025-01-31T17:30:00+01:00"
     * - MySQL datetime: "2025-01-31 17:30:00"
     * - null to clear due date
     *
     * @param string|null $dueDate Date string or null
     * @return string|null Normalized MySQL datetime string or null
     * @throws ValidationException If date format is invalid (400)
     */
    public function validateDueDate(?string $dueDate): ?string
    {
        // null clears the due date
        if ($dueDate === null || trim($dueDate) === '') {
            return null;
        }

        // Try to parse the date
        try {
            $dateTime = new DateTime($dueDate);

            // Return in MySQL datetime format
            return $dateTime->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            throw new ValidationException(
                'Invalid date format for dueDate. Expected ISO 8601 format (e.g., "2025-01-31" or "2025-01-31T17:30:00")'
            );
        }
    }

    /**
     * Check if Markdown Support Plugin is active
     *
     * The plugin declares MarkdownThreadEntryBody in its bootstrap() only
     * while it is active and its "enabled" setting is on; without that class
     * osTicket cannot store a Markdown body, whatever the plugin table says.
     *
     * @return bool True if plugin is active
     */
    public function isMarkdownPluginActive(): bool
    {
        return class_exists('MarkdownThreadEntryBody');
    }

    /**
     * Singleton instance
     */
    private static ?self $instance = null;

    /**
     * Get singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
