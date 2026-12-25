<?php

declare(strict_types=1);

namespace ApiEndpoints\Controllers;

// Only require if not in test environment
if (!class_exists('TicketApiController')) {
    require_once(INCLUDE_DIR . 'api.tickets.php');
}

// Load extracted services
require_once __DIR__ . '/../Services/TicketValidatorService.php';
require_once __DIR__ . '/../Services/PermissionChecker.php';
require_once __DIR__ . '/../Services/TicketService.php';
require_once __DIR__ . '/../Enums/Permission.php';
require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Enums\Permission;
use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnauthorizedException;
use ApiEndpoints\Exceptions\ValidationException;
use ApiEndpoints\Services\AttachmentService;
use ApiEndpoints\Services\PermissionChecker;
use ApiEndpoints\Services\TicketService;
use ApiEndpoints\Services\TicketValidatorService;
use API;
use DynamicFormEntry;
use Exception;
use PluginManager;
use RuntimeException;
use Ticket;
use TicketApiController;
use TicketStatus;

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
class ExtendedTicketApiController extends TicketApiController
{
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
     *
     * @param string|null $sapi Interface of the request ('http' or 'cli'); core's
     *                          ApiController works it out when null and needs it
     *                          to read the body and to report errors
     */
    public function __construct($sapi = null)
    {
        parent::__construct($sapi);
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
    public function requireApiKey()
    {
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
    public function exerr($code, $error = '')
    {
        if (is_array($error)) {
            $error = implode("\n", array_map(
                fn($key, $value) => is_int($key) ? (string)$value : $key . ': ' . $value,
                array_keys($error),
                $error
            ));
        }
        $error = (string)$error;
        $code = (int)$code;

        // Core's log entry (osTicket system log, as a warning like core's
        // own error path), without core's response. The API key is not
        // added to the entry, unlike in core.
        $this->logError(sprintf('%s (%s)', __('API Error'), $code), $error, false);

        // Core sends every message it passes here to the client, so they
        // are public: for ticket creation they are the validation messages
        // ("Unable to create new ticket :email: Valid email required")
        throw match ($code) {
            400 => new ValidationException($error),
            401 => new UnauthorizedException($error),
            403 => new ForbiddenException($error),
            404 => new NotFoundException($error),
            default => new ApiException($error, $code, true),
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
    public function create($format)
    {
        // Validate API key (unless already validated by handler)
        if (!$this->skipApiKeyValidation) {
            $this->requireCreatePermission($this->requireApiKey());
        }

        // Skip email format (not supported by our plugin)
        if (!strcasecmp($format, 'email')) {
            try {
                return parent::create($format);
            } catch (\EmailParseError $e) {
                // Core wraps every error of reading the mail, including the
                // exception exerr() throws, into this class
                throw new ValidationException($e->getMessage(), $e);
            }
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
     * Every requested change is checked before anything is saved, including
     * what osTicket itself could refuse (closing a ticket that cannot be
     * closed, a ticket form without priority field); a rejected request
     * changes nothing. The changes are then applied in this order:
     *
     * 1. the ticket's own fields (department, topic, parent, SLA, agent, due
     *    date) are set on the ticket, not yet saved
     * 2. a status change goes through osTicket's status workflow, which
     *    checks the ticket as it will be (a new help topic counts) and saves
     *    it with the fields; reopening a ticket makes osTicket assign an
     *    agent, which it saves in a further step, and an agent named in the
     *    request is saved after it. Without a status change the fields are
     *    saved once
     * 3. priority, an answer of the ticket form
     * 4. internal note, a thread entry
     *
     * What can still fail after the checks is a database error; the steps
     * before it stay applied.
     *
     * @param string $ticketNumber Ticket number
     * @param array $data Update data
     * @param bool $skipPermissionCheck Skip permission check (internal calls only)
     * @return Ticket Updated ticket object
     * @throws ApiException If the ticket is not found, the key is not authorized or a value is invalid
     */
    public function update(string $ticketNumber, array $data, bool $skipPermissionCheck = false): Ticket
    {
        $key = $skipPermissionCheck ? null : $this->authorizeUpdate();

        $ticket = Ticket::lookupByNumber($ticketNumber);
        if (!$ticket) {
            throw new NotFoundException('Ticket not found');
        }

        $changes = $this->checkUpdate($ticket, $data, $key);

        $fieldsChanged = $this->setTicketFields($ticket, $changes);
        if ($changes['statusId'] !== null) {
            $this->requireStatusAllowed($ticket, $changes['statusId']);
            $this->applyStatus($ticket, $changes['statusId']);
            $this->keepRequestedAgent($ticket, $changes['staffId']);
        } elseif ($fieldsChanged && !$ticket->save()) {
            throw new RuntimeException('Failed to save ticket ' . $ticket->getNumber());
        }
        if ($changes['priorityForm'] !== null) {
            $this->setTicketPriority($ticket, $changes['priorityForm'], $changes['priorityId']);
        }
        if ($changes['note'] !== null) {
            $this->postInternalNote($ticket, $changes['note'], $data);
        }

        return $ticket;
    }

    /**
     * Authenticate the request and check the update permission
     *
     * The update route calls this before it reads the request body, so a
     * request without a valid key is answered 401 whatever its body is.
     *
     * @return API The API key of the request
     * @throws UnauthorizedException Without a valid key
     * @throws ForbiddenException If the key may not update tickets
     */
    public function authorizeUpdate(): API
    {
        $key = $this->requireKey();
        $this->permissionChecker->require($key, Permission::UpdateTickets, 'update tickets');

        return $key;
    }

    /**
     * A body value that must be a number or a string
     *
     * The validators take int|string; an array, an object, a boolean or a
     * float would end in a TypeError and a 500 for what is a bad request.
     *
     * @return int|string
     * @throws ValidationException
     */
    private function scalarParam(array $data, string $name): int|string
    {
        $value = $data[$name];
        if (!is_int($value) && !is_string($value)) {
            throw new ValidationException(sprintf("Invalid value for parameter '%s'", $name));
        }

        return $value;
    }

    /**
     * Check every requested change against the ticket, without changing it
     *
     * @param API|null $key The API key; null skips the permission checks
     * @return array{deptId: ?int, topicId: ?int, parentId: ?int, statusId: ?int,
     *     slaId: ?int, priorityId: ?int, priorityForm: ?object, staffId: ?int,
     *     updateDueDate: bool, dueDate: ?string, note: ?array{text: string, format: string}}
     *     The changes to apply; null (false) for what stays as it is
     * @throws ApiException If a value is invalid or not allowed
     */
    private function checkUpdate(Ticket $ticket, array $data, ?API $key): array
    {
        $deptId = isset($data['departmentId'])
            ? $this->validator->validateDepartmentId($this->scalarParam($data, 'departmentId'))
            : null;

        $topicId = isset($data['topicId'])
            ? $this->validator->validateTopicId($this->scalarParam($data, 'topicId'))
            : null;

        // User provides ticket NUMBER, we convert to internal ID
        $parentId = null;
        if (isset($data['parentTicketNumber'])) {
            if ($key !== null) {
                $this->requireSubticketPermissionForParent($key);
            }
            $parentId = $this->validator->validateParentTicketId(
                $this->scalarParam($data, 'parentTicketNumber'),
                $ticket
            );
        }

        $statusId = isset($data['statusId'])
            ? $this->validator->validateStatusId($this->scalarParam($data, 'statusId'))
            : null;
        if ($statusId !== null && $ticket->getStatusId() == $statusId) {
            $statusId = null;
        }

        $slaId = isset($data['slaId'])
            ? $this->validator->validateSlaId($this->scalarParam($data, 'slaId'))
            : null;

        // `priorityId` is the documented parameter name; `priority` is
        // accepted as an alias. `priorityId` wins if both are sent.
        $priorityName = isset($data['priorityId']) ? 'priorityId' : 'priority';
        $priorityId = isset($data[$priorityName])
            ? $this->validator->validatePriorityId($this->scalarParam($data, $priorityName))
            : null;
        $priorityForm = null;
        if ($priorityId !== null && (int)$ticket->getPriorityId() !== $priorityId) {
            $priorityForm = $this->priorityForm($ticket);
        }

        // The agent needs access to the department the ticket ends up in
        $staffId = isset($data['staffId'])
            ? $this->validator->validateStaffId($this->scalarParam($data, 'staffId'), (int)($deptId ?? $ticket->getDeptId()))
            : null;

        if (isset($data['dueDate']) && !is_string($data['dueDate'])) {
            throw new ValidationException("Invalid value for parameter 'dueDate'");
        }
        $updateDueDate = array_key_exists('dueDate', $data);
        $dueDate = $updateDueDate
            ? $this->validator->validateDueDate($data['dueDate'])
            : null;

        $note = $data['note'] ?? null;
        if ($note !== null && !is_string($note)) {
            throw new ValidationException('Invalid value for parameter \'note\'');
        }
        // osTicket refuses a note that is empty in PHP's sense ("0"); that
        // must not surface after the ticket has been changed
        if ($note !== null && trim($note) !== '' && !$note) {
            throw new ValidationException('Note content is required');
        }
        $noteFormat = 'markdown';
        if (isset($data['noteFormat'])) {
            if (!is_string($data['noteFormat'])) {
                throw new ValidationException('Invalid value for parameter \'noteFormat\'');
            }
            $noteFormat = $this->validator->validateFormat($data['noteFormat']);
        }

        return [
            'deptId' => $deptId,
            'topicId' => $topicId,
            'parentId' => $parentId,
            'statusId' => $statusId,
            'slaId' => $slaId,
            'priorityId' => $priorityId,
            'priorityForm' => $priorityForm,
            'staffId' => $staffId,
            'updateDueDate' => $updateDueDate,
            'dueDate' => $dueDate,
            'note' => $note !== null && trim($note) !== ''
                ? ['text' => $note, 'format' => $noteFormat]
                : null,
        ];
    }

    /**
     * Reject a status osTicket would refuse to set
     *
     * osTicket refuses to close a ticket with open tasks, missing required
     * fields or (if so configured) without help topic, with a message of
     * its own. That check runs here on the ticket with the requested fields
     * set but not saved, so the request is rejected as a whole and a help
     * topic sent along counts.
     *
     * @throws ValidationException If the ticket cannot be closed
     */
    private function requireStatusAllowed(Ticket $ticket, int $statusId): void
    {
        $status = TicketStatus::lookup($statusId);
        if (!$status || $status->getState() !== 'closed') {
            return;
        }

        $closeable = $ticket->isCloseable();
        if ($closeable !== true) {
            throw new ValidationException(is_string($closeable) && $closeable !== ''
                ? $closeable
                : 'This ticket cannot be closed');
        }
    }

    /**
     * Change the status through osTicket's status workflow
     *
     * setStatus() saves the ticket, including the fields set before, and
     * logs the change; on a reopen osTicket saves the ticket in more than
     * one step. If osTicket refuses the status after all, nothing has been
     * saved.
     *
     * @throws ValidationException If osTicket refuses the status
     */
    private function applyStatus(Ticket $ticket, ?int $statusId): void
    {
        if ($statusId === null) {
            return;
        }

        $errors = [];
        if (!$ticket->setStatus($statusId, '', $errors)) {
            throw new ValidationException(
                (string)($errors['err'] ?? 'The status could not be changed')
            );
        }
    }

    /**
     * Reopening a ticket can assign an agent; an agent given in the request
     * wins, as it did before
     *
     * @throws RuntimeException If the ticket cannot be saved
     */
    private function keepRequestedAgent(Ticket $ticket, ?int $staffId): void
    {
        if ($staffId === null || $ticket->getStaffId() == $staffId) {
            return;
        }
        $ticket->staff_id = $staffId;
        if (!$ticket->save()) {
            throw new RuntimeException('Failed to save ticket ' . $ticket->getNumber());
        }
    }

    /**
     * Set the ticket's own fields, without saving them
     *
     * The fields are set through the model, as osTicket's setters do, so
     * the ORM saves exactly the changed columns with the next save().
     * osTicket's setDeptId(), setSLAId() and setStaffId() would each save
     * on their own.
     *
     * @param array $changes Result of checkUpdate()
     * @return bool Whether a field changed
     */
    private function setTicketFields(Ticket $ticket, array $changes): bool
    {
        $changed = false;

        if ($changes['deptId'] !== null && $ticket->getDeptId() != $changes['deptId']) {
            $ticket->dept_id = $changes['deptId'];
            $changed = true;
        }

        if ($changes['topicId'] !== null && $ticket->getTopicId() != $changes['topicId']) {
            $ticket->topic_id = $changes['topicId'];
            $changed = true;
        }

        // Set as subticket unless already a child of this parent
        if (
            $changes['parentId'] !== null && $ticket->getPid() != $changes['parentId']
            && method_exists($ticket, 'setPid')
        ) {
            $ticket->setPid($changes['parentId']);
            $changed = true;
        }

        if ($changes['slaId'] !== null && $ticket->getSLAId() != $changes['slaId']) {
            $ticket->sla_id = $changes['slaId'];
            $changed = true;
        }

        if ($changes['staffId'] !== null && $ticket->getStaffId() != $changes['staffId']) {
            $ticket->staff_id = $changes['staffId'];
            $changed = true;
        }

        if ($changes['updateDueDate'] && $changes['dueDate'] !== $ticket->getDueDate()) {
            $ticket->duedate = $changes['dueDate'];

            // Clear overdue flag if setting a future due date
            if (
                $changes['dueDate'] !== null && $ticket->isOverdue()
                && strtotime($changes['dueDate']) > time()
            ) {
                $ticket->clearOverdue(false);
            }
            $changed = true;
        }

        return $changed;
    }

    /**
     * Post an internal note
     *
     * The Markdown Support plugin reads the format and text of the note
     * from $_POST when the thread entry is created; both are set for the
     * duration of postNote() and the request's own values restored
     * afterwards, also when postNote() fails.
     *
     * @param array{text: string, format: string} $note
     * @param array $data The update request, for title and attachments
     * @throws RuntimeException If osTicket does not accept the note
     */
    private function postInternalNote(Ticket $ticket, array $note, array $data): void
    {
        $noteVars = [
            'note' => $note['text'],
            'title' => $data['noteTitle'] ?? 'API Update',
            'format' => $note['format'],
            'poster' => 'API',
            'staffId' => 0,  // System/API
        ];
        if (!empty($data['attachments']) && is_array($data['attachments'])) {
            $noteVars['attachments'] = self::normalizeAttachments($data['attachments']);
        }

        $previousPost = $_POST;
        $_POST['format'] = $note['format'];
        $_POST['note'] = $note['text'];
        try {
            $errors = [];
            // The ticket has been changed by now: a refusal of the note is a
            // failure of the request, not a rejection of it
            if (!$ticket->postNote($noteVars, $errors, false, false)) {
                throw new RuntimeException('Failed to post note: ' . implode(', ', $errors));
            }
        } finally {
            $_POST = $previousPost;
        }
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
     * The ticket form entry that holds the priority
     *
     * osTicket has no Ticket::setPriority(). The priority is the answer to
     * the built-in "priority" field of the ticket form.
     *
     * @return object The form entry (DynamicFormEntry)
     * @throws ValidationException If the ticket has no priority field
     */
    private function priorityForm(Ticket $ticket): object
    {
        foreach (DynamicFormEntry::forTicket($ticket->getId()) as $form) {
            if ($form->getAnswer('priority')) {
                return $form;
            }
        }

        throw new ValidationException('Ticket has no priority field');
    }

    /**
     * Set the ticket priority
     *
     * Written the same way core does it on ticket creation: setAnswer() on
     * the form entry, then save(), which also refreshes the ticket__cdata
     * search view.
     *
     * @param object $form The form entry from priorityForm()
     * @throws RuntimeException If the form entry cannot be saved
     */
    private function setTicketPriority(Ticket $ticket, object $form, int $priorityId): void
    {
        $form->setAnswer('priority', null, $priorityId);
        if (!$form->save()) {
            throw new RuntimeException('Failed to save the priority of ticket ' . $ticket->getNumber());
        }
        $ticket->loadDynamicData(true);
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
     * Validate the parent ticket number of a ticket that is yet to be created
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

        require_once __DIR__ . '/../Services/AttachmentService.php';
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
