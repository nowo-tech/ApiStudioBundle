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
use function sprintf;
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
        XmlXPath::evaluate(XmlXPath::load('<r>' . str_repeat('<i/>', XmlXPath::MAX_NODES + 1) . '</r>'), '//i', false, null, 20_000);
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
        yield 'following-sibling in a predicate' => ['//a[following-sibling::b]', false];
        yield 'count of the preceding siblings' => ['//a[count(preceding-sibling::a) > 1]', false];
        yield 'descendant in a predicate' => ['//a[.//b]', false];
        yield 'relative descendant in a predicate' => ['//a[b//c = 1]', false];
        yield 'descendant axis in a predicate' => ['//a[descendant::b]', false];
        yield 'one wide step per predicate list' => ["//a[. = ../a]['x']", false];
        yield 'union outside predicates' => ['//a | //b', false];
        yield 'parent steps outside predicates' => ['//a/../b/../c', false];
        yield 'following axis' => ['//a/following::b', true];
        yield 'namespace axis' => ['count(//*/namespace::*)', true];
        yield 'namespace axis in a predicate' => ["//a[namespace :: *[. = 'urn:x']]", true];
        yield 'preceding axis in a predicate' => ['//a[preceding::b]', true];
        yield 'following-sibling outside a predicate' => ['//a/following-sibling::b', true];
        yield 'preceding-sibling outside a predicate' => ['//a/preceding-sibling :: b', true];
        yield 'sibling step of a predicate path' => ['//a[b]/following-sibling::c', true];
        yield 'three nested predicates' => ['//a[b[c[d]]]', true];
        yield 'ancestor-or-self in a predicate' => ['//a[ancestor-or-self::b]', true];
        yield 'union in a predicate' => ['/r/a[../a | ../a]', true];
        yield 'union in a count' => ['//a[count(b | c) > 1]', true];
        yield 'parent and its children in a nested predicate' => ['/r/a[../a[. = ../a]]', true];
        yield 'wide step under a nested predicate' => ['//a[b[. = ../b]]', true];
        yield 'nested predicate under a wide step' => ['//a[following-sibling::a[b]]', true];
        yield 'two sibling axes' => ['//a[following-sibling::a[. = preceding-sibling::a]]', true];
        yield 'two wide steps in one predicate' => ['//a[. = ../a and .//b]', true];
        yield 'two wide steps in two predicates' => ['//a[../b][.//c]', true];
        yield 'parent axis by name twice' => ['//a[parent::r/parent::*]', true];
        yield 'absolute path in a predicate' => ['//a[/r/b = .]', true];
        yield 'absolute descendant in a predicate' => ['//a[//b]', true];
        yield 'absolute path after an operator' => ['//a[@x = /r/b]', true];
        yield 'absolute path in a function' => ['//a[count(/r/b) > 1]', true];
        yield 'absolute path after and' => ['//a[@x and /r/b]', true];
        yield 'absolute path after minus' => ['//a[1 - /r/b > 0]', true];
    }

    #[DataProvider('costs')]
    public function testCostlyExpressionsAreRefused(string $expression, bool $tooComplex): void
    {
        // Audits ZIC-1 / ZIH-1: XPath runs in one native call; what is allowed stays at most quadratic in a capped document.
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function quadraticOnLargeDocuments(): iterable
    {
        yield 'parent in a predicate' => ['/r/a[. = ../a]'];
        yield 'sibling comparison' => ['//a[following-sibling::a = .]'];
        yield 'count of the siblings' => ['//a[count(preceding-sibling::a) > 1]'];
        yield 'union outside predicates' => ['//a | //a | //a'];
    }

    /**
     * Audit ZIH-1: `/r/a[. = ../a]` ran 50 s on 32,000 nodes. Above the node cap nothing is evaluated; at the cap
     * the allowed quadratic expressions answer in well under a second (the bound asserted leaves room for slow CI).
     */
    #[DataProvider('quadraticOnLargeDocuments')]
    public function testAllowedExpressionsAnswerFastOnLargeDocuments(string $expression): void
    {
        self::assertFalse(XmlXPath::isTooComplex($expression));
        $large = XmlXPath::load('<r>' . str_repeat('<a>1</a>', 16_000) . '</r>');
        $start = hrtime(true);
        try {
            XmlXPath::evaluate($large, $expression);
            self::fail('above the cap');
        } catch (InvalidArgumentException $e) {
            self::assertSame('too_large', $e->getMessage());
        }
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);

        // At the cap (2,500 elements + 2,500 text nodes + the root).
        $capped = XmlXPath::load('<r>' . str_repeat('<a>1</a>', 2_499) . '</r>');
        $start  = hrtime(true);
        try {
            XmlXPath::evaluate($capped, $expression);
        } catch (LengthException) {
            // More than MAX_NODES selected: answered all the same.
        }
        self::assertLessThan(3.0, (hrtime(true) - $start) / 1e9);

        // No cap (null): the caller's choice.
        self::assertSame(['1'], XmlXPath::evaluate($large, '/r/a[1]', false, null, null));
    }

    public function testNamespaceDeclarationsInScopeAreCapped(): void
    {
        // Audit ZIH-7: 20,000 declarations on the root with 100 children ran `count(//*/namespace::*)` for 110 s, and
        // 2,000 x 2,000 exhausted 1 GB. The body is refused before the tree is built.
        foreach ([[20_000, 100], [2_000, 2_000]] as [$declarations, $children]) {
            $start = hrtime(true);
            try {
                XmlXPath::load(self::namespaces($declarations, '', str_repeat('<a/>', $children)));
                self::fail('too many namespaces');
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
            self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        }

        // In scope: inherited declarations add up along a branch, never across siblings; a default namespace counts.
        $max = XmlXPath::MAX_NAMESPACES_IN_SCOPE;
        self::assertSame(['1'], XmlXPath::evaluate(XmlXPath::load(self::namespaces($max, '', '<a/>')), 'count(/*/*)'));
        $siblings = self::namespaces(32, '', str_repeat(self::namespaces(32, 'q', '', 'a'), 3));
        self::assertSame(['3'], XmlXPath::evaluate(XmlXPath::load($siblings), 'count(/*/*)'));
        foreach ([self::namespaces($max + 1, '', ''), self::namespaces(32, '', '<a xmlns="urn:d">' . self::namespaces(32, 'q', '', 'b') . '</a>')] as $xml) {
            try {
                XmlXPath::load($xml);
                self::fail('too many namespaces in scope');
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
        }
        // A body that is not XML is still refused by the parser.
        $this->expectExceptionMessage('not_xml');
        XmlXPath::load('<r xmlns:a="urn:a"><a>');
    }

    public function testNamespaceUrisAreCapped(): void
    {
        // Audit ZIH-10: one 1.9 MB URI on 4,990 elements passed both caps, and `namespace-uri()` of every node ran 8.7 s.
        foreach ([[400_000, 1], [1_900_000, 4_990]] as [$length, $children]) {
            $xml   = '<r xmlns:p="urn:' . str_repeat('x', $length) . '">' . str_repeat('<p:a/>', $children) . '</r>';
            $start = hrtime(true);
            try {
                XmlXPath::load($xml);
                self::fail('URI too long');
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
            self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        }

        // At most MAX_NAMESPACE_URI_BYTES each, and the URIs declared count with the text.
        $uri      = str_repeat('u', XmlXPath::MAX_NAMESPACE_URI_BYTES);
        $document = XmlXPath::load('<r xmlns:p="' . $uri . '"><p:a>12</p:a></r>');
        self::assertSame(['12'], XmlXPath::evaluate($document, '/r', false, null, null, XmlXPath::MAX_NAMESPACE_URI_BYTES + 2));
        foreach ([XmlXPath::MAX_NAMESPACE_URI_BYTES + 1, 1] as $cap) {
            try {
                XmlXPath::evaluate($document, '/r', false, null, null, $cap);
                self::fail('cap ' . $cap);
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('too_large');
        XmlXPath::load('<r xmlns="' . $uri . 'u"/>');
    }

    public function testTheTextOfTheDocumentIsCapped(): void
    {
        // Audit ZIH-8: 2 MiB of text under the node cap made `contains(.., …)` run 4.8 s.
        $text  = str_repeat('x', 830);
        $large = XmlXPath::load('<r>' . str_repeat('<a>' . $text . '</a>', 2_499) . '</r>');
        $start = hrtime(true);
        foreach (['//a[contains(.., "zz")]', '//a[string-length(..) > 1]', '/r/a != /r/a'] as $expression) {
            try {
                XmlXPath::evaluate($large, $expression);
                self::fail('above the byte cap');
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
        }
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        self::assertCount(2_499, XmlXPath::evaluate($large, '/r/a', false, null, null, null), 'null: no cap');

        // Attribute, comment and processing-instruction values count with the text.
        $document = XmlXPath::load('<r a="12345"><!--1234--><?p 123?>12</r>');
        self::assertSame(['12'], XmlXPath::evaluate($document, '/r', false, null, null, 14));
        foreach ([13, 10, 6] as $cap) {
            try {
                XmlXPath::evaluate($document, '/r', false, null, null, $cap);
                self::fail('cap ' . $cap);
            } catch (InvalidArgumentException $e) {
                self::assertSame('too_large', $e->getMessage());
            }
        }
    }

    private static function namespaces(int $count, string $prefix, string $children, string $name = 'r'): string
    {
        $declarations = '';
        for ($i = 0; $i < $count; ++$i) {
            $declarations .= sprintf(' xmlns:%sp%d="urn:%d"', $prefix, $i, $i);
        }

        return sprintf('<%s%s>%s</%s>', $name, $declarations, $children, $name);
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
