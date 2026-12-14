<?php

/**
 * Mock for TicketApiController
 */
class TicketApiController
{
    protected $lastError = null;

    /** Like core's ApiController: where the request comes from, 'http' or 'cli' */
    private $sapi;

    /**
     * Like core's ApiController::__construct(): without an interface it
     * asks osTicket::is_cli(), which is false for a web request
     */
    public function __construct($sapi = null)
    {
        $this->sapi = $sapi ?: 'http';
    }

    /** Core's ApiController::isCli(), unchanged */
    public function isCli()
    {
        return (strcasecmp($this->sapi, 'cli') === 0);
    }

    /**
     * Simulated parsed request body: the whole payload getRequest() returns.
     *
     * osTicket's real getRequest() reads php://input and parses it with a
     * format-specific parser (JSON/XML/email). The test harness cannot feed
     * php://input, so a test sets this to the already-parsed body it wants
     * getRequest() to return. Null means "fall back to $_POST" (the default
     * for the many tests that populate $_POST directly).
     *
     * @var array<string, mixed>|null
     */
    public static ?array $mockRequestBody = null;

    /**
     * Last response captured by the mock's response() method.
     *
     * The real ApiController::response() emits an HTTP response and exits.
     * Capturing it lets tests assert on a successful create() (HTTP 201)
     * instead of relying on the previously missing method throwing.
     *
     * @var array<string, mixed>|null
     */
    public static ?array $lastResponse = null;

    /**
     * Arguments of every getRequest() call: ['format' => ..., 'validate' => ...].
     *
     * @var list<array{format: string, validate: bool}>
     */
    public static array $getRequestCalls = [];

    /**
     * Arguments of every validate() call: ['data' => ..., 'format' => ..., 'strict' => ...].
     *
     * The real validate() checks the request structure against core's known
     * keys (logging unknown ones) and stores the attachments.
     *
     * @var list<array{data: array<string, mixed>, format: string, strict: bool}>
     */
    public static array $validateCalls = [];

    /**
     * Format of every create() call that reached this (parent) class.
     *
     * @var list<string>
     */
    public static array $createCalls = [];

    /**
     * Arguments of every onError() call: [code, error, title, logOnly].
     *
     * @var list<array{0: int, 1: string, 2: ?string, 3: bool}>
     */
    public static array $onErrorCalls = [];

    /**
     * Entries core's logError() was asked to write
     *
     * @var list<array{0: string, 1: string, 2: bool}>
     */
    public static array $logErrorCalls = [];

    /**
     * What createTicket() reports through exerr() instead of creating a
     * ticket, as core does for a failed validation: [status, message]
     *
     * @var array{0: int, 1: string}|null
     */
    public static ?array $createFailure = null;

    public static function resetCalls(): void
    {
        self::$getRequestCalls = [];
        self::$validateCalls = [];
        self::$createCalls = [];
        self::$onErrorCalls = [];
        self::$logErrorCalls = [];
        self::$createFailure = null;
    }

    /**
     * Like core: a missing key is reported through exerr(401), which does
     * not return
     */
    public function requireApiKey()
    {
        if (isset(API::$mockData['test-key'])) {
            return API::$mockData['test-key'];
        }
        return $this->exerr(401, 'Valid API key required');
    }

    /**
     * Core's exerr() logs, answers in plain text and exits; the mock throws
     * where core would exit.
     */
    public function exerr($code, $message)
    {
        $this->lastError = ['code' => $code, 'message' => $message];
        throw new Exception($message, $code);
    }

    /**
     * Core logs the error to the osTicket system log, then (unless
     * $logOnly) answers and exits
     */
    final public function onError($code, $error, $title = null, $logOnly = false)
    {
        self::$onErrorCalls[] = [$code, $error, $title, $logOnly];
        if (!$logOnly) {
            throw new Exception((string)$error, $code);
        }
    }

    public function getRequest($format, $validate = true)
    {
        // Mirror osTicket: when a request body was parsed, return it. Tests
        // that do not simulate a body fall back to $_POST.
        self::$getRequestCalls[] = ['format' => $format, 'validate' => $validate];
        if (self::$mockRequestBody !== null) {
            return self::$mockRequestBody;
        }
        return $_POST;
    }

    public function response($code, $content = false, $contentType = 'text/plain', $charset = 'UTF-8')
    {
        // Capture instead of emitting-and-exiting like the real controller.
        self::$lastResponse = [
            'code' => $code,
            'content' => $content,
            'contentType' => $contentType,
            'charset' => $charset,
        ];
    }

    public function validate(&$data, $format, $strict = true)
    {
        self::$validateCalls[] = ['data' => $data, 'format' => $format, 'strict' => $strict];
        return true;
    }

    public function create($format)
    {
        self::$createCalls[] = $format;

        // Core reads a mail through a try block that turns every error of
        // reading it into an EmailParseError
        if (!strcasecmp($format, 'email') && self::$createFailure !== null) {
            try {
                return $this->exerr(...self::$createFailure);
            } catch (Exception $e) {
                throw new EmailParseError($e->getMessage());
            }
        }

        // Parse data from $_POST
        $data = $_POST;

        // Simulate osTicket's create() which calls createTicket()
        $ticket = $this->createTicket($data, 'API');

        return $ticket;
    }

    protected function logError($subj, $msg, $fatal = false)
    {
        self::$logErrorCalls[] = [$subj, $msg, $fatal];
    }

    public function createTicket($data, $source = 'API')
    {
        if (self::$createFailure !== null) {
            return $this->exerr(...self::$createFailure);
        }

        // Simulate parent::createTicket() behavior
        // This is called by extended controller's create()

        static $ticketIdCounter = 1000;
        $ticketId = $ticketIdCounter++;
        $ticketNumber = (string)$ticketId;

        // Simulate osTicket's behavior: Topic overrides department
        $deptId = isset($data['deptId']) ? $data['deptId'] : 1;

        // SIMULATE BUG: If topicId is provided, it overrides departmentId
        // Topic 10 routes to Department 1
        if (isset($data['topicId']) && $data['topicId'] == 10) {
            $deptId = 1;  // Force department 1 (this is what osTicket does)
        }

        // Create ticket
        $ticket = new Ticket([
            'id' => $ticketId,
            'number' => $ticketNumber,
            'subject' => $data['subject'] ?? 'Test Ticket',
            'dept_id' => $deptId,
            'status_id' => 1,
            'priority_id' => 2,
            'topic_id' => $data['topicId'] ?? null,
            'user_name' => $data['name'] ?? 'Test User',
            'user_email' => $data['email'] ?? 'test@example.com',
        ]);

        // Store in mock data
        Ticket::$mockData[$ticketId] = $ticket;
        Ticket::$mockDataByNumber[$ticketNumber] = $ticket;

        return $ticket;
    }

    public function getLastError()
    {
        return $this->lastError;
    }
}
