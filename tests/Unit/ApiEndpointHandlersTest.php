<?php

declare(strict_types=1);

use ApiEndpoints\ApiEndpointHandlers;
use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Controllers\SubticketApiController;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnavailableException;
use ApiEndpoints\Http\ApiBootstrap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
require_once __DIR__ . '/../fixtures/RecordingControllerHandlers.php';

/**
 * The endpoint handlers behind the api dispatcher routes: request parsing,
 * response format and error responses.
 */
#[CoversClass(ApiEndpointHandlers::class)]
#[CoversClass(ApiBootstrap::class)]
class ApiEndpointHandlersTest extends TestCase
{
    private const DETAIL = 'mysqli_query(): table ost_x missing in /var/www/include/class.orm.php';

    private string $previousErrorLog;

    protected function setUp(): void
    {
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = [];
        Dept::$mockData = [];
        Http::reset();
        Http::$throwOnResponse = true;
        RecordingControllerHandlers::reset();
        $_POST = [];
        $_GET = [];
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_GET = [];
        unset($_SERVER['CONTENT_TYPE']);
        Http::reset();
        RecordingControllerHandlers::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    /**
     * Run a handler; the Http mock throws where osTicket would exit
     */
    private function respond(callable $handler): array
    {
        try {
            $handler();
            $this->fail('the handler sent no response');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        return Http::$lastResponse;
    }

    private function jsonMessage(array $response): ?string
    {
        return json_decode((string)$response['content'], true)['message'] ?? null;
    }

    public static function internalFailures(): array
    {
        return [
            'PHP error' => [new TypeError(self::DETAIL)],
            'exception with a status code' => [new Exception(self::DETAIL, 503)],
            'runtime failure' => [new RuntimeException(self::DETAIL)],
        ];
    }

    private function ticketFailingWith(Throwable $failure): Ticket
    {
        return new class (['id' => 10, 'number' => '100010'], $failure) extends Ticket {
            public function __construct(array $data, private Throwable $failure)
            {
                parent::__construct($data);
            }

            public function getDeptId()
            {
                throw $this->failure;
            }
        };
    }

    #[Test]
    #[DataProvider('internalFailures')]
    public function updateAnswersInternalFailuresGenerically(Throwable $failure): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'can_update_tickets' => true]);
        Dept::$mockData[1] = new Dept(['id' => 1, 'name' => 'Support']);
        Ticket::$mockDataByNumber['100010'] = $this->ticketFailingWith($failure);
        $_POST = ['departmentId' => 1];

        $response = $this->respond(fn() => (new ApiEndpointHandlers())->updateTicket('100010', 'json'));

