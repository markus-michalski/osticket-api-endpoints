<?php

declare(strict_types=1);

namespace ApiEndpoints\Controllers;

require_once __DIR__ . '/ExtendedTicketApiController.php';
require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Enums\Permission;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnavailableException;
use ApiEndpoints\Exceptions\ValidationException;
use ApiEndpoints\Services\PermissionChecker;
use API;
use Exception;
use PluginManager;
use RuntimeException;
use SubticketPlugin;
use Ticket;
use TicketStatus;

/**
 * Subticket API Controller
 *
 * Conflicts (a child that already has a parent, a merged ticket, a link that
 * would create a loop) are answered with 422, not 409: osTicket's
 * Http::response() sends a status code it has no text for as 500.
 *
 * Parent/child links between tickets: get parent, list children, link and
 * unlink. Needs the can_manage_subtickets permission (and can_read_tickets
 * for the calls that return ticket data) and the Subticket Manager plugin.
 */
class SubticketApiController extends ExtendedTicketApiController
{
    /**
     * @var API|null Override API key for testing
     */
    private $testApiKey = null;

    /**
     * @var API|null API key of the current request, resolved once
     */
    private $requestApiKey = null;

    /**
     * Set API key for testing (bypasses requireApiKey())
     *
     * SECURITY WARNING: This method should ONLY be used in test environment!
     * It bypasses normal API key validation and should be disabled in production.
     *
     * @param API $key API key object
     * @throws ForbiddenException if called in production environment
     */
    public function setTestApiKey(API $key): void
    {
        // Prevent test key bypass in production
        if (defined('OSTICKET_PRODUCTION') && OSTICKET_PRODUCTION) {
            throw new ForbiddenException('Test API key not allowed in production');
        }

        $this->testApiKey = $key;
    }

    /**
     * Resolve the API key - use test key if set, otherwise requireApiKey().
     *
     * IMPORTANT - do not rename this back to getApiKey():
     * osTicket's ApiController already defines getApiKey() and calls it from
     * getKey() (include/class.api.php:210) to read the X-API-Key header.
     * Overriding that name with a method that calls requireApiKey() creates
     * infinite recursion:
     *
     *     getApiKey() -> requireApiKey() -> getKey() -> getApiKey() -> ...
     *
     * Every cycle adds a stack frame until the memory limit is hit, which
     * surfaces as "Allowed memory size exhausted in class.api.php on line 210"
     * on every subticket endpoint.
     *
     * The key is resolved once per request (controller instance) and reused
     * by every permission check.
     *
     * @return API|null API key object
     */
    protected function resolveApiKey()
    {
        if ($this->testApiKey !== null) {
            return $this->testApiKey;
        }
        if ($this->requestApiKey === null) {
            $this->requestApiKey = $this->requireKey();
        }
        return $this->requestApiKey;
    }

    /**
     * Check if API key has subticket permission
     *
     * @return bool True if permission granted
     */
    public function hasSubticketPermission(): bool
    {
        // Get API key
        $key = $this->resolveApiKey();

        return $key && PermissionChecker::getInstance()->has($key, Permission::ManageSubtickets);
    }

    /**
     * Require subticket permission or throw Exception
     *
     * @throws ForbiddenException if not authorized (403)
     * @return void
     */
    public function requireSubticketPermission(): void
    {
        if (!$this->hasSubticketPermission()) {
            throw new ForbiddenException('API key not authorized for subticket operations');
        }
    }

    /**
     * Require the read permission for calls that return ticket data
     *
     * @throws ForbiddenException if not authorized (403)
     * @return void
     */
    private function requireReadPermissionForSubtickets(): void
    {
        $key = $this->resolveApiKey();

        if (!$key || !PermissionChecker::getInstance()->has($key, Permission::ReadTickets)) {
            throw new ForbiddenException(Permission::ReadTickets->unauthorizedMessage('tickets'));
        }
    }

