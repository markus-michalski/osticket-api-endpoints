<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
require_once __DIR__ . '/../fixtures/RecordingControllerHandlers.php';

/**
 * ApiBootstrap with a fixed request body
 */
class FixedBodyApiBootstrap extends ApiBootstrap
{
    public function __construct(private string $body)
    {
        parent::__construct('json');
    }

    protected function readBody(): string
    {
        return $this->body;
    }
}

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
            'status 500' => [new Exception(self::DETAIL, 500)],
            'status 503' => [new Exception(self::DETAIL, 503)],
        ];
    }

    private function ticketFailingWith(Throwable $failure): Ticket
    {
        return new class(['id' => 10, 'number' => '100010'], $failure) extends Ticket {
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

        $this->assertSame($failure instanceof Error ? 500 : $failure->getCode(), $response['code']);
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
            'unprocessable' => [422],
            'not found' => [404],
            'forbidden' => [403],
        ];
    }

    #[Test]
    #[DataProvider('clientErrors')]
    public function clientErrorsKeepTheirStatusAndMessageAsJson(int $code): void
    {
        RecordingControllerHandlers::$failure = new Exception('Child already has a parent', $code);

        $response = $this->respond(fn() => (new RecordingControllerHandlers())->getTicket('100010', 'json'));

        $this->assertSame($code, $response['code']);
        $this->assertNotSame('500 Internal Server Error', $response['statusLine']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertSame('Child already has a parent', $this->jsonMessage($response));
    }

    /**
     * osTicket's Http::response() has no status text for every code (409 and
     * 501, for example) and sends those as 500. The message still reaches
     * the client.
     */
    #[Test]
    public function aStatusCodeWithoutTextInOsTicketIsSentAs500WithTheMessage(): void
    {
        RecordingControllerHandlers::$failure = new Exception('Subticket Manager plugin is not available', 501);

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

        $response = $this->respond(fn() => (new FixedBodyApiBootstrap($body))->parseJsonBody(required: true));

        $this->assertSame(400, $response['code']);
        $this->assertSame('JSON body must be an object or an array', $this->jsonMessage($response));
    }

    #[Test]
    public function parsesAJsonObjectBody(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';

        $data = (new FixedBodyApiBootstrap('{"childId":"100011"}'))->parseJsonBody(required: true);

        $this->assertSame(['childId' => '100011'], $data);
    }
}
