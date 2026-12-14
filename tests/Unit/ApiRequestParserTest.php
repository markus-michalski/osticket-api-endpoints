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

        $this->assertSame(['childId' => '100011'], $this->parser('childId=100011')->parse('json'));
        $this->assertSame(['childId' => '100011'], $this->parser('childId=100011')->parse('xml'));
    }

    #[Test]
    public function multipartBodiesComeFromPost(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=x';
        $_POST = ['note' => 'Hi'];
        $reads = 0;
        $parser = new ApiRequestParser(function () use (&$reads): string {
            $reads++;
            return '{"note":"not read"}';
        });

        $this->assertTrue($parser->isFormBody('json'));
        $this->assertSame(['note' => 'Hi'], $parser->parse('json'));
        $this->assertSame(0, $reads, 'a multipart body is never read');
    }

    /**
     * PHP fills $_POST for POST only: a form on PATCH or PUT (which
     * openapi.yaml lists for update) arrives only in the body
     */
    #[Test]
    public function formFieldsOfAPatchRequestComeFromTheBody(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = [];

        $this->assertSame(
            ['note' => 'Hi there', 'statusId' => '3'],
            $this->parser('note=Hi%20there&statusId=3')->parse('json')
        );
        $this->assertSame(['note' => 'Hi'], $this->parser('note=Hi')->parse('xml'));
    }

    #[Test]
    public function formFieldsPhpHasParsedAreNotParsedAgain(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = ['note' => 'from post'];
        $reads = 0;
        $parser = new ApiRequestParser(function () use (&$reads): string {
            $reads++;
            return 'note=from+body';
        });

        $this->assertSame(['note' => 'from post'], $parser->parse('json'));
        $this->assertSame(1, $reads, 'only the format check reads the body');
    }

    /**
     * osTicket's dispatcher removes `_method` from $_POST once it has made a
     * PATCH of the POST; the body still holds it, and it is no data
     */
    #[Test]
    public function theMethodOverrideFieldIsNoData(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = [];

        $this->assertRejected('No data provided', fn() => $this->parser('_method=PATCH')->parse('json'));
        $this->assertSame(
            ['note' => 'Hi'],
            $this->parser('_method=PUT&note=Hi')->parse('json')
        );
    }

    #[Test]
    public function anEmptyMultipartBodyIsNoData(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=x';
        $_POST = [];

        $this->assertRejected('No data provided', fn() => $this->parser('--x--')->parse('json'));
    }

    /**
     * What curl sends for a body without a content type, and so what
     * osTicket's own sample client (scripts/api_ticket_create.php) sends:
     * osTicket's create route reads the body by the URL format
     */
    #[Test]
    public function aJsonBodySentAsFormIsReadAsJson(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $body = "\n  {\"childId\":\"100011\",\"note\":\"a b\"}";
        // PHP's own form parsing of that body
        parse_str($body, $_POST);

        $parser = $this->parser($body);

        $this->assertFalse($parser->isFormBody('json'));
        $this->assertSame(['childId' => '100011', 'note' => 'a b'], $parser->parse('json'));
        $this->assertSame([['a' => 1]], $this->parser('[{"a":1}]')->parse('json'));
    }

    #[Test]
    public function anXmlBodySentAsFormIsReadAsXml(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $body = '<?xml version="1.0"?><ticket><childId>100011</childId></ticket>';
        parse_str($body, $_POST);

        $parser = $this->parser($body);

        $this->assertFalse($parser->isFormBody('xml'));
        $this->assertSame(['childId' => '100011'], $parser->parse('xml'));
    }

    #[Test]
    public function aBodySentAsFormIsReadOnce(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $reads = 0;
        $parser = new ApiRequestParser(function () use (&$reads): string {
            $reads++;
            return '{"a":1}';
        });

        $parser->isFormBody('json');
        $parser->parse('json');

        $this->assertSame(1, $reads);
    }

    /**
     * Only the URL's format counts: a JSON body on an .xml URL is no XML
     */
    #[Test]
    public function aBodyOfAnotherFormatSentAsFormStaysAForm(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = ['a' => '1'];

        $this->assertTrue($this->parser('{"a":1}')->isFormBody('xml'));
        $this->assertTrue($this->parser('<a>1</a>')->isFormBody('json'));
        $this->assertTrue($this->parser('a=1')->isFormBody('json'));
        $this->assertTrue($this->parser('')->isFormBody('json'));
    }

    #[Test]
    public function invalidJsonSentAsFormIsABadRequest(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

        $this->assertRejected('Invalid JSON', fn() => $this->parser('{"a":')->parse('json'));
    }

    #[Test]
    public function otherContentTypesAreNoForm(): void
    {
        foreach (['application/json', 'application/xml', 'text/plain', ''] as $contentType) {
            $_SERVER['CONTENT_TYPE'] = $contentType;
            $this->assertFalse($this->parser('a=1')->isFormBody('json'), $contentType);
        }
        unset($_SERVER['CONTENT_TYPE']);
        $this->assertFalse($this->parser('a=1')->isFormBody('json'));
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
        $parser = new class (fn(): string => '<ticket><a>1</a></ticket>') extends ApiRequestParser {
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