        $this->assertSame(500, $response['code']);
        $this->assertSame('Internal server error', $this->jsonMessage($response));
    }

    #[Test]
    public function updateKeepsClientErrorMessages(): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'can_update_tickets' => true]);
        $_POST = ['departmentId' => 1];

        $response = $this->respond(fn() => (new ApiEndpointHandlers())->updateTicket('999999', 'json'));

        $this->assertSame(404, $response['code']);
        $this->assertSame('Ticket not found', $this->jsonMessage($response));
    }

    #[Test]
    public function updateWithoutBodyIsABadRequest(): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'can_update_tickets' => true]);

        $response = $this->respond(fn() => (new ApiEndpointHandlers())->updateTicket('100010', 'json'));

        $this->assertSame(400, $response['code']);
        $this->assertSame('No data provided', $this->jsonMessage($response));
    }

    #[Test]
    public function updateAnswersWithTheTicketNumberAsPlainText(): void
    {
        $_POST = ['priorityId' => '2'];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'json'));

        $this->assertSame(200, $response['code']);
        $this->assertSame('text/plain', $response['contentType']);
        $this->assertSame('100010', $response['content']);
        $this->assertSame([['update', ['100010', ['priorityId' => '2']]]], RecordingControllerHandlers::$calls);
    }

    public static function clientErrors(): array
    {
        return [
            'unprocessable' => [new ConflictException('Child already has a parent'), 422],
            'not found' => [new NotFoundException('Child already has a parent'), 404],
            'forbidden' => [new ForbiddenException('Child already has a parent'), 403],
        ];
    }

    #[Test]
    #[DataProvider('clientErrors')]
    public function clientErrorsKeepTheirStatusAndMessageAsJson(Throwable $failure, int $code): void
    {
        RecordingControllerHandlers::$failure = $failure;

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->getTicket('100010', 'json'));

        $this->assertSame($code, $response['code']);
        $this->assertNotSame('500 Internal Server Error', $response['statusLine']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertSame('Child already has a parent', $this->jsonMessage($response));
    }

    /**
     * A missing Subticket plugin is a server-side state the client should
     * know about: 500 with the plugin's message.
     */
    #[Test]
    public function aMissingSubticketPluginIsSentAs500WithTheMessage(): void
    {
        RecordingControllerHandlers::$failure = new UnavailableException('Subticket Manager plugin is not available');

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->listSubtickets('100010', 'json'));

        $this->assertSame('500 Internal Server Error', $response['statusLine']);
        $this->assertSame('Subticket Manager plugin is not available', $this->jsonMessage($response));
    }

    #[Test]
    public function searchPassesQueryParametersOverTheDefaults(): void
    {
        $_GET = ['query' => '  printer ', 'limit' => '5', 'status' => ''];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->searchTickets());

        $this->assertSame(200, $response['code']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertSame([['searchTickets', [[
            'limit' => '5',
            'offset' => 0,
            'sort' => 'created',
            'email' => null,
            'query' => 'printer',
        ]]]], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function answersInXmlWhenTheRouteAsksForIt(): void
    {
        RecordingControllerHandlers::$result = [['id' => 1, 'name' => 'Open']];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->getTicketStatuses('xml'));

        $this->assertSame(200, $response['code']);
        $this->assertSame('application/xml', $response['contentType'], (string)$response['content']);
        $this->assertStringContainsString('<name>Open</name>', (string)$response['content']);
    }

    #[Test]
    public function dataThatCannotBeEncodedIsAnInternalError(): void
    {
        RecordingControllerHandlers::$result = ['name' => "invalid \xB1 utf-8"];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->getTicketStatuses('json'));

        $this->assertSame(500, $response['code']);
        $this->assertSame('Internal server error', $this->jsonMessage($response));
    }

    #[Test]
    public function passesTheAttachmentIdAsInteger(): void
    {
        $this->respond(fn() => (new RecordingControllerHandlers())->downloadAttachment('42', 'json'));

        $this->assertSame([['downloadAttachment', [42]]], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function deleteAnswersWithTheDeletedTicketNumber(): void
    {
        $response = $this->respond(fn() => (new RecordingControllerHandlers())->deleteTicket('100010', 'json'));

        $this->assertSame(200, $response['code']);
        $this->assertSame('text/plain', $response['contentType']);
        $this->assertSame('100010', $response['content']);
    }

    #[Test]
    public function linkingASubticketReadsTheChildFromTheBody(): void
    {
        $_POST = ['childId' => '100011'];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'json'));

        $this->assertSame(200, $response['code']);
        $this->assertSame([['createLink', ['100010', '100011']]], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function linkingASubticketWithoutChildIsABadRequest(): void
    {
        $_POST = ['other' => 'x'];

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'json'));

        $this->assertSame(400, $response['code']);
        $this->assertSame('Missing childId in request body', $this->jsonMessage($response));
        $this->assertSame([], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function wrongMethodIsAnsweredWith405AndTheAllowedMethods(): void
    {
        $response = $this->respond(fn() => (new ApiEndpointHandlers())->methodNotAllowed(['GET', 'POST']));

        $this->assertSame(405, $response['code']);
        $this->assertSame('405 Method Not Allowed', $response['statusLine']);
        $this->assertSame('Method Not Allowed. Use GET, POST', $this->jsonMessage($response));
    }

    #[Test]
    public function createsTheRealControllers(): void
    {
        $handlers = new ApiEndpointHandlers();
        $ticket = new ReflectionMethod($handlers, 'ticketController');
        $subticket = new ReflectionMethod($handlers, 'subticketController');

        $this->assertInstanceOf(ExtendedTicketApiController::class, $ticket->invoke($handlers));
        $this->assertInstanceOf(SubticketApiController::class, $subticket->invoke($handlers));
    }

    public static function jsonBodiesThatAreNoObject(): array
    {
        return [
            'number' => ['123'],
            'string' => ['"x"'],
            'boolean' => ['true'],
        ];
    }

    #[Test]
    #[DataProvider('jsonBodiesThatAreNoObject')]
    public function aJsonBodyThatIsNoObjectIsABadRequest(string $body): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        RecordingControllerHandlers::$body = $body;

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'json'));

        $this->assertSame(400, $response['code']);
        $this->assertSame('JSON body must be an object or an array', $this->jsonMessage($response));
        $this->assertSame([], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function readsAJsonBody(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        RecordingControllerHandlers::$body = '{"childId":"100011"}';

        $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'json'));

        $this->assertSame([['createLink', ['100010', '100011']]], RecordingControllerHandlers::$calls);
    }

    /**
     * The body format follows the URL extension, as on osTicket's own
     * routes: an XML route reads an XML body.
     */
    #[Test]
    public function readsAnXmlBodyOnAnXmlRoute(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        RecordingControllerHandlers::$body = '<?xml version="1.0"?><ticket><priorityId>2</priorityId></ticket>';

        $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'xml'));

        $this->assertSame([['update', ['100010', ['priorityId' => '2']]]], RecordingControllerHandlers::$calls);
    }

    /**
     * What curl sends for a body without a content type: update and link
     * read it in the format of the URL, as ticket creation does
     */
    #[Test]
    public function readsAJsonBodySentAsFormOnUpdateAndLink(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        RecordingControllerHandlers::$body = '{"priorityId":"2"}';
        parse_str(RecordingControllerHandlers::$body, $_POST);
        $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'json'));

        RecordingControllerHandlers::$body = '{"childId":"100011"}';
        parse_str(RecordingControllerHandlers::$body, $_POST);
        $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'json'));

        $this->assertSame([
            ['update', ['100010', ['priorityId' => '2']]],
            ['createLink', ['100010', '100011']],
        ], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function readsAnXmlBodySentAsFormOnUpdateAndLink(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        RecordingControllerHandlers::$body = '<ticket><priorityId>2</priorityId></ticket>';
        parse_str(RecordingControllerHandlers::$body, $_POST);
        $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'xml'));

        RecordingControllerHandlers::$body = '<ticket><childId>100011</childId></ticket>';
        parse_str(RecordingControllerHandlers::$body, $_POST);
        $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'xml'));

        $this->assertSame([
            ['update', ['100010', ['priorityId' => '2']]],
            ['createLink', ['100010', '100011']],
        ], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function readsFormFieldsOfAPatchRequest(): void
    {
        // PHP leaves $_POST empty for PATCH and PUT
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        RecordingControllerHandlers::$body = 'priorityId=2';

        $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'json'));

        $this->assertSame([['update', ['100010', ['priorityId' => '2']]]], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function readsAnXmlBodyWithAnyRootElement(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        RecordingControllerHandlers::$body = '<update><priorityId>2</priorityId></update>';
        $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'xml'));

        RecordingControllerHandlers::$body = '<request><childId>100011</childId></request>';
        $this->respond(fn() => (new RecordingControllerHandlers())->linkSubticket('100010', 'xml'));

        $this->assertSame([
            ['update', ['100010', ['priorityId' => '2']]],
            ['createLink', ['100010', '100011']],
        ], RecordingControllerHandlers::$calls);
    }

    #[Test]
    public function aBodyErrorOnAnXmlRouteIsAnsweredInXml(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        RecordingControllerHandlers::$body = '<ticket><unclosed></ticket>';

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->updateTicket('100010', 'xml'));

        $this->assertSame(400, $response['code']);
        $this->assertSame('application/xml', $response['contentType']);
        $this->assertSame([], RecordingControllerHandlers::$calls);
    }
}
