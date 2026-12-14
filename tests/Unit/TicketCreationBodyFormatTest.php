<?php

declare(strict_types=1);

use ApiEndpoints\ApiRequestParser;
use ApiEndpoints\Controllers\ExtendedTicketApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

/**
 * How POST /tickets.(xml|json|email) reads the request body.
 *
 * The plugin's route replaces osTicket's own ^/tickets\.(xml|json|email)$
 * route, so it takes over POST /tickets.xml. The handler parses JSON and XML
 * bodies by the URL extension, with osTicket's own parser fixup and without
 * core validation; runs core validation on the core fields only after its
 * own checks have passed; leaves email bodies to the core create() path and
 * keeps reading form-encoded and multipart bodies from $_POST.
 */
/**
 * The plugin with a fixed raw request body instead of php://input
 */
class FixedBodyPlugin extends ApiEndpointsPlugin
{
    public string $body = '';
    public int $reads = 0;

    protected function requestParser(): ApiRequestParser
    {
        return new ApiRequestParser(function (): string {
            $this->reads++;
            return $this->body;
        });
    }
}

#[CoversClass(ApiEndpointsPlugin::class)]
class TicketCreationBodyFormatTest extends TestCase
{
    private FixedBodyPlugin $plugin;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        Dept::$mockData = [];
        Http::reset();
        Http::$throwOnResponse = true;
        TicketApiController::$mockRequestBody = null;
        TicketApiController::$lastResponse = null;
        TicketApiController::resetCalls();
        // A real XML/JSON request body does not populate $_POST.
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/xml';

        $this->giveKey(['can_create_tickets' => true]);

        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');

