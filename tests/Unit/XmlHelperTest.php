<?php

declare(strict_types=1);

use ApiEndpoints\XmlHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/XmlHelper.php';

/**
 * Unit tests for XmlHelper::arrayToXml()
 *
 * Covers invalid element names (keys with spaces), non-ASCII names, special
 * characters, control characters and invalid UTF-8, numeric keys, nested
 * arrays, and the failure/throw path.
 */
#[CoversClass(XmlHelper::class)]
class XmlHelperTest extends TestCase
{
    private string $previousErrorLog = '';

    #[Test]
    public function producesWellFormedXmlForSimpleData(): void
    {
        $xml = XmlHelper::arrayToXml(['status' => 'open', 'count' => 3], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame('open', (string)$parsed->status);
        $this->assertSame('3', (string)$parsed->count);
    }

    #[Test]
    public function keysWithSpacesProduceValidXmlWithNameAttribute(): void
    {
        // Regression: department names such as "IT Support" are not valid
        // XML element names and used to produce malformed XML.
        $data = ['by_department' => ['IT Support' => 5, 'Sales & Marketing' => 2]];

        $xml = XmlHelper::arrayToXml($data, 'response');

        // Must be parseable (i.e. well-formed) at all.
        $parsed = new SimpleXMLElement($xml);

        $items = $parsed->by_department->item;
        $this->assertCount(2, $items);

        $byName = [];
        foreach ($items as $item) {
            $byName[(string)$item['name']] = (string)$item;
        }

        $this->assertSame('5', $byName['IT Support']);
        $this->assertSame('2', $byName['Sales & Marketing']);
    }

    #[Test]
    public function specialCharactersInValuesAreEscapedAndRoundTrip(): void
    {
        $data = ['note' => 'A & B < C > D "quote" \'apos\''];

        $xml = XmlHelper::arrayToXml($data, 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame('A & B < C > D "quote" \'apos\'', (string)$parsed->note);
    }

    #[Test]
    public function numericKeysProduceItemElementsWithOriginalKey(): void
    {
        $data = ['items' => ['first', 'second']];

        $xml = XmlHelper::arrayToXml($data, 'response');

        $parsed = new SimpleXMLElement($xml);
        $items = $parsed->items->item;
        $this->assertCount(2, $items);
        $this->assertSame('0', (string)$items[0]['name']);
        $this->assertSame('first', (string)$items[0]);
        $this->assertSame('1', (string)$items[1]['name']);
        $this->assertSame('second', (string)$items[1]);
    }

    #[Test]
    public function handlesNestedArrays(): void
    {
        $data = [
            'ticket' => [
                'number' => '12345',
                'department' => ['id' => 1, 'name' => 'Support'],
            ],
        ];

        $xml = XmlHelper::arrayToXml($data, 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame('12345', (string)$parsed->ticket->number);
        $this->assertSame('1', (string)$parsed->ticket->department->id);
        $this->assertSame('Support', (string)$parsed->ticket->department->name);
    }

    #[Test]
    public function nullValuesBecomeEmptyElements(): void
    {
        $xml = XmlHelper::arrayToXml(['closed' => null], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame('', (string)$parsed->closed);
    }

    #[Test]
    public function keysWithNonAsciiLettersStayElementNames(): void
    {
        // Names such as "Büro" are valid XML element names; they keep the
        // plain element form they always had.
        $data = ['by_department' => ['Büro' => 1, 'Ärger' => 2, 'Sales' => 3]];

        $xml = XmlHelper::arrayToXml($data, 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame('1', (string)$parsed->by_department->{'Büro'});
        $this->assertSame('2', (string)$parsed->by_department->{'Ärger'});
        $this->assertSame('3', (string)$parsed->by_department->Sales);
        $this->assertCount(0, $parsed->by_department->item);
    }

    #[Test]
    public function lettersAndDigitsThatXmlNamesDoNotAllowUseTheNameAttribute(): void
    {
        // Unicode counts µ, ª, º as letters and ², ½ as numbers, but XML 1.0
        // does not allow them in element names.
        $keys = ['µs', 'a²', 'ªb', 'ºc', 'x½'];
        $xml = XmlHelper::arrayToXml(['by_department' => array_fill_keys($keys, 1)], 'response');

        $doc = new DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'output is not well-formed XML');

        $parsed = new SimpleXMLElement($xml);
        $names = [];
        foreach ($parsed->by_department->item as $item) {
            $names[] = (string)$item['name'];
        }
        $this->assertSame($keys, $names);
    }

    #[Test]
    public function controlCharacterInKeyIsReplacedAndXmlStaysWellFormed(): void
    {
        $xml = XmlHelper::arrayToXml(['by_department' => ["IT\x01Dept" => 4]], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame("IT\u{FFFD}Dept", (string)$parsed->by_department->item['name']);
        $this->assertSame('4', (string)$parsed->by_department->item);
    }

    #[Test]
    public function controlCharacterInValueIsReplacedNotDropped(): void
    {
        $xml = XmlHelper::arrayToXml(['message' => "a\x01b\tc"], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame("a\u{FFFD}b\tc", (string)$parsed->message);
    }

    #[Test]
    public function invalidUtf8InValueIsReplacedNotDropped(): void
    {
        $xml = XmlHelper::arrayToXml(['message' => "A & B caf\xE9"], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame("A & B caf\u{FFFD}", (string)$parsed->message);
    }

    #[Test]
    public function invalidUtf8InKeyIsCarriedAsCleanedNameAttribute(): void
    {
        $xml = XmlHelper::arrayToXml(['by_department' => ["Caf\xE9" => 7]], 'response');

        $parsed = new SimpleXMLElement($xml);
        $this->assertSame("Caf\u{FFFD}", (string)$parsed->by_department->item['name']);
        $this->assertSame('7', (string)$parsed->by_department->item);
    }

    protected function setUp(): void
    {
        // The failing conversions below are logged, which is not test output
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
    }

    #[Test]
    public function throwsOnConversionFailureInsteadOfReturningFalse(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(500);

        // An object without __toString() cannot be cast to string; the
        // conversion must throw rather than return false.
        XmlHelper::arrayToXml(['bad' => new stdClass()], 'response');
    }

    #[Test]
    public function conversionFailureWrapsOriginalCause(): void
    {
        try {
            XmlHelper::arrayToXml(['bad' => new stdClass()], 'response');
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(Throwable::class, $e->getPrevious());
        }
    }
}