    /**
     * Get ticket status, handling fallback to ID lookup
     *
     * @param Ticket $ticket The ticket to get status from
     * @return TicketStatus|null The ticket status object or null
     */
    private function getTicketStatus(Ticket $ticket): ?TicketStatus
    {
        $status = $ticket->getStatus();
        if (!$status) {
            $statusId = $ticket->getStatusId();
            if ($statusId !== null) {
                $status = TicketStatus::lookup($statusId);
            }
        }
        return $status;
    }

    /**
     * Get parent ticket of a subticket
     *
     * @param string $childNumber Child ticket number
     * @return array Parent ticket data or null
     * @throws ValidationException 400 - Invalid ticket number
     * @throws ForbiddenException 403 - API key lacks subticket or read permission
     * @throws NotFoundException 404 - Child ticket not found
     */
    public function getParent(string $childNumber): array
    {
        // 1. Validate ticket number
        if (empty($childNumber) || $childNumber === '0') {
            throw new ValidationException('Invalid ticket number');
        }

        // 2. Permission check
        $this->requireSubticketPermission();
        $this->requireReadPermissionForSubtickets();

        // 3. Plugin availability check (before ticket lookup)
        // Note: User is responsible for having the plugin installed
        $plugin = $this->getSubticketPlugin();

        // 4. Child ticket lookup by number
        $childTicket = Ticket::lookupByNumber($childNumber);
        if (!$childTicket) {
            throw new NotFoundException('Child ticket not found');
        }

        // 5. Get parent via subticket plugin

        try {
            $parentData = $plugin->getParent($childTicket->getId());
        } catch (Exception $e) {
            // Plugin may throw exception if no parent exists
            // Treat as "no parent" instead of error
            $parentData = null;
        }

        // 5. Return result
        if (!$parentData) {
            return ['parent' => null];
        }

        // 6. Format parent ticket data - getParent returns array with keys:
        // ticket_id, number, subject, status
        return [
            'parent' => [
                'ticket_id' => (int)$parentData['ticket_id'],
                'number' => $parentData['number'],
                'subject' => $parentData['subject'],
                'status' => $parentData['status']
            ]
        ];
    }

    /**
     * Get list of child tickets for a parent ticket
     *
     * @param string $parentNumber Parent ticket number
     * @return array Array of child tickets
     * @throws ValidationException 400 - Invalid ticket number
     * @throws ForbiddenException 403 - API key lacks subticket or read permission
     * @throws NotFoundException 404 - Parent ticket not found
     */
    public function getList(string $parentNumber): array
    {
        // 1. Validate ticket number
        if (empty($parentNumber) || $parentNumber === '0') {
            throw new ValidationException('Invalid ticket number');
        }

        // 2. Permission check
        $this->requireSubticketPermission();
        $this->requireReadPermissionForSubtickets();

        // 3. Plugin availability check (before ticket lookup)
        // Note: User is responsible for having the plugin installed
        $plugin = $this->getSubticketPlugin();

        // 4. Parent ticket lookup by number
        $parentTicket = Ticket::lookupByNumber($parentNumber);
        if (!$parentTicket) {
            throw new NotFoundException('Parent ticket not found');
        }

        // 5. Get children via subticket plugin
        $childrenData = $plugin->getChildren($parentTicket->getId());

        // 5. Return empty array if no children
        if (empty($childrenData)) {
            return ['children' => []];
        }

        // 6. Format children data - getChildren() returns array with keys:
        // id, number, subject, status, created
        // Convert 'id' to 'ticket_id' to match our API format
        $children = array_map(function ($child) {
            return [
                'ticket_id' => (int)$child['id'],
                'number' => $child['number'],
                'subject' => $child['subject'],
                'status' => $child['status']
            ];
        }, $childrenData);

        return ['children' => $children];
    }

