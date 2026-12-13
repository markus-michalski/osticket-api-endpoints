<?php

declare(strict_types=1);

use ApiEndpoints\ApiEndpointHandlers;
use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Enums\Permission;
use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\UnauthorizedException;
use ApiEndpoints\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

/**
 * 401 for a missing or invalid key, 403 for a valid key without the
 * permission, on every endpoint and in the requested format.
 */
#[CoversClass(ExtendedTicketApiController::class)]
#[CoversClass(ApiEndpointHandlers::class)]
#[CoversClass(ApiEndpointsPlugin::class)]
class ApiAuthorizationStatusTest extends TestCase
{
    private string $previousErrorLog;

    protected function setUp(): void
    {
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = [];
        Http::reset();
        Http::$throwOnResponse = true;
        TicketApiController::$onErrorCalls = [];
        $_POST = [];
        $_GET = [];
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        ApiEndpointsPlugin::$cached_config = ['enabled' => true, 'require_markdown_plugin' => false];
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        API::$mockData = [];
        Http::reset();
        $_POST = [];
        $_GET = [];
        unset($_SERVER['CONTENT_TYPE']);
        ApiEndpointsPlugin::$cached_config = null;
        ini_set('error_log', $this->previousErrorLog);
    }

    private function respond(callable $handler): array
    {
        try {
            $handler();
            $this->fail('no response was sent');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        return Http::$lastResponse;
    }

    private function keyWithout(string $column): void
    {
        $permissions = array_fill_keys(Permission::columnNames(), true);
        $permissions[$column] = false;
        // search and stats also accept the read permission
        $fallback = Permission::from($column)->fallback();
        if ($fallback !== null) {
            $permissions[$fallback->value] = false;
        }
        API::$mockData['test-key'] = new API(['key' => 'test-key'] + $permissions);
    }

    public static function endpoints(): array
    {
        $number = '100010';
        return [
            'get' => ['can_read_tickets', fn(ApiEndpointHandlers $h) => $h->getTicket($number, 'json')],
            'attachment' => ['can_read_tickets', fn(ApiEndpointHandlers $h) => $h->downloadAttachment('7', 'json')],
            'search' => ['can_search_tickets', fn(ApiEndpointHandlers $h) => $h->searchTickets('json')],
            'delete' => ['can_delete_tickets', fn(ApiEndpointHandlers $h) => $h->deleteTicket($number, 'json')],
            'stats' => ['can_read_stats', fn(ApiEndpointHandlers $h) => $h->getTicketStats('json')],
            'statuses' => ['can_read_stats', fn(ApiEndpointHandlers $h) => $h->getTicketStatuses('json')],
            'update' => ['can_update_tickets', function (ApiEndpointHandlers $h) use ($number) {
                $_POST = ['priorityId' => '2'];
                $h->updateTicket($number, 'json');
            }],
            'subtickets' => ['can_manage_subtickets', fn(ApiEndpointHandlers $h) => $h->listSubtickets($number, 'json')],
        ];
    }

    #[Test]
    #[DataProvider('endpoints')]
    public function aValidKeyWithoutThePermissionGets403(string $column, callable $call): void
    {
        $this->keyWithout($column);

        $response = $this->respond(fn() => $call(new ApiEndpointHandlers()));

        $this->assertSame(403, $response['code'], (string)$response['content']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertStringContainsString('not authorized', (string)$response['content']);
    }

    #[Test]
    #[DataProvider('endpoints')]
    public function aMissingKeyGets401(string $column, callable $call): void
    {
        $response = $this->respond(fn() => $call(new ApiEndpointHandlers()));

        $this->assertSame(401, $response['code'], (string)$response['content']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertSame('Valid API key required', json_decode((string)$response['content'], true)['message']);
    }

    #[Test]
    public function a401OfAnXmlRouteIsXml(): void
    {
        $response = $this->respond(fn() => (new ApiEndpointHandlers())->getTicket('100010', 'xml'));

        $this->assertSame(401, $response['code']);
        $this->assertSame('application/xml', $response['contentType']);
        $this->assertStringContainsString('<message>Valid API key required</message>', (string)$response['content']);
    }

    #[Test]
    public function createWithoutTheCreatePermissionGets403(): void
    {
        $this->keyWithout('can_create_tickets');

        $response = $this->respond(fn() => (new ApiEndpointsPlugin())->handleTicketCreation('json'));

        $this->assertSame(403, $response['code']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertCount(0, Ticket::$mockData);
    }

    #[Test]
    public function createWithoutKeyGets401InTheRequestedFormat(): void
    {
        $response = $this->respond(fn() => (new ApiEndpointsPlugin())->handleTicketCreation('xml'));

        $this->assertSame(401, $response['code']);
        $this->assertSame('application/xml', $response['contentType']);
        $this->assertCount(0, Ticket::$mockData);
    }

    /**
     * A request through the routes the plugin registers, with its real
     * handlers
     */
    private function request(string $method, string $path): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $dispatcher = patterns('');
        (new ApiEndpointsPlugin())->onApiRequest($dispatcher);

        try {
            return $this->respond(fn() => $dispatcher->resolve($path));
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
    }

    public static function updatesWithoutKey(): array
    {
        return [
            'PATCH json' => ['PATCH', '/tickets/100010.json', 'application/json'],
            'PATCH xml' => ['PATCH', '/tickets/100010.xml', 'application/xml'],
            'PUT json' => ['PUT', '/tickets/100010.json', 'application/json'],
            'PUT xml' => ['PUT', '/tickets/100010.xml', 'application/xml'],
        ];
    }

    #[Test]
    #[DataProvider('updatesWithoutKey')]
    public function anUpdateRouteWithoutKeyGets401InTheFormatOfTheUrl(string $method, string $path, string $contentType): void
    {
        $_POST = ['priorityId' => '2'];

        $response = $this->request($method, $path);

        $this->assertSame(401, $response['code'], (string)$response['content']);
        $this->assertSame($contentType, $response['contentType']);
        $this->assertStringContainsString('Valid API key required', (string)$response['content']);
    }

    /**
     * POST /tickets.email is the plugin's create route too; its errors are
     * plain text, like osTicket's
     */
    #[Test]
    public function theEmailCreateRouteWithoutKeyGets401AsPlainText(): void
    {
        $response = $this->request('POST', '/tickets.email');

        $this->assertSame(401, $response['code']);
        $this->assertSame('text/plain', $response['contentType']);
        $this->assertSame('Valid API key required', (string)$response['content']);
        $this->assertCount(0, Ticket::$mockData);
    }

    public static function coreErrors(): array
    {
        return [
            '401' => [401, UnauthorizedException::class],
            '400' => [400, ValidationException::class],
            '415' => [415, ApiException::class],
        ];
    }

    /**
     * osTicket's own checks (API key, request body) report through exerr(),
     * which would answer in plain text and exit. The controller logs them as
     * core does and throws instead, so the plugin's renderer answers.
     */
    #[Test]
    #[DataProvider('coreErrors')]
    public function coreErrorsAreThrownAndStillLogged(int $code, string $class): void
    {
        $controller = new ExtendedTicketApiController(null);

        try {
            $controller->exerr($code, 'core says no');
            $this->fail('exerr() returned');
        } catch (ApiException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($code, $e->getCode());
            $this->assertSame('core says no', $e->getMessage());
        }

        $this->assertSame([[$code, 'core says no', null, true]], TicketApiController::$onErrorCalls);
    }
}
