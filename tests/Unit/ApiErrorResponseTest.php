<?php

declare(strict_types=1);

use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\UnauthorizedException;
use ApiEndpoints\Exceptions\UnavailableException;
use ApiEndpoints\Exceptions\ValidationException;
use ApiEndpoints\Http\ApiBootstrap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/Http/ApiBootstrap.php';

/**
 * One error renderer: the status comes from the exception class, the body
 * from the requested format.
 */
#[CoversClass(ApiBootstrap::class)]
#[CoversClass(ApiException::class)]
class ApiErrorResponseTest extends TestCase
{
    private const DETAIL = 'mysqli_query(): table ost_x missing in /var/www/include/class.orm.php';

    private string $previousErrorLog;

    protected function setUp(): void
    {
        Http::reset();
        Http::$throwOnResponse = true;
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        Http::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    private function render(Throwable $e, string $format): array
    {
        try {
            ApiBootstrap::forFormat($format)->handleException($e);
        } catch (RuntimeException $sent) {
            // Http mock throws instead of exiting
        }

        return Http::$lastResponse;
    }

    public static function typedErrors(): array
    {
        return [
            'validation' => [new ValidationException('Invalid format'), 400, 'Invalid format'],
            'unauthorized' => [new UnauthorizedException('Valid API key required'), 401, 'Valid API key required'],
            'forbidden' => [new ForbiddenException('API key not authorized to delete tickets'), 403, 'API key not authorized to delete tickets'],
            'not found' => [new NotFoundException('Ticket not found'), 404, 'Ticket not found'],
            'conflict' => [new ConflictException('Subticket relationship already exists'), 422, 'Subticket relationship already exists'],
            'plugin missing' => [new UnavailableException('Subticket plugin not available or not active'), 500, 'Subticket plugin not available or not active'],
            'other status' => [new ApiException('Unsupported data format', 415), 415, 'Unsupported data format'],
            'internal' => [new ApiException(self::DETAIL, 500), 500, 'Internal server error'],
        ];
    }

    #[Test]
    #[DataProvider('typedErrors')]
    public function typedErrorsKeepTheirStatus(Throwable $e, int $status, string $message): void
    {
        $this->assertSame([$status, $message], ApiBootstrap::publicError($e));
    }

    public static function untypedErrors(): array
    {
        return [
            'PHP error' => [new TypeError(self::DETAIL)],
            'exception without status' => [new RuntimeException(self::DETAIL)],
            'exception with an HTTP-like code' => [new Exception(self::DETAIL, 404)],
        ];
    }

    #[Test]
    #[DataProvider('untypedErrors')]
    public function untypedErrorsAreInternalErrors(Throwable $e): void
    {
        $this->assertSame([500, 'Internal server error'], ApiBootstrap::publicError($e));
    }

    #[Test]
    public function jsonErrorBody(): void
    {
        $response = $this->render(new NotFoundException('Ticket not found'), 'json');

        $this->assertSame(404, $response['code']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertSame('{"error":true,"message":"Ticket not found"}', $response['content']);
    }

    #[Test]
    public function xmlErrorBody(): void
    {
        $response = $this->render(new ForbiddenException('API key not authorized to read tickets'), 'xml');

        $this->assertSame(403, $response['code']);
        $this->assertSame('application/xml', $response['contentType']);
        $xml = simplexml_load_string((string)$response['content']);
        $this->assertSame('response', $xml->getName());
        $this->assertSame('true', (string)$xml->error);
        $this->assertSame('API key not authorized to read tickets', (string)$xml->message);
    }

    #[Test]
    public function emailRequestsGetAPlainTextError(): void
    {
        $response = $this->render(new ValidationException('Invalid format'), 'email');

        $this->assertSame(400, $response['code']);
        $this->assertSame('text/plain', $response['contentType']);
        $this->assertSame('Invalid format', $response['content']);
    }

    #[Test]
    public function aMessageXmlCannotCarryIsStillSentAsXml(): void
    {
        $response = $this->render(new ValidationException("bad \xB1 byte \x01"), 'xml');

        $this->assertSame(400, $response['code']);
        $this->assertSame('application/xml', $response['contentType']);
        $this->assertNotFalse(simplexml_load_string((string)$response['content']));
    }

    #[Test]
    public function aMessageJsonCannotEncodeIsStillSentAsJson(): void
    {
        $response = $this->render(new ValidationException("bad \xB1 byte"), 'json');

        $this->assertSame(400, $response['code']);
        $this->assertSame('application/json', $response['contentType']);
        $this->assertIsArray(json_decode((string)$response['content'], true));
    }

    #[Test]
    public function internalErrorDetailsAreNotSent(): void
    {
        $response = $this->render(new TypeError(self::DETAIL), 'xml');

        $this->assertSame(500, $response['code']);
        $this->assertStringNotContainsString('mysqli', (string)$response['content']);
        $this->assertStringContainsString('<message>Internal server error</message>', (string)$response['content']);
    }
}
