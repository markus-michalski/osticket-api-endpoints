<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Regression: POST /tickets.(xml|json) must parse the request body.
 *
 * The plugin's route replaces osTicket's own ^/tickets\.(xml|json|email)$
 * route, so it takes over POST /tickets.xml. The old handler only parsed a
 * JSON body (sniffed via Content-Type) and then let create() read $_POST, so
 * an XML body was never parsed and ticket creation via XML silently lost all
 * fields. The handler now parses every structured format through the
 * controller's getRequest($format), exactly as osTicket core does.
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
        // A real XML/JSON request body does not populate $_POST.
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/xml';

        API::$mockData['test-key'] = new API([
            'key' => 'test-key',
            'permissions' => ['can_create_tickets' => true],
        ]);

        $this->plugin = new ApiEndpointsPlugin();
    }

    protected function tearDown(): void
    {
        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        TicketApiController::$mockRequestBody = null;
        TicketApiController::$lastResponse = null;
        $_POST = [];
        unset($_SERVER['CONTENT_TYPE']);
    }

    /** @return array<string, mixed> The single created ticket's data. */
    private function createdTicket(): Ticket
    {
        $this->assertCount(1, Ticket::$mockData, 'exactly one ticket should be created');

        return array_values(Ticket::$mockData)[0];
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
    }
}
