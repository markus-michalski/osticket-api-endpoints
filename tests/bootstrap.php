<?php

/**
 * PHPUnit Bootstrap for API-Endpoints Plugin
 *
 * Provides minimal osTicket mocks for testing without full osTicket installation
 */

// Prevent actual osTicket loading
define('INCLUDE_DIR', __DIR__ . '/../');

// Mock osTicket classes
if (!class_exists('Plugin')) {
    class Plugin
    {
        public function getName()
        {
            return 'API-Endpoints';
        }
        public function getConfig()
        {
            return new ApiEndpointsConfig();
        }
        public function isSingleton()
        {
            return true;
        }
        public function getNumInstances()
        {
            return 0;
        }
        public function addInstance($vars, &$errors)
        {
            return true;
        }
    }
}

// osTicket's form fields, as far as the plugin's settings form uses them:
// the options passed to the constructor, and getConfiguration()
if (!class_exists('FormField')) {
    class FormField
    {
        public array $options;

        public function __construct($options = array())
        {
            $this->options = $options;
        }

        public function get($name)
        {
            return $this->options[$name] ?? null;
        }

        public function getConfiguration()
        {
            return $this->options['configuration'] ?? array();
        }
    }
    class BooleanField extends FormField
    {
    }
    class TextboxField extends FormField
    {
    }
    class SectionBreakField extends FormField
    {
    }
    class FreeTextField extends FormField
    {
    }
}

if (!class_exists('PluginConfig')) {
    class PluginConfig
    {
        private $data = [];
        public function get($key)
        {
            return $this->data[$key] ?? null;
        }
        public function set($key, $value)
        {
            $this->data[$key] = $value;
        }
        public function delete()
        {
            $this->data = [];
        }
    }
}

if (!defined('API_KEY_TABLE')) {
    define('API_KEY_TABLE', 'ost_api_key');
}

if (!class_exists('PluginManager')) {
    class PluginManager
    {
        /**
         * Mirrors osTicket's real PluginManager::allActive() (class.plugin.php),
         * which SubticketApiController::getSubticketPlugin() now calls to
         * resolve a properly bound Plugin instance instead of `new SubticketPlugin()`.
         *
         * Evaluated lazily (not at class-load time) so it doesn't matter that
         * SubticketPlugin is declared later in this file.
         */
        /** Additional plugin objects reported as active (set per test). */
        public static array $extraActive = [];

        public static function allActive()
        {
            $active = self::$extraActive;
            if (class_exists('SubticketPlugin') && SubticketPlugin::$mockEnabled) {
                $active[] = new SubticketPlugin();
            }
            return $active;
        }
    }
}

if (!class_exists('Dept')) {
    class Dept
    {
        public static $mockData = [];
        private $id;
        private $name;
        private $active;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
            $this->active = $data['active'] ?? true;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function isActive()
        {
            return $this->active;
        }
    }
}

// Mock QuerySet for Ticket::objects()
if (!class_exists('MockTicketQuerySet')) {
    class MockTicketQuerySet implements IteratorAggregate
    {
        private $data;
        private $filters = [];
        private $orderBy = null;
        private $limitCount = null;
        private $offsetCount = 0;

        public function __construct($data)
        {
            $this->data = $data;
        }

        public function filter($conditions)
        {
            $this->filters = array_merge($this->filters, $conditions);
            return $this;
        }

        public function order_by($field)
        {
            $this->orderBy = $field;
            return $this;
        }

        public function limit($limit)
        {
            $this->limitCount = $limit;
            return $this;
        }

        public function offset($offset)
        {
            $this->offsetCount = $offset;
            return $this;
        }

        public function getIterator(): Traversable
        {
            $results = $this->data;

            // Apply filters
            foreach ($this->filters as $key => $value) {
                if ($key === 'cdata__subject__contains') {
                    $results = array_filter($results, function ($ticket) use ($value) {
                        return stripos($ticket->getSubject(), $value) !== false;
                    });
                } elseif ($key === 'status_id') {
                    $results = array_filter($results, function ($ticket) use ($value) {
                        return $ticket->getStatusId() === $value;
                    });
                } elseif ($key === 'dept_id') {
                    $results = array_filter($results, function ($ticket) use ($value) {
                        return $ticket->getDeptId() === $value;
                    });
                }
            }

            // Apply sorting
            if ($this->orderBy) {
                $results = array_values($results); // Re-index
                usort($results, function ($a, $b) {
                    switch ($this->orderBy) {
                        case '-updated':
                            return strcmp($b->getUpdateDate(), $a->getUpdateDate());
                        case 'number':
                            return strcmp($a->getNumber(), $b->getNumber());
                        case '-created':
                        default:
                            return strcmp($b->getCreateDate(), $a->getCreateDate());
                    }
                });
            }

            // Apply pagination
            $results = array_slice($results, $this->offsetCount, $this->limitCount);

            return new ArrayIterator($results);
        }
    }
}

