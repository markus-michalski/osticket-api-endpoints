<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnavailableException;
use ApiEndpoints\Http\ApiBootstrap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/Http/ApiBootstrap.php';

/**
 * Error responses carry plain, generic messages for internal errors and
 * reject malformed query parameters with 400.
 */
#[CoversClass(ApiBootstrap::class)]
#[CoversClass(ExtendedTicketApiController::class)]
class ErrorResponseSanitizingTest extends TestCase
{
    private string $previousErrorLog;

    protected function setUp(): void
    {
        Http::reset();
        Http::$throwOnResponse = true;
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        API::$mockData = ['test-key' => new API(['key' => 'test-key', 'can_search_tickets' => true])];
        // keep logged details out of the test output
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        Http::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    /** @return array{code:int, message:string} */
    private function respond(callable $callback): array
    {
        $bootstrap = new ApiBootstrap();
        try {
            $bootstrap->execute($callback);
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }
        $body = json_decode((string)Http::$lastResponse['content'], true);

        return ['code' => Http::$lastResponse['code'], 'message' => $body['message'] ?? ''];
    }

    public static function arrayParameters(): array
    {
        return [
            'sort' => ['sort'],
            'query' => ['query'],
            'status' => ['status'],
            'department' => ['department'],
            'email' => ['email'],
            'limit' => ['limit'],
            'offset' => ['offset'],
        ];
    }

    #[Test]
    #[DataProvider('arrayParameters')]
    public function arrayValueForSearchParameterIsRejected(string $name): void
    {
        $r = $this->respond(fn() => (new ExtendedTicketApiController())->searchTickets([$name => ['x']]));

        $this->assertSame(400, $r['code']);
        $this->assertSame("Invalid value for parameter '$name'", $r['message']);
    }

    #[Test]
    public function phpErrorIsAnsweredWithGenericMessage(): void
    {
        $r = $this->respond(function () {
            throw new TypeError('strlen(): Argument #1 must be of type string, called in /var/www/x.php on line 1');
        });

        $this->assertSame(500, $r['code']);
        $this->assertSame('Internal server error', $r['message']);
    }

    #[Test]
    public function internalServerErrorMessageIsReplaced(): void
    {
        $r = $this->respond(function () {
            throw new Exception('Failed to delete ticket: SQLSTATE[42S02] table ost_x missing', 500);
        });

        $this->assertSame(500, $r['code']);
        $this->assertSame('Internal server error', $r['message']);
    }

    #[Test]
    public function aStatusCodeOfAnUntypedExceptionIsNotTrusted(): void
    {
        $r = $this->respond(function () {
            throw new Exception('Upstream at 10.0.0.5 unreachable', 503);
        });

        $this->assertSame(500, $r['code']);
        $this->assertSame('Internal server error', $r['message']);
    }

    #[Test]
    public function aMissingSubticketPluginKeepsItsMessage(): void
    {
        $r = $this->respond(function () {
            throw new UnavailableException('Subticket plugin not available or not active');
        });

        $this->assertSame(500, $r['code']);
        $this->assertSame('Subticket plugin not available or not active', $r['message']);
    }

    #[Test]
    public function exceptionWithoutHttpCodeIsAnInternalError(): void
    {
        $r = $this->respond(function () {
            throw new Exception('mysqli error in /var/www/include/mysqli.php', 0);
        });

        $this->assertSame(500, $r['code']);
        $this->assertSame('Internal server error', $r['message']);
    }

    #[Test]
    public function clientErrorKeepsItsMessage(): void
    {
        $r = $this->respond(function () {
            throw new NotFoundException('Ticket not found');
        });

        $this->assertSame(404, $r['code']);
        $this->assertSame('Ticket not found', $r['message']);
    }
}