    /**
     * Create a subticket link between parent and child tickets
     *
     * @param string $parentNumber Parent ticket number
     * @param string $childNumber Child ticket number
     * @return array Success response with parent and child data
     * @throws ValidationException 400 - Invalid ticket numbers or self-link attempt
     * @throws ForbiddenException 403 - API key not authorized
     * @throws NotFoundException 404 - Parent or child ticket not found
     * @throws ConflictException 422 - Child already has a parent, a ticket is merged, or
     *         the link would create a loop
     * @throws RuntimeException 500 - The plugin could not save the link
     */
    public function createLink(string $parentNumber, string $childNumber): array
    {
        // 0. Permission check, before anything about the request is judged
        $this->requireSubticketPermission();

        // 1. Validate parent ticket number
        if (empty($parentNumber) || $parentNumber === '0') {
            throw new ValidationException('Invalid parent ticket number');
        }

        // 2. Validate child ticket number
        if (empty($childNumber) || $childNumber === '0') {
            throw new ValidationException('Invalid child ticket number');
        }

        // 3. Check for self-link
        if ($parentNumber === $childNumber) {
            throw new ValidationException('Cannot link ticket to itself');
        }

        // 4. Plugin availability check (before ticket lookup)
        // Note: User is responsible for having the plugin installed
        $plugin = $this->getSubticketPlugin();

        // 6. Parent ticket lookup by number
        $parentTicket = Ticket::lookupByNumber($parentNumber);
        if (!$parentTicket) {
            throw new NotFoundException('Parent ticket not found');
        }

        // 7. Child ticket lookup by number
        $childTicket = Ticket::lookupByNumber($childNumber);
        if (!$childTicket) {
            throw new NotFoundException('Child ticket not found');
        }

        // The database may ignore case, so two numbers can name one ticket
        if ($parentTicket->getId() === $childTicket->getId()) {
            throw new ValidationException('Cannot link ticket to itself');
        }

        // 8. Check if child already has a parent
        $existingParent = $plugin->getParent($childTicket->getId());

        if ($existingParent) {
            // osTicket stores the ticket a merged child was merged into as its parent
            $merged = $this->hasMergedThreads($childTicket);
            $mergedChild = $merged && !$childTicket->isParent();

            // Check if it's the same parent (relationship already exists)
            if (!$mergedChild && (int)$existingParent['ticket_id'] === $parentTicket->getId()) {
                // Note: Using HTTP 422 instead of 409 because osTicket's Http::response()
                // doesn't support 409 and falls back to 500. HTTP 422 is semantically
                // correct for "cannot process because duplicate relationship exists"
                throw new ConflictException('Subticket relationship already exists');
            }
            // Unlinking first, as for any other parent, is no way out: a merged
            // child must stay, and a merged parent could not be linked again
            if ($mergedChild || ($merged && $this->refusesMergedTickets($plugin))) {
                throw new ConflictException('Merged tickets cannot be linked');
            }
            // Different parent exists
            throw new ConflictException('Child ticket already has a different parent');
        }

        // 9. Create the link using linkTicket method
        $success = $plugin->linkTicket($childTicket->getId(), $parentTicket->getId());

        if (!$success) {
            if (
                $this->refusesMergedTickets($plugin)
                && ($this->hasMergedThreads($parentTicket) || $this->hasMergedThreads($childTicket))
            ) {
                throw new ConflictException('Merged tickets cannot be linked');
            }
            if ($this->isAncestor($plugin, $childTicket->getId(), $parentTicket->getId())) {
                throw new ConflictException('Link would create a loop');
            }
            throw new RuntimeException('Failed to create subticket relationship');
        }

        // 10. Return success response with parent and child data
        return [
            'success' => true,
            'message' => 'Subticket relationship created successfully',
            'parent' => $this->formatTicketData($parentTicket),
            'child' => $this->formatTicketData($childTicket),
        ];
    }