if (!class_exists('Ticket')) {
    class Ticket
    {
        public static $mockData = [];
        public static $mockDataByNumber = [];

        public static function objects()
        {
            return new MockTicketQuerySet(array_values(self::$mockData));
        }
        private $id;
        private $number;
        private $subject;
        private $deptId;
        private $statusId;
        private $priorityId;
        private $topicId;
        private $userId;
        private $staffId;
        private $teamId;
        private $slaId;
        private $pid;
        private $isChild;
        private $created;
        private $updated;
        private $duedate;
        private $closed;
        private $isOverdue;
        private $isAnswered;
        private $source;
        private $ip;
        private $thread;
        private $dept;
        private $status;
        private $priority;
        private $topic;
        private $staff;
        private $team;
        private $sla;
        private $userName;
        private $userEmail;
        private $customData;
        public $ht = [];

        /** Columns changed through __set since the last save(), as in the ORM */
        public array $dirty = [];
        /** @var list<list<string>> The dirty columns of every save() */
        public array $saves = [];
        /** Error setStatus() reports instead of changing the status, as core does */
        public ?string $refuseStatus = null;
        /** What isCloseable() answers: true, or core's warning; a Closure gets the ticket */
        public $closeable = true;
        /** Throwable postNote() throws */
        public ?Throwable $noteFailure = null;
        /** Error postNote() reports instead of posting, as core does */
        public ?string $noteRefusal = null;
        /** Whether save() fails (a database error) */
        public bool $failSave = false;
        /** How osTicket merged the ticket: combine, separate or visual (linked or neither) */
        public string $mergeType = 'visual';
        /** Whether other tickets were merged into or linked to this one (core: FLAG_PARENT) */
        public bool $mergeParent = false;
        /**
         * The agent osTicket assigns when a ticket is reopened, saved in a
         * step of its own as core's setStatus() does; false: none
         */
        public $reopenAssigns = false;
        /** $_POST as postNote() saw it */
        public ?array $postDuringNote = null;

        /** ORM column names and the stub property that holds them */
        private const COLUMNS = [
            'dept_id' => 'deptId',
            'topic_id' => 'topicId',
            'sla_id' => 'slaId',
            'staff_id' => 'staffId',
            'ticket_pid' => 'pid',
            'duedate' => 'duedate',
        ];

        /**
         * Magic setter to emulate VerySimpleModel ORM behavior
         * Allows setting private properties like $ticket->duedate = $value;
         * a column changed this way is dirty until the next save(), as in
         * the ORM (writing to $ht directly marks nothing)
         */
        public function __set($name, $value)
        {
            $property = self::COLUMNS[$name] ?? $name;
            if (property_exists($this, $property)) {
                if (isset(self::COLUMNS[$name]) && $this->$property != $value) {
                    $this->dirty[$name] = true;
                }
                $this->$property = $value;
            }
        }

        public function isCloseable()
        {
            return $this->closeable instanceof Closure ? ($this->closeable)($this) : $this->closeable;
        }

        /**
         * Magic getter to emulate VerySimpleModel ORM behavior
         */
        public function __get($name)
        {
            if (property_exists($this, $name)) {
                return $this->$name;
            }
            return null;
        }

        public function __construct($data)
        {
            $this->id = $data['ticket_id'] ?? $data['id'];
            $this->number = $data['number'];
            $this->subject = $data['subject'] ?? 'Test Ticket';
            $this->deptId = $data['dept_id'] ?? 1;
            $this->statusId = $data['status_id'] ?? 1;
            $this->priorityId = $data['priority_id'] ?? 2;
            $this->topicId = $data['topic_id'] ?? 1;
            $this->userId = $data['user_id'] ?? 1;
            $this->staffId = $data['staff_id'] ?? null;
            $this->teamId = $data['team_id'] ?? null;
            $this->slaId = $data['sla_id'] ?? null;
            $this->pid = $data['pid'] ?? null;
            $this->isChild = $data['is_child'] ?? false;
            $this->created = $data['created'] ?? date('Y-m-d H:i:s');
            $this->updated = $data['updated'] ?? date('Y-m-d H:i:s');
            $this->duedate = $data['duedate'] ?? null;
            $this->closed = $data['closed'] ?? null;
            $this->isOverdue = $data['is_overdue'] ?? false;
            $this->isAnswered = $data['is_answered'] ?? false;
            $this->source = $data['source'] ?? 'API';
            $this->ip = $data['ip'] ?? '127.0.0.1';
            $this->thread = $data['thread'] ?? null;
            $this->dept = $data['dept'] ?? null;
            $this->status = $data['status'] ?? null;
            $this->priority = $data['priority'] ?? null;
            $this->topic = $data['topic'] ?? null;
            $this->staff = $data['staff'] ?? null;
            $this->team = $data['team'] ?? null;
            $this->sla = $data['sla'] ?? null;
            $this->userName = $data['user_name'] ?? 'Test User';
            $this->userEmail = $data['user_email'] ?? 'test@example.com';
            $this->customData = $data['custom_data'] ?? null;

            // Auto-load status from status_id if not explicitly provided
            if (!$this->status && $this->statusId) {
                $this->status = TicketStatus::lookup($this->statusId);
            }

            // Auto-register in mockDataByNumber for lookupByNumber() support
            if ($this->number) {
                self::$mockDataByNumber[$this->number] = $this;
            }
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public static function lookupByNumber($number)
        {
            return self::$mockDataByNumber[$number] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getNumber()
        {
            return $this->number;
        }
        public function getSubject()
        {
            return $this->subject;
        }
        public function getDeptId()
        {
            return $this->deptId;
        }
        public function getStatusId()
        {
            return $this->statusId;
        }
        public function getPriorityId()
        {
            return $this->priorityId;
        }
        public function getTopicId()
        {
            return $this->topicId;
        }
        public function getUserId()
        {
            return $this->userId;
        }
        public function getStaffId()
        {
            return $this->staffId;
        }
        public function getTeamId()
        {
            return $this->teamId;
        }
        public function getSLAId()
        {
            return $this->slaId;
        }
        public function getPid()
        {
            return $this->pid;
        }
        public function isChild()
        {
            return $this->isChild;
        }
        public function isParent()
        {
            return $this->mergeParent;
        }
        public function getMergeType()
        {
            return $this->mergeType;
        }
        public function getCreateDate()
        {
            return $this->created;
        }
        // Alias for getCreateDate()
        public function getCreated()
        {
            return $this->created;
        }
        public function getUpdateDate()
        {
            return $this->updated;
        }
        public function getDueDate()
        {
            return $this->duedate;
        }
        public function getCloseDate()
        {
            return $this->closed;
        }
        public function isClosed()
        {
            return $this->closed !== null;
        }
        public function isOverdue()
        {
            return $this->isOverdue;
        }
        public function clearOverdue($save = true)
        {
            $this->isOverdue = false;
            if ($save) {
                $this->save();
            }
        }
        public function isAnswered()
        {
            return $this->isAnswered;
        }
        public function getSource()
        {
            return $this->source;
        }
        public function getIP()
        {
            return $this->ip;
        }
        public function getName()
        {
            return $this->userName;
        }
        public function getEmail()
        {
            return $this->userEmail;
        }
        public function getThread()
        {
            return $this->thread;
        }
        public function getDept()
        {
            return $this->dept;
        }
        public function getStatus()
        {
            return $this->status;
        }
        public function getPriority()
        {
            return $this->priority;
        }
        public function getTopic()
        {
            return $this->topic;
        }
        public function getStaff()
        {
            return $this->staff;
        }
        public function getTeam()
        {
            return $this->team;
        }
        public function getSLA()
        {
            return $this->sla;
        }
        public function getCustomData()
        {
            return $this->customData;
        }

        public function setDeptId($deptId)
        {
            $this->deptId = $deptId;
            return true;
        }

        public function setTopicId($topicId)
        {
            $this->topicId = $topicId;
            return true;
        }

        public function setPid($pid)
        {
            // Core sets ticket_pid without saving
            $this->__set('ticket_pid', $pid);
            return true;
        }

        public function setPriorityId($priorityId)
        {
            $this->priorityId = $priorityId;
            return true;
        }

        public function loadDynamicData($force = false)
        {
            return [];
        }

        public function setStatus($statusId, $comments = '', &$errors = [])
        {
            if ($this->refuseStatus !== null) {
                $errors['err'] = $this->refuseStatus;
                return false;
            }
            if ($this->reopenAssigns !== false) {
                $this->__set('staff_id', $this->reopenAssigns);
                $this->save();
            }
            // Core saves the ticket with the new status
            $this->statusId = $statusId;
            $this->save();
            return true;
        }

        public function setSLAId($slaId)
        {
            $this->slaId = $slaId;
            return true;
        }

        public function setStaffId($staffId)
        {
            $this->staffId = $staffId;
            return true;
        }

        public function setDueDate($duedate)
        {
            $this->duedate = $duedate;
            return true;
        }

        public function save()
        {
            if ($this->failSave) {
                return false;
            }
            $this->saves[] = array_keys($this->dirty);
            $this->dirty = [];
            // Sync ht array changes to properties (for ExtendedTicketApiController updates)
            if (isset($this->ht['topic_id'])) {
                $this->topicId = $this->ht['topic_id'];
            }
            if (isset($this->ht['dept_id'])) {
                $this->deptId = $this->ht['dept_id'];
            }
            if (isset($this->ht['status_id'])) {
                $this->statusId = $this->ht['status_id'];
                // Also reload status object
                $this->status = TicketStatus::lookup($this->statusId);
            }
            if (isset($this->ht['priority_id'])) {
                $this->priorityId = $this->ht['priority_id'];
            }
            if (isset($this->ht['sla_id'])) {
                $this->slaId = $this->ht['sla_id'];
            }
            if (isset($this->ht['staff_id'])) {
                $this->staffId = $this->ht['staff_id'];
            }
            if (isset($this->ht['team_id'])) {
                $this->teamId = $this->ht['team_id'];
            }
            if (array_key_exists('duedate', $this->ht)) {
                $this->duedate = $this->ht['duedate'];
            }
            return true;
        }

        public function delete()
        {
            // Remove from mock storage
            unset(self::$mockData[$this->id]);
            unset(self::$mockDataByNumber[$this->number]);

            // Delete thread entries if exists
            if ($this->thread) {
                foreach ($this->thread->getEntries() as $entry) {
                    unset(ThreadEntry::$mockData[$entry->getId()]);
                }
            }

            // Remove ticket_pid from child tickets
            foreach (self::$mockData as $ticket) {
                if ($ticket->getPid() === $this->id) {
                    $ticket->setPid(null);
                }
            }

            return true;
        }

        // Mock methods for note posting
        public $noteWasPosted = false;
        public $lastNoteContent = null;
        public $lastNoteTitle = null;
        public $lastNoteAttachments = null;

        public function postNote($vars, &$errors, $poster = false, $alert = true)
        {
            $this->postDuringNote = $_POST;
            if ($this->noteFailure !== null) {
                throw $this->noteFailure;
            }
            if ($this->noteRefusal !== null) {
                $errors['note'] = $this->noteRefusal;
                return false;
            }
            $this->noteWasPosted = true;
            $this->lastNoteContent = $vars['note'] ?? null;
            $this->lastNoteTitle = $vars['title'] ?? 'API Update';
            $this->lastNoteAttachments = $vars['attachments'] ?? null;
            return true; // Success
        }
    }
}

if (!class_exists('EmailParseError')) {
    class EmailParseError extends Exception
    {
    }
}

if (!class_exists('API')) {
    class API
    {
        public static $mockData = [];
        private $id;
        private $key;
        private $permissions = [];
        public $ht = []; // Match osTicket's API class structure

        public function __construct($data)
        {
            $this->id = $data['id'] ?? null;
            $this->key = $data['key'];
            $this->permissions = $data['permissions'] ?? [];

            // Store permissions in ht array to match real osTicket API class
            // Check both $data and $this->permissions for consistency
            $this->ht = [
                'apikey' => $data['key'],
                'can_create_tickets' => $this->permissions['can_create_tickets'] ?? ($data['can_create_tickets'] ?? false),
                'can_read_tickets' => $this->permissions['can_read_tickets'] ?? ($data['can_read_tickets'] ?? false),
                'can_update_tickets' => $this->permissions['can_update_tickets'] ?? ($data['can_update_tickets'] ?? false),
                'can_search_tickets' => $this->permissions['can_search_tickets'] ?? ($data['can_search_tickets'] ?? false),
                'can_delete_tickets' => $this->permissions['can_delete_tickets'] ?? ($data['can_delete_tickets'] ?? false),
                'can_read_stats' => $this->permissions['can_read_stats'] ?? ($data['can_read_stats'] ?? false),
                'can_manage_subtickets' => $this->permissions['can_manage_subtickets'] ?? ($data['can_manage_subtickets'] ?? false),
            ];
        }

        public static function lookupKey($key)
        {
            return self::$mockData[$key] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getKey()
        {
            return $this->key;
        }
        public function canCreateTickets()
        {
            return (bool)$this->ht['can_create_tickets'];
        }
    }
}

// Mock Topic (Help Topic) class
if (!class_exists('Topic')) {
    class Topic
    {
        public static $mockData = [];
        private $id;
        private $name;
        private $active;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
            $this->active = $data['active'] ?? true;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function isActive()
        {
            return $this->active;
        }
    }
}

// Mock Priority class
if (!class_exists('Priority')) {
    class Priority
    {
        public static $mockData = [];
        private $id;
        private $name;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public static function objects()
        {
            return array_values(self::$mockData);
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        // Core: priority_desc ("High") and priority tag ("high")
        public function getDesc()
        {
            return $this->name;
        }
        public function getTag()
        {
            return strtolower((string)$this->name);
        }
        public function __toString()
        {
            return $this->name;
        }
    }
}

// Mock DynamicFormEntry: only the ticket-form priority answer.
// $withoutPriority lists ticket IDs whose form lacks the field.
if (!class_exists('DynamicFormEntry')) {
    class DynamicFormEntry
    {
        public static array $withoutPriority = [];
        /** Whether save() fails (a database error) */
        public static bool $failSave = false;
        private $ticket;
        private $pendingPriorityId = null;

        private function __construct($ticket)
        {
            $this->ticket = $ticket;
        }

        public static function forTicket($ticketId)
        {
            foreach (array_merge(Ticket::$mockData, Ticket::$mockDataByNumber) as $t) {
                if ($t->getId() == $ticketId) {
                    return [new self($t)];
                }
            }
            return [];
        }

        public function getAnswer($name)
        {
            if ($name !== 'priority' || in_array($this->ticket->getId(), self::$withoutPriority, true)) {
                return null;
            }
            return $this->ticket->getPriorityId();
        }

        public function setAnswer($name, $value, $id = false)
        {
            if ($name === 'priority') {
                $this->pendingPriorityId = $id;
            }
        }

        public function save()
        {
            if (self::$failSave) {
                return false;
            }
            if ($this->pendingPriorityId !== null) {
                $this->ticket->setPriorityId($this->pendingPriorityId);
            }
            return true;
        }
    }
}

// Mock TicketStatus class
if (!class_exists('TicketStatus')) {
    class TicketStatus
    {
        public static $mockData = [];
        private $id;
        private $name;
        private $state;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
            $this->state = $data['state'] ?? 'open';
        }

        public function getState()
        {
            return $this->state;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function __toString()
        {
            return $this->name;
        }
    }
}

// Mock SLA class
if (!class_exists('SLA')) {
    class SLA
    {
        public static $mockData = [];
        private $id;
        private $name;
        private $active;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
            $this->active = $data['active'] ?? true;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function isActive()
        {
            return $this->active;
        }
    }
}

// Mock Staff class
if (!class_exists('Staff')) {
    class Staff
    {
        public static $mockData = [];
        /** IDs passed to lookup(), in call order */
        public static $lookups = [];
        private $id;
        private $name;
        private $active;
        private $departments;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
            $this->active = $data['active'] ?? true;
            $this->departments = $data['departments'] ?? [];
        }

        /** Department IDs the agent can access (primary + extended access). */
        public function getDepartments()
        {
            return $this->departments;
        }

        public static function lookup($id)
        {
            self::$lookups[] = $id;
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function isActive()
        {
            return $this->active;
        }
    }
}

// Mock Team class
if (!class_exists('Team')) {
    class Team
    {
        public static $mockData = [];
        private $id;
        private $name;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'];
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
    }
}

// Mock Thread class
if (!class_exists('Thread')) {
    class Thread
    {
        public static $mockData = [];
        private $id;
        private $entries = [];

        public function __construct($entries = [], $id = null)
        {
            $this->entries = $entries;
            $this->id = $id;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }

        public function getEntries()
        {
            return $this->entries;
        }

        public function addEntry($entry)
        {
            $this->entries[] = $entry;
        }
    }
}

// Mock AttachmentFile class (represents a stored file in ost_file)
if (!class_exists('AttachmentFile')) {
    class AttachmentFile
    {
        public static $mockData = [];
        private $id;
        private $name;
        private $mimeType;
        private $size;
        private $content;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->name = $data['name'] ?? 'unknown';
            $this->mimeType = $data['mime_type'] ?? 'application/octet-stream';
            $this->size = $data['size'] ?? 0;
            $this->content = array_key_exists('content', $data) ? $data['content'] : '';
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getName()
        {
            return $this->name;
        }
        public function getMimeType()
        {
            return $this->mimeType;
        }
        public function getType()
        {
            return $this->mimeType;
        }
        public function getSize()
        {
            return $this->size;
        }
        public function getData()
        {
            return $this->content;
        }
    }
}

// Mock Attachment class (links a file to a thread entry)
// Property $inline is public to match osTicket ORM magic property access
if (!class_exists('Attachment')) {
    class Attachment
    {
        private $id;
        private $file;
        public $inline;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->file = $data['file'] ?? null;
            $this->inline = $data['inline'] ?? false;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getFile()
        {
            return $this->file;
        }
        public function isInline()
        {
            return $this->inline;
        }
    }
}

// Mock GenericAttachments class (collection of attachments for a thread entry)
// Implements IteratorAggregate to match real InstrumentedList behavior
if (!class_exists('GenericAttachments')) {
    class GenericAttachments implements IteratorAggregate
    {
        private $attachments;

        public function __construct(array $attachments = [])
        {
            $this->attachments = $attachments;
        }

        public function getIterator(): ArrayIterator
        {
            return new ArrayIterator($this->attachments);
        }

        public function getSeparates()
        {
            return array_filter($this->attachments, fn($a) => !$a->isInline());
        }

        public function getInlines()
        {
            return array_filter($this->attachments, fn($a) => $a->isInline());
        }

        public function count()
        {
            return count($this->getSeparates());
        }
    }
}

// Mock ThreadEntry class
if (!class_exists('ThreadEntry')) {
    class ThreadEntry
    {
        public static $mockData = [];
        private $id;
        private $type;
        private $poster;
        private $created;
        private $body;
        private $staffId;
        private $userId;
        private $staff;
        private $ticketId;
        private $attachments;

        public function __construct($data)
        {
            $this->id = $data['id'];
            $this->type = $data['type'] ?? 'M';
            $this->poster = $data['poster'] ?? 'User';
            $this->created = $data['created'] ?? date('Y-m-d H:i:s');
            $this->body = $data['body'] ?? '';
            $this->staffId = $data['staff_id'] ?? null;
            $this->userId = $data['user_id'] ?? null;
            $this->staff = $data['staff'] ?? null;
            $this->ticketId = $data['ticket_id'] ?? null;
            $this->attachments = $data['attachments'] ?? null;
        }

        public static function lookup($id)
        {
            return self::$mockData[$id] ?? null;
        }

        public function getId()
        {
            return $this->id;
        }
        public function getType()
        {
            return $this->type;
        }
        public function getPoster()
        {
            return $this->poster;
        }
        public function getCreateDate()
        {
            return $this->created;
        }
        public function getBody()
        {
            return $this->body;
        }
        public function getStaffId()
        {
            return $this->staffId;
        }
        public function getUserId()
        {
            return $this->userId;
        }
        public function getStaff()
        {
            return $this->staff;
        }
        public function getTicketId()
        {
            return $this->ticketId;
        }
        public function getAttachments()
        {
            return $this->attachments;
        }
    }
}

if (!class_exists('TicketApiController')) {
    require_once __DIR__ . '/../tests/fixtures/TicketApiControllerMock.php';
}

// Mock Signal class
if (!class_exists('Signal')) {
    class Signal
    {
        private static $handlers = [];

        public static function connect($signal, $callback)
        {
            if (!isset(self::$handlers[$signal])) {
                self::$handlers[$signal] = [];
            }
            self::$handlers[$signal][] = $callback;
        }

        public static function send($signal, ...$args)
        {
            if (isset(self::$handlers[$signal])) {
                foreach (self::$handlers[$signal] as $handler) {
                    call_user_func_array($handler, $args);
                }
            }
        }

        public static function reset()
        {
            self::$handlers = [];
        }
    }
}

// Mock SubticketPlugin class
if (!class_exists('SubticketPlugin')) {
    // Behaves like release 2.1.1; NextSubticketPlugin adds what later ones do
    class SubticketPlugin
    {
        /**
         * Static flag to simulate plugin availability
         * Set to false in tests to simulate missing/inactive plugin
         */
        public static $mockEnabled = true;

        /**
         * Static array to track method calls for testing
         * Format: ['linkTicket' => [...], 'unlinkTicket' => [...]]
         */
        public static $callLog = [];

        /** Throwable getParent() throws, as a plugin that fails does */
        public static ?Throwable $getParentFailure = null;

        /** Whether linkTicket() and unlinkTicket() fail (a database error) */
        public static bool $failWrites = false;

        /**
         * Constructor - throws exception if plugin is disabled
         */
        public function __construct()
        {
            if (!self::$mockEnabled) {
                throw new Exception('Subticket plugin not available', 501);
            }
        }

        /**
         * Reset call log (should be called in test tearDown)
         */
        public static function resetCallLog()
        {
            self::$callLog = [];
            self::$getParentFailure = null;
            self::$failWrites = false;
        }

        /**
         * Get parent ticket for a child
         *
         * @param int $childId Child ticket ID (internal ID, not number!)
         * @return array|null Parent ticket data or null
         */
        public function getParent($childId)
        {
            if (self::$getParentFailure !== null) {
                throw self::$getParentFailure;
            }
            // Get child ticket
            $childTicket = Ticket::lookup($childId);
            if (!$childTicket || !$childTicket->getPid()) {
                return null;
            }

            // Get parent ticket
            $parentTicket = Ticket::lookup($childTicket->getPid());
            if (!$parentTicket) {
                return null;
            }

            // A database row: the ID is a string
            return [
                'ticket_id' => (string)$parentTicket->getId(),
                'number' => $parentTicket->getNumber(),
                'subject' => $parentTicket->getSubject(),
                'status' => $parentTicket->getStatus() ? $parentTicket->getStatus()->getName() : 'Open',
            ];
        }

        /**
         * Get children tickets for a parent
         *
         * @param int $parentId Parent ticket ID (internal ID, not number!)
         * @return array Array of child ticket data
         */
        public function getChildren($parentId)
        {
            $children = [];
            foreach (Ticket::$mockData as $ticket) {
                if ($ticket->getPid() === $parentId) {
                    $children[] = [
                        'id' => $ticket->getId(),
                        'number' => $ticket->getNumber(),
                        'subject' => $ticket->getSubject(),
                        'status' => $ticket->getStatus() ? $ticket->getStatus()->getName() : 'Open',
                        'created' => $ticket->getCreated(),
                    ];
                }
            }
            return $children;
        }

        /**
         * Link child ticket to parent
         *
         * @param int $childId Child ticket ID (internal ID!)
         * @param int $parentId Parent ticket ID (internal ID!)
         * @return bool Success
         */
        public function linkTicket($childId, $parentId)
        {
            // Track method call
            if (!isset(self::$callLog['linkTicket'])) {
                self::$callLog['linkTicket'] = [];
            }
            self::$callLog['linkTicket'][] = [
                'childId' => $childId,
                'parentId' => $parentId,
            ];

            $childTicket = Ticket::lookup($childId);
            if (!$childTicket || self::$failWrites) {
                return false;
            }

            if ($this->isDescendant($parentId, $childId)) {
                return false;
            }

            $childTicket->setPid($parentId);
            return true;
        }

        /** Levels isDescendant() looks at; a loop above them is not found */
        protected const MAX_HIERARCHY_DEPTH = 10;

        /**
         * Whether a ticket is below another one
         */
        protected function isDescendant($ticketId, $ancestorId): bool
        {
            $visited = [];
            while (count($visited) < static::MAX_HIERARCHY_DEPTH && !isset($visited[$ticketId])) {
                $visited[$ticketId] = true;
                $ticketId = (int)Ticket::lookup($ticketId)?->getPid();
                if ($ticketId === $ancestorId) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Unlink child ticket from parent
         *
         * @param int $childId Child ticket ID (internal ID!)
         * @return bool Success
         */
        public function unlinkTicket($childId)
        {
            // Track method call
            if (!isset(self::$callLog['unlinkTicket'])) {
                self::$callLog['unlinkTicket'] = [];
            }
            self::$callLog['unlinkTicket'][] = [
                'childId' => $childId,
            ];

            $childTicket = Ticket::lookup($childId);
            if (!$childTicket || self::$failWrites) {
                return false;
            }

            $childTicket->setPid(null);
            return true;
        }
    }
}

// Mock Http class (captures responses instead of sending them)
if (!class_exists('Http')) {
    class Http
    {
        /** @var array|null Last response captured by the mock */
        public static ?array $lastResponse = null;

        /**
         * Whether to throw an exception instead of calling exit()
         * Set to true in tests so PHPUnit can catch the "exit"
         */
        public static bool $throwOnResponse = false;

        public static function response($code, $content = false, $contentType = 'text/html', $charset = 'UTF-8')
        {
            self::$lastResponse = [
                'code' => $code,
                'statusLine' => self::header_code_verbose($code),
                'content' => $content,
                'contentType' => $contentType,
                'charset' => $charset,
            ];

            if (self::$throwOnResponse) {
                throw new RuntimeException("Http::response($code)", $code);
            }
        }

        /**
         * Status text as osTicket 1.18.5 sends it (include/class.http.php):
         * a code it has no text for goes out as 500.
         */
        public static function header_code_verbose($code)
        {
            $map = [
                200 => '200 OK', 201 => '201 Created', 204 => '204 No Content',
                205 => '205 Reset Content', 400 => '400 Bad Request',
                401 => '401 Unauthorized', 403 => '403 Forbidden', 404 => '404 Not Found',
                405 => '405 Method Not Allowed', 413 => '413 Payload Too Large',
                415 => '415 Unsupported Media Type',
                416 => '416 Requested Range Not Satisfiable', 418 => "418 I'm a teapot",
                422 => '422 Unprocessable Entity', 429 => '429 Too Many Requests',
            ];
            return $map[$code] ?? '500 Internal Server Error';
        }

        public static function reset()
        {
            self::$lastResponse = null;
            self::$throwOnResponse = false;
        }
    }
}

// osTicket's request body parsers (include/class.api.php, v1.18.5), reduced
// to what the plugin relies on
if (!class_exists('ApiJsonDataParser')) {
    class ApiJsonDataParser
    {
        /**
         * Core's fixup: attachments [{"name": "data:type;base64,..."}] become
         * [['data' => decoded, 'type' => ..., 'name' => ...]]. Like core it
         * calls reset() on every entry, which throws a TypeError for an entry
         * that is no array. The "message" conversion to a thread entry body
         * is left out.
         */
        public static function fixup($current)
        {
            if (!is_array($current)) {
                return $current;
            }
            foreach ($current as $key => &$value) {
                if ($key == 'alert' || $key == 'autorespond') {
                    $value = (bool)$value;
                } elseif ($key == 'attachments') {
                    foreach ($value as &$info) {
                        $data = reset($info);
                        preg_match('#^data:([^;,]*)(;base64)?,(.*)$#s', (string)$data, $m);
                        $info = [
                            'data' => !empty($m[2]) ? base64_decode($m[3]) : ($m[3] ?? $data),
                            'type' => ($m[1] ?? '') ?: 'text/plain',
                            'name' => key($info),
                        ];
                    }
                    unset($info);
                }
            }
            unset($value);

            return $current;
        }
    }
}
if (!class_exists('ApiXmlDataParser')) {
    class ApiXmlDataParser
    {
        private string $error = '';

        /**
         * Parses a document as osTicket does: [root name => children], with
         * a <ticket> root unwrapped by the fixup; false with lastError() set
         * for invalid XML
         */
        public function parse($stream)
        {
            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string((string)stream_get_contents($stream));
            if ($xml === false) {
                $e = libxml_get_last_error();
                $this->error = sprintf(
                    'XML error: %s at line %d:%d',
                    trim($e ? $e->message : 'unknown'),
                    $e ? $e->line : 0,
                    $e ? $e->column : 0
                );
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                return false;
            }
            libxml_use_internal_errors($previous);

            $content = [$xml->getName() => json_decode(json_encode($xml), true)];

            return isset($content['ticket']) ? $content['ticket'] : $content;
        }

        public function lastError()
        {
            return $this->error;
        }
    }
}

// Minimal DB layer: records every statement; a test can answer queries via TestDb::$handler
if (!class_exists('TestDb')) {
    class TestDbResult
    {
        private int $pos = 0;
        public function __construct(public array $rows)
        {
        }
        public function next(): ?array
        {
            return $this->rows[$this->pos++] ?? null;
        }
    }

    final class TestDb
    {
        /** @var array<string> */
        public static array $queries = [];
        /** @var callable|null fn(string $sql): array|bool rows for SELECTs, true otherwise */
        public static $handler = null;

        public static function reset(): void
        {
            self::$queries = [];
            self::$handler = null;
        }

        /** @return array<string> */
        public static function updates(): array
        {
            return array_values(array_filter(self::$queries, fn($q) => str_starts_with($q, 'UPDATE')));
        }
    }
}
if (!function_exists('db_query')) {
    function db_query($sql)
    {
        TestDb::$queries[] = $sql;
        $result = TestDb::$handler ? (TestDb::$handler)($sql) : true;
        return is_array($result) ? new TestDbResult($result) : $result;
    }
    function db_fetch_array($res)
    {
        return $res instanceof TestDbResult ? $res->next() : null;
    }
    function db_num_rows($res)
    {
        return $res instanceof TestDbResult ? count($res->rows) : 0;
    }
    function db_real_escape($value)
    {
        return addslashes((string)$value);
    }
}

// Mock translation function
if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

// Autoloader für Test-Classes
spl_autoload_register(function ($class) {
    $prefix = 'Tests\\';
    $base_dir = __DIR__ . '/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

// Load test fixtures
require_once __DIR__ . '/fixtures/SubticketTestDataFactory.php';
require_once __DIR__ . '/fixtures/OsTicketDispatcher.php';
require_once __DIR__ . '/fixtures/NextSubticketPlugin.php';

// Load controller classes
require_once __DIR__ . '/../lib/Controllers/ExtendedTicketApiController.php';
require_once __DIR__ . '/../lib/Controllers/SubticketApiController.php';
