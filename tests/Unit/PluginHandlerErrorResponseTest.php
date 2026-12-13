<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The ticket create route of the plugin answers internal errors with a
 * generic message, like the other endpoints do.
 */
#[CoversClass(ApiEndpointsPlugin::class)]
#[CoversClass(ApiBootstrap::class)]
class PluginHandlerErrorResponseTest extends TestCase
{
    private const DETAIL = 'mysqli_query(): table ost_x missing in /var/www/include/class.orm.php';

    private string $previousErrorLog;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = [];
        Dept::$mockData = [];
        Http::reset();
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        // keep logged details out of the test output
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        $_POST = [];
        Http::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    public static function internalFailures(): array
    {
        return [
            'PHP error' => [new TypeError(self::DETAIL)],
            'status 500' => [new Exception(self::DETAIL, 500)],
            'status 503' => [new Exception(self::DETAIL, 503)],
        ];
    }

    private function departmentFailingWith(Throwable $failure): Dept
    {
        return new class(['id' => 5, 'name' => 'Broken'], $failure) extends Dept {
            public function __construct(array $data, private Throwable $failure)
            {
                parent::__construct($data);
            }

            public function isActive()
            {
                throw $this->failure;
            }
        };
    }

    private function assertGenericResponse(Throwable $failure): void
    {
        $expectedCode = $failure instanceof Error ? 500 : $failure->getCode();

        $this->assertNotNull(Http::$lastResponse, 'no response was sent');
        $this->assertSame($expectedCode, Http::$lastResponse['code']);
        $this->assertSame('Internal server error', Http::$lastResponse['content']);
    }

    #[Test]
    #[DataProvider('internalFailures')]
    public function createAnswersInternalFailuresGenerically(Throwable $failure): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'permissions' => ['can_create_tickets' => true]]);
        Dept::$mockData[5] = $this->departmentFailingWith($failure);
        $_POST = ['subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm', 'departmentId' => 5];

        (new ApiEndpointsPlugin())->handleTicketCreation('json');

        $this->assertGenericResponse($failure);
    }

    #[Test]
    public function createKeepsClientErrorMessages(): void
    {
        API::$mockData['test-key'] = new API(['key' => 'test-key', 'permissions' => ['can_create_tickets' => true]]);
        $_POST = ['subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm', 'departmentId' => 99];

        (new ApiEndpointsPlugin())->handleTicketCreation('json');

        $this->assertSame(400, Http::$lastResponse['code']);
        $this->assertSame('Department not found', Http::$lastResponse['content']);
    }
}