        $this->plugin = new FixedBodyPlugin();
    }

    protected function tearDown(): void
    {
        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        Dept::$mockData = [];
        TicketApiController::$mockRequestBody = null;
        TicketApiController::$lastResponse = null;
        TicketApiController::resetCalls();
        $_POST = [];
        unset($_SERVER['CONTENT_TYPE']);
        Http::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    /**
     * Run the create route; an error response is sent through the Http mock,
     * which throws where osTicket would exit
     */
    private function create(string $format): void
    {
        try {
            $this->plugin->handleTicketCreation($format);
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }
    }

    /** @param array<string, bool> $permissions */
    private function giveKey(array $permissions): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'permissions' => $permissions]);
    }

    /**
     * The tickets created by the request, without the ones a test set up.
     *
     * @param list<int> $existingIds Ids of tickets the test created itself
     * @return list<Ticket>
     */
    private function createdTickets(array $existingIds = []): array
    {
        return array_values(array_filter(
            Ticket::$mockData,
            fn(Ticket $t) => !in_array($t->getId(), $existingIds, true)
        ));
    }

    /** @param list<int> $existingIds Ids of tickets the test created itself */
    private function createdTicket(array $existingIds = []): Ticket
    {
        $created = $this->createdTickets($existingIds);
        $this->assertCount(1, $created, 'exactly one ticket should be created');

        return $created[0];
    }

    #[Test]
    public function xmlBodyIsParsedIntoTheCreatedTicket(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        $this->plugin->body = '<?xml version="1.0"?><ticket>'
            . '<subject>Ticket from XML body</subject><name>XML Caller</name>'
            . '<email>xml@example.com</email><message>Created through POST /tickets.xml</message>'
            . '</ticket>';

        $this->create('xml');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from XML body', $ticket->getSubject());
        $this->assertSame('XML Caller', $ticket->getName());
        $this->assertSame('xml@example.com', $ticket->getEmail());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame(1, $this->plugin->reads, 'the body must be read once');
        $this->assertSame([], TicketApiController::$getRequestCalls, 'core must not parse the body again');
    }

    #[Test]
    public function jsonBodyStillCreatesTheTicket(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $this->plugin->body = json_encode([
            'subject' => 'Ticket from JSON body',
            'name' => 'JSON Caller',
            'email' => 'json@example.com',
            'message' => 'Created through POST /tickets.json',
        ]);

        $this->create('json');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from JSON body', $ticket->getSubject());
        $this->assertSame('JSON Caller', $ticket->getName());
        $this->assertSame('json@example.com', $ticket->getEmail());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame(1, $this->plugin->reads, 'the body must be read once');
        $this->assertSame([], TicketApiController::$getRequestCalls, 'core must not parse the body again');
    }

    #[Test]
    public function coreValidationNeverSeesThePluginKeys(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        Dept::$mockData[3] = new Dept(['id' => 3, 'name' => 'Billing']);
        $this->plugin->body = json_encode([
            'subject' => 'With plugin keys',
            'name' => 'Caller',
            'email' => 'caller@example.com',
            'message' => 'Body',
            'departmentId' => 3,
            'format' => 'html',
            'note' => 'Internal',
            'noteTitle' => 'Title',
            'noteFormat' => 'text',
        ]);

        $this->create('json');

        $this->assertCount(1, TicketApiController::$validateCalls, 'core validation must run once');
        $call = TicketApiController::$validateCalls[0];
        $this->assertSame('json', $call['format']);
        $this->assertFalse($call['strict']);
        $this->assertSame(['subject', 'name', 'email', 'message'], array_keys($call['data']));
        $this->assertSame([], array_intersect(
            array_keys($call['data']),
            ExtendedTicketApiController::PLUGIN_REQUEST_KEYS
        ));
        $this->assertSame(3, $this->createdTicket()->getDeptId());
    }

    #[Test]
    public function coreValidationDoesNotRunWhenAPluginCheckFails(): void
    {
        // Core validation stores attachments; a request the plugin rejects
        // must not leave stored files behind.
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $this->plugin->body = json_encode([
            'subject' => 'Unknown department',
            'name' => 'Caller',
            'email' => 'caller@example.com',
            'message' => 'Body',
            'departmentId' => 999,
            'attachments' => [['a.txt' => 'data:text/plain;base64,eA==']],
        ]);

        $this->create('json');

        $this->assertSame(400, Http::$lastResponse['code']);
        $this->assertSame('{"error":true,"message":"Department not found"}', Http::$lastResponse['content']);
        $this->assertSame([], TicketApiController::$validateCalls);
        $this->assertSame([], $this->createdTickets());
    }

    #[Test]
    public function anInvalidXmlBodyIsAnsweredInXml(): void
    {
        $this->plugin->body = '<ticket><subject>never closed</ticket>';

        $this->create('xml');

        $this->assertSame(400, Http::$lastResponse['code']);
        $this->assertSame('application/xml', Http::$lastResponse['contentType']);
        $this->assertSame([], $this->createdTickets());
    }

    public static function nonScalarValues(): array
    {
        return [
            'departmentId array' => ['departmentId', [1]],
            'departmentId boolean' => ['departmentId', true],
            'format array' => ['format', ['x']],
            'parentTicketNumber object' => ['parentTicketNumber', ['a' => 'b']],
        ];
    }

    /**
     * A value of the wrong kind is a bad request, not a server error
     */
    #[Test]
    #[DataProvider('nonScalarValues')]
    public function aValueOfTheWrongKindIsABadRequest(string $name, mixed $value): void
    {
        $this->giveKey(['can_create_tickets' => true, 'can_manage_subtickets' => true]);
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $this->plugin->body = json_encode([
            'subject' => 'S', 'name' => 'N', 'email' => 'a@b.de', 'message' => 'M', $name => $value,
        ]);

        $this->create('json');

        $this->assertSame(400, Http::$lastResponse['code'] ?? null);
        $this->assertStringContainsString("Invalid value for parameter '$name'", (string)Http::$lastResponse['content']);
        $this->assertSame([], $this->createdTickets());
    }

    #[Test]
    public function emailBodyIsLeftToTheCoreCreatePath(): void
    {
        // The core create('email') path must still be able to read
        // php://input, so the plugin must not parse the body first.
        $_SERVER['CONTENT_TYPE'] = 'message/rfc822';
        $this->plugin->body = 'must not be parsed by the plugin';

        $this->create('email');

        $this->assertSame(0, $this->plugin->reads, 'the plugin read the email body');
        $this->assertSame([], TicketApiController::$validateCalls);
        $this->assertSame(['email'], TicketApiController::$createCalls, 'core create() did not get the email');
    }

    /** @return array<string, array{string}> */
    public static function formContentTypes(): array
    {
        return [
            'form-encoded' => ['application/x-www-form-urlencoded'],
            'form-encoded with charset' => ['application/x-www-form-urlencoded; charset=UTF-8'],
            'multipart' => ['multipart/form-data; boundary=----x'],
        ];
    }

    #[Test]
    #[DataProvider('formContentTypes')]
    public function formBodyIsStillReadFromPost(string $contentType): void
    {
        // PHP parses form bodies into $_POST
        $_SERVER['CONTENT_TYPE'] = $contentType;
        $_POST = [
            'subject' => 'Ticket from form body',
            'name' => 'Form Caller',
            'email' => 'form@example.com',
            'message' => 'Created through a form post',
        ];
        // php://input of a form-encoded request; empty for multipart
        $this->plugin->body = str_starts_with($contentType, 'multipart/') ? '' : http_build_query($_POST);

        $this->create('json');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from form body', $ticket->getSubject());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame([], TicketApiController::$validateCalls);
    }

    /** @return array<string, array{string, string}> */
    public static function bodiesSentAsForm(): array
    {
        return [
            'json' => ['json', json_encode([
                'subject' => 'Sent as form',
                'name' => 'Sample Client',
                'email' => 'client@example.com',
                'message' => 'Body',
                'departmentId' => 3,
            ])],
            'xml' => ['xml', '<?xml version="1.0"?><ticket>'
                . '<subject>Sent as form</subject><name>Sample Client</name>'
                . '<email>client@example.com</email><message>Body</message>'
                . '<departmentId>3</departmentId></ticket>'],
        ];
    }

    /**
     * A JSON or XML body sent with the form-encoded content type, as curl
     * does without -H and osTicket's own sample client
     * (scripts/api_ticket_create.php) does; osTicket's own create route reads
     * such a body by the URL format, and so does the plugin
     */
    #[Test]
    #[DataProvider('bodiesSentAsForm')]
    public function aBodySentAsFormIsReadInTheFormatOfTheUrl(string $format, string $body): void
    {
        Dept::$mockData[3] = new Dept(['id' => 3, 'name' => 'Billing']);
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $this->plugin->body = $body;
        // PHP's own form parsing of that body; none of it is request data
        parse_str($body, $_POST);

        $this->create($format);

        $ticket = $this->createdTicket();
        $this->assertSame('Sent as form', $ticket->getSubject());
        $this->assertSame('client@example.com', $ticket->getEmail());
        $this->assertSame(3, $ticket->getDeptId());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame(1, $this->plugin->reads, 'the body must be read once');
        $this->assertCount(1, TicketApiController::$validateCalls, 'core validation must run once');
        $this->assertSame(
            ['subject', 'name', 'email', 'message'],
            array_keys(TicketApiController::$validateCalls[0]['data'])
        );
    }

    #[Test]
    public function xmlBodyWithDepartmentAndParentCreatesASubticketInThatDepartment(): void
    {
        // XML values always arrive as strings.
        $this->giveKey(['can_create_tickets' => true, 'can_manage_subtickets' => true]);
        Dept::$mockData[3] = new Dept(['id' => 3, 'name' => 'Billing']);
        Ticket::$mockData[20] = new Ticket(['id' => 20, 'number' => '100020', 'dept_id' => 1]);
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        $this->plugin->body = '<?xml version="1.0"?><ticket>'
            . '<subject>XML subticket</subject><name>XML Caller</name>'
            . '<email>xml@example.com</email><message>Body</message>'
            . '<departmentId>3</departmentId><parentTicketNumber>100020</parentTicketNumber>'
            . '</ticket>';

        $this->create('xml');

        $ticket = $this->createdTicket([20]);
        $this->assertSame(3, $ticket->getDeptId());
        $this->assertSame(20, $ticket->getPid());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
    }
}
