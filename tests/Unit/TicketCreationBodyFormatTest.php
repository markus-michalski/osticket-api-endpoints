<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How POST /tickets.(xml|json|email) reads the request body.
 *
 * The plugin's route replaces osTicket's own ^/tickets\.(xml|json|email)$
 * route, so it takes over POST /tickets.xml. The handler parses JSON and XML
 * bodies through the controller's getRequest($format) with core validation
 * switched off, runs core validation on the core fields only after its own
 * checks have passed, leaves email bodies to the core create() path and
 * keeps reading form-encoded and multipart bodies from $_POST.
 */
#[CoversClass(ApiEndpointsPlugin::class)]
class TicketCreationBodyFormatTest extends TestCase
{
    private ApiEndpointsPlugin $plugin;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        Dept::$mockData = [];
        Http::reset();
        TicketApiController::$mockRequestBody = null;
        TicketApiController::$lastResponse = null;
        TicketApiController::resetCalls();
        // A real XML/JSON request body does not populate $_POST.
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/xml';

        $this->giveKey(['can_create_tickets' => true]);

        $this->plugin = new ApiEndpointsPlugin();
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
        // What osTicket's XML parser would hand back for the request body.
        TicketApiController::$mockRequestBody = [
            'subject' => 'Ticket from XML body',
            'name' => 'XML Caller',
            'email' => 'xml@example.com',
            'message' => 'Created through POST /tickets.xml',
        ];

        $this->plugin->handleTicketCreation('xml');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from XML body', $ticket->getSubject());
        $this->assertSame('XML Caller', $ticket->getName());
        $this->assertSame('xml@example.com', $ticket->getEmail());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame(
            [['format' => 'xml', 'validate' => false]],
            TicketApiController::$getRequestCalls,
            'the body must be parsed as XML, without core validation'
        );
    }

    #[Test]
    public function jsonBodyStillCreatesTheTicket(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        TicketApiController::$mockRequestBody = [
            'subject' => 'Ticket from JSON body',
            'name' => 'JSON Caller',
            'email' => 'json@example.com',
            'message' => 'Created through POST /tickets.json',
        ];

        $this->plugin->handleTicketCreation('json');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from JSON body', $ticket->getSubject());
        $this->assertSame('JSON Caller', $ticket->getName());
        $this->assertSame('json@example.com', $ticket->getEmail());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame(
            [['format' => 'json', 'validate' => false]],
            TicketApiController::$getRequestCalls,
            'the body must be parsed as JSON, without core validation'
        );
    }

    #[Test]
    public function coreValidationNeverSeesThePluginKeys(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        Dept::$mockData[3] = new Dept(['id' => 3, 'name' => 'Billing']);
        TicketApiController::$mockRequestBody = [
            'subject' => 'With plugin keys',
            'name' => 'Caller',
            'email' => 'caller@example.com',
            'message' => 'Body',
            'departmentId' => 3,
            'format' => 'html',
            'note' => 'Internal',
            'noteTitle' => 'Title',
            'noteFormat' => 'text',
        ];

        $this->plugin->handleTicketCreation('json');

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
        TicketApiController::$mockRequestBody = [
            'subject' => 'Unknown department',
            'name' => 'Caller',
            'email' => 'caller@example.com',
            'message' => 'Body',
            'departmentId' => 999,
            'attachments' => [['name' => 'a.txt', 'type' => 'text/plain', 'data' => 'eA==', 'encoding' => 'base64']],
        ];

        $this->plugin->handleTicketCreation('json');

        $this->assertSame(400, Http::$lastResponse['code']);
        $this->assertSame([], TicketApiController::$validateCalls);
        $this->assertSame([], $this->createdTickets());
    }

    #[Test]
    public function emailBodyIsLeftToTheCoreCreatePath(): void
    {
        // The core create('email') path must still be able to read
        // php://input, so the plugin must not parse the body first.
        $_SERVER['CONTENT_TYPE'] = 'message/rfc822';
        TicketApiController::$mockRequestBody = ['subject' => 'must not be parsed by the plugin'];

        $this->plugin->handleTicketCreation('email');

        $this->assertSame([], TicketApiController::$getRequestCalls, 'the plugin read the email body');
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
        // PHP parses form bodies into $_POST; php://input holds no JSON/XML.
        $_SERVER['CONTENT_TYPE'] = $contentType;
        $_POST = [
            'subject' => 'Ticket from form body',
            'name' => 'Form Caller',
            'email' => 'form@example.com',
            'message' => 'Created through a form post',
        ];
        TicketApiController::$mockRequestBody = ['subject' => 'must not be parsed'];

        $this->plugin->handleTicketCreation('json');

        $ticket = $this->createdTicket();
        $this->assertSame('Ticket from form body', $ticket->getSubject());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
        $this->assertSame([], TicketApiController::$getRequestCalls);
        $this->assertSame([], TicketApiController::$validateCalls);
    }

    #[Test]
    public function xmlBodyWithDepartmentAndParentCreatesASubticketInThatDepartment(): void
    {
        // XML values always arrive as strings.
        $this->giveKey(['can_create_tickets' => true, 'can_manage_subtickets' => true]);
        Dept::$mockData[3] = new Dept(['id' => 3, 'name' => 'Billing']);
        Ticket::$mockData[20] = new Ticket(['id' => 20, 'number' => '100020', 'dept_id' => 1]);
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        TicketApiController::$mockRequestBody = [
            'subject' => 'XML subticket',
            'name' => 'XML Caller',
            'email' => 'xml@example.com',
            'message' => 'Body',
            'departmentId' => '3',
            'parentTicketNumber' => '100020',
        ];

        $this->plugin->handleTicketCreation('xml');

        $ticket = $this->createdTicket([20]);
        $this->assertSame(3, $ticket->getDeptId());
        $this->assertSame(20, $ticket->getPid());
        $this->assertSame(201, TicketApiController::$lastResponse['code']);
    }
}
