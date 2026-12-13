<?php

declare(strict_types=1);

// Stub for external plugin class (Intelephense type-checking)
if (false) {
    /** @noinspection PhpMultipleClassDeclarationsInspection */
    class WildcardApiController {
        /** @return bool */
        public function requireApiKey() { return true; }
    }
}

// Only require if not in test environment
if (!class_exists('TicketApiController')) {
    require_once(INCLUDE_DIR . 'api.tickets.php');
}

// Load extracted services
require_once __DIR__ . '/../lib/Services/TicketValidatorService.php';
require_once __DIR__ . '/../lib/Services/PermissionChecker.php';
require_once __DIR__ . '/../lib/Services/TicketService.php';
require_once __DIR__ . '/../lib/Enums/Permission.php';
require_once __DIR__ . '/../lib/Exceptions.php';

use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnauthorizedException;
use ApiEndpoints\Exceptions\ValidationException;

/**
 * Extended Ticket API Controller
 *
 * Extends osTicket's TicketApiController with additional endpoints:
 * - GET/UPDATE/DELETE single tickets
 * - Search with filters, pagination, sorting
 * - Ticket statistics
 * - Subticket management
 *
 * Uses extracted services for validation, permission checking,
 * and ticket operations to follow Single Responsibility Principle.
 */
class ExtendedTicketApiController extends TicketApiController {

    /**
     * Request keys that only this plugin understands.
     *
     * osTicket core's request structure does not know them, so they are kept
     * away from core validation (which logs every unknown key as
     * "Unexpected data received in API request") and removed before the data
     * reaches core's createTicket().
     */
    public const PLUGIN_REQUEST_KEYS = [
        'parentTicketNumber',
        'deptId',
        'departmentId',
        'format',
        'noteFormat',
        'note',
        'noteTitle',
    ];

    private TicketValidatorService $validator;
    private PermissionChecker $permissionChecker;
    private TicketService $ticketService;

    /**
     * Flag to skip API key validation in create()
     * Set by handleTicketCreation() when it has already validated the key
     */
    private bool $skipApiKeyValidation = false;

    /** Query parameters of the search endpoint; each takes a single value */
    private const SEARCH_PARAMETERS = ['query', 'status', 'department', 'email', 'sort', 'limit', 'offset'];

    /**
     * Initialize controller with extracted services
     */
    public function __construct()
    {
        $this->validator = TicketValidatorService::getInstance();
        $this->permissionChecker = PermissionChecker::getInstance();
        $this->ticketService = TicketService::getInstance();
    }

    /**
     * Override API key validation to use Wildcard logic
     *
     * Uses WildcardApiController for validation while the API Key Wildcard
     * plugin is active, otherwise the standard ApiController
     */
    function requireApiKey() {
        if ($this->isWildcardPluginActive()) {
            $file = INCLUDE_DIR . 'plugins/api-key-wildcard/api.wildcard.inc.php';
            if (!class_exists('WildcardApiController', false) && is_file($file)) {
                require_once $file;
            }
            if (class_exists('WildcardApiController', false)) {
                $validator = new \WildcardApiController();
                return $validator->requireApiKey();
            }
        }

        // Fallback to standard API validation
        return parent::requireApiKey();
    }

    /**
     * Report an error of osTicket's own checks by throwing it
     *
     * Core calls exerr() when the API key is missing or invalid and when
     * it cannot read a request body; core's version logs the error, answers
     * in plain text and exits. Here the error is logged the same way, then
     * thrown, so the plugin's error renderer answers in the format of the
     * request. Throwing ends the core method just as exit did.
     *
     * Errors of the API Key Wildcard plugin's own key check are not
     * reported through this controller and keep core's format.
     *
     * @param int $code HTTP status code
     * @param string|array $error Error message
     * @return never
     * @throws ApiException
     */
    function exerr($code, $error = '') {
        if (is_array($error)) {
            $error = implode("\n", array_map(
                fn($key, $value) => is_int($key) ? (string)$value : $key . ': ' . $value,
                array_keys($error),
                $error
            ));
        }
        $error = (string)$error;
        $code = (int)$code;

        // Core's log entry (osTicket system log), without core's response
        $this->onError($code, $error, null, true);

        throw match ($code) {
            400 => new ValidationException($error),
            401 => new UnauthorizedException($error),
            403 => new ForbiddenException($error),
            404 => new NotFoundException($error),
            default => new ApiException($error, $code),
        };
    }

