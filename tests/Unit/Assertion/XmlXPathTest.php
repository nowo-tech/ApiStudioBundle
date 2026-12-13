<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use InvalidArgumentException;
use LengthException;
use Nowo\ApiStudioBundle\Assertion\EvaluationDeadline;
use Nowo\ApiStudioBundle\Assertion\EvaluationTooComplexException;
use Nowo\ApiStudioBundle\Assertion\XmlXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function mb_convert_encoding;
use function str_repeat;
use function usleep;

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

    public function testADoctypeTheByteCheckCannotSeeIsRefusedAfterParsing(): void
    {
        // Audit ZIC-5: a UTF-16 body hides "<!DOCTYPE" from the byte regex; the parsed document still has it.
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"] as $encoding => $bom) {
            $xml = $bom . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r [<!ENTITY e "x">]><r>&e;</r>', $encoding, 'UTF-8');
            try {
                XmlXPath::load($xml);
                self::fail('refused: ' . $encoding);
            } catch (InvalidArgumentException $e) {
                self::assertSame('dtd_refused', $e->getMessage());
            }
        }
        // A UTF-16 document without a DOCTYPE still loads.
        $plain = "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><r><a>1</a></r>', 'UTF-16LE', 'UTF-8');
        self::assertSame(['1'], XmlXPath::evaluate(XmlXPath::load($plain), '/r/a'));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function costs(): iterable
    {
        yield 'path' => ['/soap:Envelope/soap:Body/m:Result', false];
        yield 'descendant at the top' => ['//m:Result', false];
        yield 'one predicate' => ["//m:Result[@code='7']", false];
        yield 'two nested predicates' => ['//a[b[c]]', false];
        yield 'local-name predicate' => ["//*[local-name()='Body']/*[2]", false];
        yield 'relative path in a predicate' => ['//a[b/c = 1]', false];
        yield 'count of a child' => ['//a[count(b) > 1]', false];
        yield 'parent axis' => ['//a[../b]', false];
        yield 'literal looks like syntax' => ["//a[@x = '//b[c[d[e]]]' and @y = \"following::z\"]", false];
        yield 'following axis' => ['//a/following::b', true];
        yield 'preceding-sibling axis' => ['//a/preceding-sibling :: b', true];
        yield 'three nested predicates' => ['//a[b[c[d]]]', true];
        yield 'descendant in a predicate' => ['//a[.//b]', true];
        yield 'descendant axis in a predicate' => ['//a[descendant::b]', true];
        yield 'ancestor-or-self in a predicate' => ['//a[ancestor-or-self::b]', true];
        yield 'absolute path in a predicate' => ['//a[/r/b = .]', true];
        yield 'absolute path after an operator' => ['//a[@x = /r/b]', true];
        yield 'absolute path in a function' => ['//a[count(/r/b) > 1]', true];
        yield 'absolute path after and' => ['//a[@x and /r/b]', true];
        yield 'absolute path after minus' => ['//a[1 - /r/b > 0]', true];
    }

    #[DataProvider('costs')]
    public function testCostlyExpressionsAreRefused(string $expression, bool $tooComplex): void
    {
        // Audit ZIC-1: XPath runs in one native call; quadratic expressions never start.
        self::assertSame($tooComplex, XmlXPath::isTooComplex($expression));
        if ($tooComplex) {
            self::assertFalse(XmlXPath::isValid($expression));
            try {
                XmlXPath::evaluate(XmlXPath::load(self::SOAP), $expression);
                self::fail('refused: ' . $expression);
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_complex', $e->getMessage());
            }
        }
    }

    public function testTheDeadlineIsCheckedBeforeTheExpressionRuns(): void
    {
        $document = XmlXPath::load(self::SOAP);
        self::assertSame(['ok', 'two'], XmlXPath::evaluate($document, '//m:Result', false, EvaluationDeadline::in(60_000)));

        $deadline = EvaluationDeadline::in(1);
        usleep(3_000);
        $this->expectException(EvaluationTooComplexException::class);
        XmlXPath::evaluate($document, '//m:Result', false, $deadline);
    }
}
