<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use InvalidArgumentException;
use LengthException;
use Nowo\ApiStudioBundle\Assertion\XmlXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class XmlXPathTest extends TestCase
{
    private const SOAP = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="urn:demo"><soap:Body><m:Result code="7">ok</m:Result><m:Result code="8">two</m:Result></soap:Body></soap:Envelope>';

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function expressions(): iterable
    {
        yield 'prefixed nodes' => ['//m:Result', ['ok', 'two']];
        yield 'attribute' => ['//m:Result[1]/@code', ['7']];
        yield 'local-name' => ["//*[local-name()='Body']/*[2]", ['two']];
        yield 'count' => ['count(//m:Result)', ['2']];
        yield 'fraction' => ['count(//m:Result) div 4', ['0.5']];
        yield 'string' => ['string(//m:Result[2])', ['two']];
        yield 'boolean true' => ['count(//m:Result) = 2', ['true']];
        yield 'boolean false' => ['false()', ['false']];
        yield 'no match' => ['//m:Missing', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('expressions')]
    public function testEvaluate(string $expression, array $expected): void
    {
        self::assertSame($expected, XmlXPath::evaluate(XmlXPath::load(self::SOAP), $expression));
    }

    public function testInvalidExpressions(): void
    {
        $document = XmlXPath::load(self::SOAP);
        foreach (['//[', '', str_repeat('a', XmlXPath::MAX_LENGTH + 1), '//x:Unknown'] as $expression) {
            try {
                XmlXPath::evaluate($document, $expression);
                self::fail('refused: ' . $expression);
            } catch (InvalidArgumentException $e) {
                self::assertSame('invalid_expression', $e->getMessage());
            }
        }
    }

    public function testValidation(): void
    {
        self::assertTrue(XmlXPath::isAvailable());
        self::assertTrue(XmlXPath::isValid('//soap:Body/m:Result'), 'prefixes need not be known when the assertion is saved');
        self::assertTrue(XmlXPath::isValid('count(//a) > 1'));
        self::assertFalse(XmlXPath::isValid('//['));
        self::assertFalse(XmlXPath::isValid(''));
        self::assertFalse(XmlXPath::isValid(str_repeat('a', XmlXPath::MAX_LENGTH + 1)));
    }

    public function testLoadIsXxeSafe(): void
    {
        foreach (['<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r>&x;</r>' => 'dtd_refused', '<!doctype r><r/>' => 'dtd_refused', 'not xml' => 'not_xml', '' => 'not_xml'] as $xml => $code) {
            try {
                XmlXPath::load((string) $xml);
                self::fail('refused: ' . $xml);
            } catch (InvalidArgumentException $e) {
                self::assertSame($code, $e->getMessage());
            }
        }
    }

    public function testWideNodeSetsStop(): void
    {
        $this->expectException(LengthException::class);
        XmlXPath::evaluate(XmlXPath::load('<r>' . str_repeat('<i/>', XmlXPath::MAX_NODES + 1) . '</r>'), '//i');
    }
}