    /**
     * Whether the API Key Wildcard plugin is active with an enabled instance
     *
     * Installed files alone are not enough: a disabled plugin keeps its files.
     * The plugin must be active, and since osTicket 1.17 at least one of its
     * instances must be enabled.
     *
     * @return bool
     */
    private function isWildcardPluginActive(): bool
    {
        if (!class_exists('PluginManager')) {
            return false;
        }

        foreach (PluginManager::allActive() as $plugin) {
            if (!is_a($plugin, 'ApiKeyWildcardPlugin')) {
                continue;
            }
            if (!method_exists($plugin, 'getActiveInstances')) {
                return true;
            }
            $instances = $plugin->getActiveInstances();
            if (is_object($instances) && method_exists($instances, 'count') && $instances->count() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Allow external callers to skip API key validation
     * Used by handleTicketCreation() after it has already validated the key
     */
    public function setSkipApiKeyValidation(bool $skip): void
    {
        $this->skipApiKeyValidation = $skip;
    }

    /**
     * The API key of the request
     *
     * requireApiKey() reports a missing or invalid key through exerr(),
     * which throws; the check here only covers a key check that returns
     * nothing instead.
     *
     * @return API
     * @throws UnauthorizedException
     */
    protected function requireKey(): API
    {
        $key = $this->requireApiKey();
        if (!$key) {
            throw new UnauthorizedException();
        }

        return $key;
    }

    /**
     * A key that may not create tickets is rejected with 403
     *
     * osTicket keeps this permission in its own column and checks it with
     * API::canCreateTickets().
     *
     * @param API|null $key The API key of the request
     * @return API The key
     * @throws UnauthorizedException Without a key
     * @throws ForbiddenException If the key lacks the create permission
     */
    public function requireCreatePermission($key): API
    {
        if (!$key) {
            throw new UnauthorizedException();
        }
        if (!$key->canCreateTickets()) {
            throw new ForbiddenException(Permission::CreateTickets->unauthorizedMessage());
        }

        return $key;
    }

    /**
     * Override create to conditionally skip API key validation
     *
     * Validates API key UNLESS handleTicketCreation() has already done it.
     * This prevents double-validation while maintaining security.
     */
    function create($format) {
        // Validate API key (unless already validated by handler)
        if (!$this->skipApiKeyValidation) {
            $this->requireCreatePermission($this->requireApiKey());
        }

        // Skip email format (not supported by our plugin)
        if (!strcasecmp($format, 'email')) {
            return parent::create($format);
        }

        // Get request body data
        // NOTE: We use $_POST directly because handleTicketCreation() has already
        // parsed the request body (via getRequest()) and merged it into $_POST.
        // We cannot call getRequest() again because php://input can only be read once!
        $data = $_POST;

        $ticket = $this->createTicket($data);

        if ($ticket) {
            /** @disregard P1013 (Plugin class may not exist in test environment) */
            $this->response(201, $ticket->getNumber());
        } else {
            $this->exerr(500, __("Unknown error"));
        }
    }

    /**
     * Override createTicket to intercept ticket AFTER creation
     *
     * This method is called by create() during ticket creation.
     * We use it to apply department/parent overrides that would otherwise
     * be overwritten by osTicket's internal rules (e.g., Topic -> Department).
     *
     * @param array $data The ticket data from $_POST
     * @param string $source The source (usually 'API')
     * @return Ticket|null The created ticket object
     */
    public function createTicket($data, $source = 'API'): ?Ticket
    {
        // Extract extended parameters that need to be applied AFTER creation
        // parentTicketNumber: User provides ticket NUMBER, we convert to ID
        $parentTicketNumber = $data['parentTicketNumber'] ?? null;
        $deptId = $data['deptId'] ?? null;

        // Remove all plugin-specific fields before passing to osTicket core,
        // which does not know them.
        $data = array_diff_key($data, array_flip(self::PLUGIN_REQUEST_KEYS));

        // Call parent to create the ticket
        $ticket = parent::createTicket($data, $source);

        if (!$ticket) {
            error_log('[API-ENDPOINTS-ERROR] parent::createTicket() returned NULL!');
            return null;
        }

        // NOW apply our overrides using extracted validator
        try {
            // Set department if provided
            if ($deptId !== null) {
                $validatedDeptId = $this->validator->validateDepartmentId($deptId);
                if ($ticket->getDeptId() != $validatedDeptId) {
                    $ticket->setDeptId($validatedDeptId);
                    $ticket->save();
                }
            }

            // Set parent ticket if provided (convert NUMBER to ID)
            if ($parentTicketNumber !== null) {
                $parentId = $this->validator->validateParentTicketId($parentTicketNumber);
                if ($ticket->getPid() != $parentId) {
                    if (method_exists($ticket, 'setPid')) {
                        $ticket->setPid($parentId);
                        $ticket->save();
                    }
                }
            }
        } catch (Exception $e) {
            // Log error but don't fail the ticket creation
            error_log('[API-ENDPOINTS-ERROR] Failed to apply post-create updates: ' . $e->getMessage());
        }

        return $ticket;
    }

    /**
     * Update ticket with extended parameters
     *
     * Allows updating ticket properties that can't be set during creation
     * due to osTicket's internal rules (e.g., Topic overriding departmentId)
     *
     * @param string $ticketNumber Ticket number
     * @param array $data Update data
     * @param bool $skipPermissionCheck Skip permission check (internal calls only)
     * @return Ticket Updated ticket object
     * @throws ApiException If the ticket is not found, the key is not authorized or a value is invalid
     */
    public function update(string $ticketNumber, array $data, bool $skipPermissionCheck = false): Ticket
    {
        // API key validation with permission check (unless skipped for internal calls)
        if (!$skipPermissionCheck) {
            $key = $this->requireKey();

            // Check for UPDATE permission using PermissionChecker
            $this->permissionChecker->require($key, Permission::UpdateTickets, 'update tickets');
        }

        // Lookup ticket by number
        $ticket = Ticket::lookupByNumber($ticketNumber);
        if (!$ticket) {
            throw new NotFoundException('Ticket not found');
        }

        // Validate every requested change first, so a rejected field leaves
        // the ticket untouched
        $deptId = isset($data['departmentId'])
            ? $this->validator->validateDepartmentId($data['departmentId'])
            : null;

        $topicId = isset($data['topicId'])
            ? $this->validator->validateTopicId($data['topicId'])
            : null;

        // User provides ticket NUMBER, we convert to internal ID
        $parentId = null;
        if (isset($data['parentTicketNumber'])) {
            if (!$skipPermissionCheck) {
                $this->requireSubticketPermissionForParent($key);
            }
            $parentId = $this->validator->validateParentTicketId($data['parentTicketNumber']);
        }

        $statusId = isset($data['statusId'])
            ? $this->validator->validateStatusId($data['statusId'])
            : null;

        $slaId = isset($data['slaId'])
            ? $this->validator->validateSlaId($data['slaId'])
            : null;

        // `priorityId` is the documented parameter name; `priority` is
        // accepted as an alias. `priorityId` wins if both are sent.
        $priorityInput = $data['priorityId'] ?? $data['priority'] ?? null;
        $priorityId = $priorityInput !== null
            ? $this->validator->validatePriorityId($priorityInput)
            : null;

        // The agent needs access to the department the ticket ends up in
        $staffId = isset($data['staffId'])
            ? $this->validator->validateStaffId($data['staffId'], (int)($deptId ?? $ticket->getDeptId()))
            : null;

        $updateDueDate = array_key_exists('dueDate', $data);
        $validatedDueDate = $updateDueDate
            ? $this->validator->validateDueDate($data['dueDate'])
            : null;

        $note = $data['note'] ?? null;
        if ($note !== null && !is_string($note)) {
            throw new ValidationException('Invalid value for parameter \'note\'');
        }
        $noteFormat = 'markdown';
        if (isset($data['noteFormat'])) {
            if (!is_string($data['noteFormat'])) {
                throw new ValidationException('Invalid value for parameter \'noteFormat\'');
            }
            $noteFormat = $this->validator->validateFormat($data['noteFormat']);
        }

        // Apply the validated changes

        if ($deptId !== null && $ticket->getDeptId() != $deptId) {
            $ticket->setDeptId($deptId);
        }

        if ($topicId !== null && $ticket->getTopicId() != $topicId) {
            // Direct DB update via ht array (topic_id field)
            $ticket->ht['topic_id'] = $topicId;
            $ticket->save();
        }

        // Set as subticket unless already a child of this parent
        if ($parentId !== null && $ticket->getPid() != $parentId) {
            if (method_exists($ticket, 'setPid')) {
                $ticket->setPid($parentId);
                $ticket->save();
            }
        }

        if ($statusId !== null && $ticket->getStatusId() != $statusId) {
            $ticket->setStatus($statusId);
        }

        if ($slaId !== null && $ticket->getSLAId() != $slaId) {
            $ticket->setSLAId($slaId);
        }

        if ($priorityId !== null && (int)$ticket->getPriorityId() !== $priorityId) {
            $this->setTicketPriority($ticket, $priorityId);
        }

        if ($staffId !== null && $ticket->getStaffId() != $staffId) {
            $ticket->setStaffId($staffId);
        }

        // Only update if different (normalize both for comparison)
        if ($updateDueDate && $validatedDueDate !== $ticket->getDueDate()) {
            // osTicket uses VerySimpleModel ORM - must set as property, not via ht array
            // Setting $ticket->duedate marks it as "dirty" for save()
            $ticket->duedate = $validatedDueDate;

            // Clear overdue flag if setting a future due date
            if ($validatedDueDate !== null && $ticket->isOverdue()) {
                $dueDateTimestamp = strtotime($validatedDueDate);
                if ($dueDateTimestamp > time()) {
                    $ticket->clearOverdue(false);
                }
            }

            $ticket->save();
        }

        // Post internal note if provided (internal staff note)
        if ($note !== null && trim($note) !== '') {
            $errors = [];

            $format = $noteFormat;

            // CRITICAL: Set $_POST['format'] so Markdown-Support Plugin can intercept
            // The plugin listens to 'threadentry.created' signal and checks $_POST['format']
            $_POST['format'] = $format;
            $_POST['note'] = $data['note'];  // Also set note for newline restoration

            $noteVars = [
                'note' => $data['note'],
                'title' => $data['noteTitle'] ?? 'API Update',
                'format' => $format,
                'poster' => 'API',
                'staffId' => 0  // System/API
            ];

            if (!empty($data['attachments']) && is_array($data['attachments'])) {
                $noteVars['attachments'] = self::normalizeAttachments($data['attachments']);
            }

            if (!$ticket->postNote($noteVars, $errors, false, false)) {
                throw new ValidationException('Failed to post note: ' . implode(', ', $errors));
            }

            // Clean up $_POST after note creation
            unset($_POST['format'], $_POST['note']);
        }

        return $ticket;
    }

    /**
     * Setting a parent ticket changes subticket links, which needs the
     * subticket permission in addition to create/update.
     *
     * Checked before the parent lookup, so the answer does not depend on
     * whether the given ticket number exists.
     *
     * @param API $key The API key of the request
     * @throws ForbiddenException If the key lacks the subticket permission
     */
    public function requireSubticketPermissionForParent(API $key): void
    {
        $this->permissionChecker->require($key, Permission::ManageSubtickets);
    }

    /**
     * Set the ticket priority.
     *
     * osTicket has no Ticket::setPriority(). The priority is the answer to the
     * built-in "priority" field of the ticket form, so it is written the same
     * way core does it on ticket creation: setAnswer() on the form entry, then
     * save(), which also refreshes the ticket__cdata search view.
     *
     * @throws ValidationException If the ticket has no priority field
     */
    private function setTicketPriority(Ticket $ticket, int $priorityId): bool
    {
        foreach (DynamicFormEntry::forTicket($ticket->getId()) as $form) {
            if (!$form->getAnswer('priority')) {
                continue;
            }
            $form->setAnswer('priority', null, $priorityId);
            $saved = (bool)$form->save();
            $ticket->loadDynamicData(true);

            return $saved;
        }

        throw new ValidationException('Ticket has no priority field');
    }

    // =========================================================================
    // Attachment Helpers
    // =========================================================================

    /**
     * Attachments of a note in the format AttachmentFile::create() expects
     *
     * A JSON or XML body has already been through osTicket's parser fixup,
     * so its entries are [name, type, data (, encoding)]; they are kept as
     * they are. A form body still carries the API's data-URI form, which is
     * converted here:
     *
     * API sends:  [{"filename.txt": "data:text/plain;base64,SGVsbG8="}]
     * postNote needs: [["name" => "filename.txt", "type" => "text/plain",
     *                   "data" => "SGVsbG8=", "encoding" => "base64"]]
     *
     * @param array $attachments Attachments of the request
     * @return array Attachments in osTicket internal format
     */
    private static function normalizeAttachments(array $attachments): array
    {
        $converted = [];
        foreach ($attachments as $info) {
            if (!is_array($info)) {
                continue;
            }

            // Already parsed by osTicket: name, type, data
            if (isset($info['data']) && is_string($info['data'])) {
                $entry = [
                    'name' => is_string($info['name'] ?? null) && $info['name'] !== '' ? $info['name'] : 'attachment',
                    'type' => is_string($info['type'] ?? null) && $info['type'] !== '' ? $info['type'] : 'application/octet-stream',
                    'data' => $info['data'],
                ];
                if (is_string($info['encoding'] ?? null) && $info['encoding'] !== '') {
                    $entry['encoding'] = $info['encoding'];
                }
                $converted[] = $entry;
                continue;
            }

            // Each element is {"filename": "data:mime;base64,content"}
            $dataUri = reset($info);
            $filename = key($info);
            if (!$dataUri || !$filename || !is_string($dataUri)) {
                continue;
            }

            // Parse RFC 2397 data URI manually
            // Format: data:[<mediatype>][;base64],<data>
            if (!preg_match('#^data:([^;,]+)?(?:;(base64))?,(.*)$#s', $dataUri, $m)) {
                continue;
            }

            $entry = [
                'name' => $filename,
                'type' => $m[1] ?: 'application/octet-stream',
                'data' => $m[3],
            ];

            // Tell AttachmentFile::create() to base64-decode the data
            if (!empty($m[2])) {
                $entry['encoding'] = 'base64';
            }

            $converted[] = $entry;
        }
        return $converted;
    }

    // =========================================================================
    // Checks of the extended create parameters (used by the plugin's create
    // route before the ticket is created)
    // =========================================================================

    /**
     * Validate format parameter
     */
    public function validateFormat(?string $format): string
    {
        return $this->validator->validateFormat($format);
    }

    /**
     * Check if Markdown Support Plugin is active
     */
    public function isMarkdownPluginActive(): bool
    {
        return $this->validator->isMarkdownPluginActive();
    }

    /**
     * Validate department ID
     */
    public function validateDepartmentId(int|string $deptId): int
    {
        return $this->validator->validateDepartmentId($deptId);
    }

    /**
     * Validate parent ticket number (for subtickets)
     */
    public function validateParentTicketId(int|string $parentId): int
    {
        return $this->validator->validateParentTicketId($parentId);
    }

    /**
     * Get ticket by number with full details including thread/messages
     *
     * @param string|int $ticketIdentifier Ticket number (e.g. ABC-123-456)
     * @return array Ticket data with all messages
     * @throws ApiException 401/403 without key or permission, 404 if the ticket is not found
     */
    public function getTicket(string|int $ticketIdentifier): array
    {
        $this->permissionChecker->require($this->requireKey(), Permission::ReadTickets, 'tickets');

        return $this->ticketService->getTicket($ticketIdentifier);
    }

    /**
     * Download attachment content by file ID
     *
     * Returns base64-encoded file content with metadata.
     * Security: Validates API key has read permission and verifies
     * the file belongs to a ticket attachment (not arbitrary file access).
     *
     * @param int $fileId The file ID from ost_file table
     * @return array {file_id, filename, mime_type, size, content (base64)}
     * @throws ApiException 401/403 without key or permission, 403 if the file
     *         is no ticket attachment, 404 if it is not found
     */
    public function downloadAttachment(int $fileId): array
    {
        $this->permissionChecker->require($this->requireKey(), Permission::ReadTickets, 'attachments');

        require_once __DIR__ . '/../lib/Services/AttachmentService.php';
        $attachmentService = AttachmentService::getInstance();

        return $attachmentService->downloadAttachment($fileId);
    }

    /**
     * Delete a ticket and all associated data
     *
     * @param string|int $ticketNumber Ticket number
     * @return string Deleted ticket number
     * @throws ApiException 401/403 without key or permission, 404 if the ticket is not found
     */
    public function deleteTicket(string|int $ticketNumber): string
    {
        $this->permissionChecker->require($this->requireKey(), Permission::DeleteTickets, 'delete tickets');

        return $this->ticketService->deleteTicket($ticketNumber);
    }

    /**
     * Get comprehensive ticket statistics
     *
     * @return array Statistics data structure
     * @throws ApiException 401/403 without key or permission
     */
    public function getTicketStats(): array
    {
        $this->permissionChecker->require($this->requireKey(), Permission::ReadStats, 'ticket statistics');

        return $this->ticketService->getTicketStats();
    }

    /**
     * Search tickets with filters, pagination and sorting
     *
     * @param array $params Search parameters
     * @return array Array of tickets (without thread entries for performance)
     * @throws ApiException 401/403 without key or permission, 400 for an invalid parameter
     */
    public function searchTickets(array $params): array
    {
        $this->permissionChecker->require($this->requireKey(), Permission::SearchTickets, 'search tickets');

        foreach (self::SEARCH_PARAMETERS as $name) {
            if (isset($params[$name]) && !is_scalar($params[$name])) {
                throw new ValidationException("Invalid value for parameter '$name'");
            }
        }

        return $this->ticketService->searchTickets($params);
    }

    /**
     * Get all ticket statuses from database
     *
     * @return array Array of status objects sorted by sort order
     * @throws ApiException 401/403 without key or permission
     */
    public function getTicketStatuses(): array
    {
        $this->permissionChecker->require($this->requireKey(), Permission::ReadStats, 'ticket statistics');

        return $this->ticketService->getTicketStatuses();
    }
}