    /**
     * Remove parent-child relationship (unlink subticket)
     *
     * @param string $childNumber Child ticket number
     * @return array Success response with child data
     * @throws ValidationException 400 - Invalid child ticket number
     * @throws ForbiddenException 403 - API key not authorized
     * @throws NotFoundException 404 - Child ticket not found or child has no parent
     * @throws ConflictException 422 - Child was merged into another ticket
     * @throws RuntimeException 500 - The plugin could not remove the link
     */
    public function unlinkChild(string $childNumber): array
    {
        // 1. Validate child ticket number
        if (empty($childNumber) || $childNumber === '0') {
            throw new ValidationException('Invalid child ticket number');
        }

        // 2. Permission check
        $this->requireSubticketPermission();

        // 3. Plugin availability check (before ticket lookup)
        // Note: User is responsible for having the plugin installed
        $plugin = $this->getSubticketPlugin();

        // 4. Child ticket lookup by number
        $childTicket = Ticket::lookupByNumber($childNumber);
        if (!$childTicket) {
            throw new NotFoundException('Child ticket not found');
        }

        // 5. Check if child has a parent
        $existingParent = $plugin->getParent($childTicket->getId());
        if (!$existingParent) {
            throw new NotFoundException('Child has no parent to unlink');
        }

        // 6. Remove the link using unlinkTicket method
        $success = $plugin->unlinkTicket($childTicket->getId());

        if (!$success) {
            // Releases up to 2.1.1 lack the method and unlink merged tickets
            if (method_exists($plugin, 'isMergedChild') && $plugin->isMergedChild($childTicket->getId())) {
                throw new ConflictException('Merged tickets cannot be unlinked');
            }
            throw new RuntimeException('Failed to unlink subticket');
        }

        // 7. Return success response with child data
        return [
            'success' => true,
            'message' => 'Subticket relationship removed successfully',
            'child' => $this->formatTicketData($childTicket),
        ];
    }

    /**
     * Whether the Subticket Manager release refuses to link merged tickets
     *
     * Releases up to 2.1.1 link them; isMergedChild() came with the refusal.
     *
     * @param SubticketPlugin $plugin
     */
    private function refusesMergedTickets($plugin): bool
    {
        return method_exists($plugin, 'isMergedChild');
    }

    /**
     * Whether osTicket merged the ticket with others, as parent or child
     *
     * Not Ticket::isMerged(): that is also true for tickets that are only linked.
     */
    private function hasMergedThreads(Ticket $ticket): bool
    {
        return $ticket->getMergeType() !== 'visual';
    }

    /**
     * Whether a ticket is above another one in the subticket hierarchy
     *
     * @param SubticketPlugin $plugin
     */
    private function isAncestor($plugin, int $ancestorId, int $ticketId): bool
    {
        // Visited tickets end the search, in case the database holds a loop
        $visited = [];
        while (!isset($visited[$ticketId])) {
            $visited[$ticketId] = true;
            $parent = $plugin->getParent($ticketId);
            if (!$parent) {
                return false;
            }
            $ticketId = (int)$parent['ticket_id'];
            if ($ticketId === $ancestorId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get Subticket Manager Plugin instance
     *
     * @return SubticketPlugin Plugin instance
     * @throws UnavailableException 500 - Subticket Manager Plugin not found or not loaded
     */
    private function getSubticketPlugin()
    {
        // osTicket's Plugin extends VerySimpleModel - it is an ORM model bound
        // to a row in the plugin table, NOT a plain object. Calling
        // "new SubticketPlugin()" yields an unbound model without id, without
        // PluginInstance and without config; any later property access runs
        // into VerySimpleModel's lazy loading and exhausts memory.
        //
        // osTicket itself resolves plugins via $class::lookup($id) inside
        // Plugin::getImpl(). PluginManager::allActive() returns exactly those
        // properly bound implementations, so we take them from there.
        if (class_exists('PluginManager')) {
            foreach (PluginManager::allActive() as $plugin) {
                if ($plugin instanceof SubticketPlugin) {
                    return $plugin;
                }
            }
        }

        throw new UnavailableException('Subticket plugin not available or not active');
    }

    /**
     * Format ticket data for API response
     *
     * Formats a ticket object into standardized array structure
     * Used by both getParent() and getList() to ensure consistency
     *
     * @param Ticket $ticket Ticket to format
     * @return array Formatted ticket data with ticket_id, number, subject, status
     */
    private function formatTicketData(Ticket $ticket): array
    {
        $status = $this->getTicketStatus($ticket);

        return [
            'ticket_id' => (int)$ticket->getId(),
            'number' => $ticket->getNumber() ?? '',
            'subject' => $ticket->getSubject() ?? 'No Subject',
            'status' => $status ? $status->getName() : 'Unknown',
        ];
    }
}
