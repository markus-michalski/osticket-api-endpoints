<?php
/**
 * Mock for TicketApiController
 */
class TicketApiController {
    protected $lastError = null;

    /**
     * Simulated parsed request body, keyed by nothing (single payload).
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

    public function requireApiKey() {
        // Return mock API key
        if (isset(API::$mockData['test-key'])) {
            return API::$mockData['test-key'];
        }
        return null;
    }

    public function exerr($code, $message) {
        $this->lastError = ['code' => $code, 'message' => $message];
        throw new Exception($message, $code);
    }

    public function getRequest($format = 'json') {
        // Mirror osTicket: when a request body was parsed, return it; the
        // format is accepted for parity with the real signature. Tests that
        // do not simulate a body fall back to $_POST.
        if (self::$mockRequestBody !== null) {
            return self::$mockRequestBody;
        }
        return $_POST;
    }

    public function response($code, $content = false, $contentType = 'text/plain', $charset = 'UTF-8') {
        // Capture instead of emitting-and-exiting like the real controller.
        self::$lastResponse = [
            'code' => $code,
            'content' => $content,
            'contentType' => $contentType,
            'charset' => $charset,
        ];
    }

    public function create($format) {
        // Parse data from $_POST
        $data = $_POST;

        // Simulate osTicket's create() which calls createTicket()
        $ticket = $this->createTicket($data, 'API');

        return $ticket;
    }

    public function createTicket($data, $source = 'API') {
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

    public function getLastError() {
        return $this->lastError;
    }
}
