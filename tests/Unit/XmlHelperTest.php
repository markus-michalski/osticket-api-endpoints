<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/XmlHelper.php';

/**
 * Unit tests for XmlHelper::arrayToXml()
 *
 * Covers invalid element names (keys with spaces), special characters,
 * numeric keys, nested arrays, and the failure/throw path.
 */
#[CoversClass(XmlHelper::class)]
class XmlHelperTest extends TestCase
{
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
