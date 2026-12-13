<?php

declare(strict_types=1);

use ApiEndpoints\ApiRequestParser;
use ApiEndpoints\Exceptions\ApiException;
use ApiEndpoints\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/ApiRequestParser.php';

/**
 * The one request body parser of ticket create, update and subticket link.
 */
#[CoversClass(ApiRequestParser::class)]
class ApiRequestParserTest extends TestCase
{
    protected function setUp(): void
    {
        $_POST = [];
        $_SERVER['CONTENT_TYPE'] = 'application/json';
    }

    protected function tearDown(): void
    {
        $_POST = [];
        unset($_SERVER['CONTENT_TYPE']);
    }

    private function parser(string $body): ApiRequestParser
    {
        return new ApiRequestParser(fn() => $body);
    }

    private function assertRejected(string $message, callable $parse): void
    {
        try {
            $parse();
            $this->fail('the body was accepted');
        } catch (ValidationException $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertStringStartsWith($message, $e->getMessage());
        }
    }

    #[Test]
    public function formBodiesComeFromPost(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded; charset=UTF-8';
        $_POST = ['childId' => '100011'];

        $this->assertSame(['childId' => '100011'], $this->parser('ignored')->parse('json'));
    }

    #[Test]
    public function multipartBodiesComeFromPost(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=x';
        $_POST = ['note' => 'Hi'];

        $this->assertSame(['note' => 'Hi'], $this->parser('')->parse('xml'));
    }

    #[Test]
    public function anEmptyFormIsABadRequestWhenDataIsRequired(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

        $this->assertRejected('No data provided', fn() => $this->parser('')->parse('json'));
        $this->assertSame([], $this->parser('')->parse('json', required: false));
    }

    #[Test]
    public function parsesAJsonObject(): void
    {
        $this->assertSame(['childId' => '100011'], $this->parser('{"childId":"100011"}')->parse('json'));
    }

    #[Test]
    public function theUrlFormatDecidesAndNotTheContentType(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'text/plain';

        $this->assertSame(['a' => 1], $this->parser('{"a":1}')->parse('json'));
    }

    #[Test]
    public function invalidJsonIsABadRequest(): void
    {
        $this->assertRejected('Invalid JSON', fn() => $this->parser('{"a":')->parse('json'));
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
        $this->assertRejected('JSON body must be an object or an array', fn() => $this->parser($body)->parse('json'));
    }

    #[Test]
    public function anEmptyBodyIsABadRequestWhenDataIsRequired(): void
    {
        $this->assertRejected('No data provided', fn() => $this->parser('')->parse('json'));
        $this->assertRejected('No data provided', fn() => $this->parser('{}')->parse('json'));
        $this->assertSame([], $this->parser('')->parse('json', required: false));
    }

    #[Test]
    public function jsonAttachmentsGetOsTicketsFixup(): void
    {
        $body = '{"note":"x","attachments":[{"a.txt":"data:text/plain;base64,SGVsbG8="}]}';

        $data = $this->parser($body)->parse('json');

        $this->assertSame([['data' => 'Hello', 'type' => 'text/plain', 'name' => 'a.txt']], $data['attachments']);
    }

    #[Test]
    public function attachmentsOsTicketCannotReadAreABadRequest(): void
    {
        $this->assertRejected(
            'Request body could not be parsed',
            fn() => $this->parser('{"attachments":["not-an-object"]}')->parse('json')
        );
    }

    #[Test]
    public function parsesXmlWithOsTicketsParser(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';

        $data = $this->parser('<?xml version="1.0"?><ticket><childId>100011</childId></ticket>')->parse('xml');

        $this->assertSame(['childId' => '100011'], $data);
    }

    /**
     * osTicket's parser unwraps only a <ticket> root; ticket creation keeps
     * that, the other routes accept any root element
     */
    #[Test]
    public function anyXmlRootIsUnwrappedOnlyWhenAskedFor(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/xml';
        $body = '<?xml version="1.0"?><request><childId>100011</childId></request>';

        $this->assertSame(['request' => ['childId' => '100011']], $this->parser($body)->parse('xml'));
        $this->assertSame(['childId' => '100011'], $this->parser($body)->parse('xml', anyXmlRoot: true));
        $this->assertSame(
            ['childId' => '100011'],
            $this->parser('<ticket><childId>100011</childId></ticket>')->parse('xml', anyXmlRoot: true)
        );
    }

    #[Test]
    public function aJsonBodyIsNeverUnwrapped(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';

        $this->assertSame(
            ['update' => ['note' => 'x']],
            $this->parser('{"update":{"note":"x"}}')->parse('json', anyXmlRoot: true)
        );
    }

    #[Test]
    public function invalidXmlIsABadRequest(): void
    {
        $this->assertRejected('XML error', fn() => $this->parser('<ticket><a></ticket>')->parse('xml'));
    }

    #[Test]
    public function otherFormatsAreUnsupported(): void
    {
        try {
            $this->parser('x')->parse('email');
            $this->fail('email was parsed');
        } catch (ApiException $e) {
            $this->assertSame(415, $e->getCode());
        }
    }

    /**
     * A missing XML extension is a fault of the server, not of the request:
     * 500, with a message the client may read
     */
    #[Test]
    public function aMissingXmlExtensionIsAServerError(): void
    {
        $parser = new class(fn(): string => '<ticket><a>1</a></ticket>') extends ApiRequestParser {
            protected function xmlSupported(): bool
            {
                return false;
            }
        };

        try {
            $parser->parse('xml');
            $this->fail('the XML body was parsed');
        } catch (\ApiEndpoints\Exceptions\ApiException $e) {
            $this->assertSame(500, $e->getStatus());
            $this->assertTrue($e->isPublic());
            $this->assertSame('XML extension not supported', $e->getMessage());
        }
    }
}
