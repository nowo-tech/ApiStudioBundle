<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use Nowo\ApiStudioBundle\Assertion\AssertionEvaluator;
use Nowo\ApiStudioBundle\Assertion\AssertionResponse;
use Nowo\ApiStudioBundle\Assertion\JsonValue;
use Nowo\ApiStudioBundle\Assertion\ParsedBody;
use Nowo\ApiStudioBundle\Assertion\ParseFailure;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\ApiStudioBundle\Model\ApiExecutionResult;
use Nowo\ApiStudioBundle\Service\RecordedExecution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class AssertionEvaluatorTest extends TestCase
{
    private const JSON = '{"id":7,"name":"Ana","ok":true,"none":null,"ratio":1.5,"items":[{"n":1},{"n":2}],"tags":["a","b"],"meta":{"k":"v"}}';

    private const XML = '<r xmlns:m="urn:m"><m:i>1</m:i><m:i>2</m:i></r>';

    /**
     * @return iterable<string, array{0: AssertionType, 1: string|null, 2: AssertionOperator, 3: string|null, 4: bool, 5: string|null, 6?: string|null}>
     */
    public static function cases(): iterable
    {
        // type, target, operator, expected, passed, error, actual
        yield 'status equals' => [AssertionType::Status, null, AssertionOperator::Equals, '200', true, null, '200'];
        yield 'status not equals' => [AssertionType::Status, null, AssertionOperator::NotEquals, '200', false, null, '200'];
        yield 'status less than' => [AssertionType::Status, null, AssertionOperator::LessThan, '300', true, null];
        yield 'status greater than' => [AssertionType::Status, null, AssertionOperator::GreaterThan, '300', false, null];
        yield 'status not a number' => [AssertionType::Status, null, AssertionOperator::LessThan, 'x', false, 'not_number'];
        yield 'status hand-written valid' => [AssertionType::Status, null, AssertionOperator::Valid, '1', false, 'invalid_expression'];
        yield 'time' => [AssertionType::ResponseTime, null, AssertionOperator::LessThan, '500', true, null, '120'];
        yield 'header exists any case' => [AssertionType::Header, 'content-type', AssertionOperator::Exists, null, true, null, 'application/json'];
        yield 'header not exists' => [AssertionType::Header, 'X-Nope', AssertionOperator::NotExists, null, true, null, null];
        yield 'header contains' => [AssertionType::Header, 'Content-Type', AssertionOperator::Contains, 'json', true, null];
        yield 'header missing' => [AssertionType::Header, 'X-Nope', AssertionOperator::Equals, 'x', false, 'header_missing'];
        yield 'header matches' => [AssertionType::Header, 'Content-Type', AssertionOperator::Matches, '^application/', true, null];
        yield 'header bad pattern' => [AssertionType::Header, 'Content-Type', AssertionOperator::Matches, '(', false, 'invalid_pattern'];
        yield 'body contains' => [AssertionType::Body, null, AssertionOperator::Contains, '"Ana"', true, null];
        yield 'body not contains' => [AssertionType::Body, null, AssertionOperator::NotContains, 'Bob', true, null];
        yield 'json path string' => [AssertionType::JsonPath, '$.name', AssertionOperator::Equals, 'Ana', true, null, 'Ana'];
        yield 'json path number' => [AssertionType::JsonPath, '$.id', AssertionOperator::GreaterThan, '5', true, null, '7'];
        yield 'json path float' => [AssertionType::JsonPath, '$.ratio', AssertionOperator::Equals, '1.5', true, null];
        yield 'json path bool' => [AssertionType::JsonPath, '$.ok', AssertionOperator::Equals, 'true', true, null];
        yield 'json path false' => [AssertionType::JsonPath, '$.items[0].n', AssertionOperator::Equals, '2', false, null, '1'];
        yield 'json path null' => [AssertionType::JsonPath, '$.none', AssertionOperator::Equals, 'null', true, null];
        yield 'json path exists' => [AssertionType::JsonPath, '$.items[1]', AssertionOperator::Exists, null, true, null, '{"n":2}'];
        yield 'json path not exists' => [AssertionType::JsonPath, '$.nope', AssertionOperator::NotExists, null, true, null, null];
        yield 'json path exists fails' => [AssertionType::JsonPath, '$.nope', AssertionOperator::Exists, null, false, null];
        yield 'json path no match' => [AssertionType::JsonPath, '$.nope', AssertionOperator::Equals, 'x', false, 'no_match'];
        yield 'json path count of an array' => [AssertionType::JsonPath, '$.items', AssertionOperator::CountEquals, '2', true, null, '2'];
        yield 'json path count of a selection' => [AssertionType::JsonPath, '$.items[*].n', AssertionOperator::CountEquals, '2', true, null];
        yield 'json path count not a number' => [AssertionType::JsonPath, '$.items', AssertionOperator::CountEquals, 'two', false, 'not_number'];
        yield 'json path object equals' => [AssertionType::JsonPath, '$.meta', AssertionOperator::Equals, '{ "k": "v" }', true, null, '{"k":"v"}'];
        yield 'json path list equals' => [AssertionType::JsonPath, '$.tags', AssertionOperator::Equals, '["a", "b"]', true, null];
        yield 'json path list not object' => [AssertionType::JsonPath, '$.tags', AssertionOperator::Equals, '{"1":"b","0":"a"}', false, null];
        yield 'json path object not equals' => [AssertionType::JsonPath, '$.meta', AssertionOperator::NotEquals, '{"k":"w"}', true, null];
        yield 'json path object bad json' => [AssertionType::JsonPath, '$.meta', AssertionOperator::Equals, '{', false, null];
        yield 'json path object scalar json' => [AssertionType::JsonPath, '$.meta', AssertionOperator::Equals, '1', false, null];
        yield 'json path contains' => [AssertionType::JsonPath, '$.name', AssertionOperator::Contains, 'n', true, null];
        yield 'json path matches' => [AssertionType::JsonPath, '$.name', AssertionOperator::Matches, '^A', true, null];
        yield 'json path invalid' => [AssertionType::JsonPath, 'name', AssertionOperator::Exists, null, false, 'invalid_expression'];
        yield 'xpath' => [AssertionType::XPath, '//m:i[2]', AssertionOperator::Equals, '2', false, 'not_xml'];
        yield 'json schema valid' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"type":"object","required":["id"]}', true, null];
        yield 'json schema mismatch' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"properties":{"id":{"type":"string"}}}', false, 'schema_mismatch'];
    }

    #[DataProvider('cases')]
    public function testJsonAnswer(AssertionType $type, ?string $target, AssertionOperator $operator, ?string $expected, bool $passed, ?string $error, ?string $actual = '-'): void
    {
        $response = new AssertionResponse(200, ['Content-Type' => 'application/json'], self::JSON, 120);
        $result   = (new AssertionEvaluator())->evaluate([self::assertion($type, $target, $operator, $expected)], $response)[0];

        self::assertSame($passed, $result['passed'], (string) $result['error']);
        self::assertSame($error, $result['error']);
        if ($actual !== '-') {
            self::assertSame($actual, $result['actual']);
        }
        self::assertSame($type->value, $result['type']);
        self::assertSame($operator->value, $result['operator']);
    }

    public function testXmlAnswer(): void
    {
        $evaluator = new AssertionEvaluator();
        $response  = new AssertionResponse(200, [], self::XML, 1);
        $results   = $evaluator->evaluate([
            self::assertion(AssertionType::XPath, '//m:i[2]', AssertionOperator::Equals, '2'),
            self::assertion(AssertionType::XPath, '//m:i', AssertionOperator::CountEquals, '2'),
            self::assertion(AssertionType::XPath, '//m:x', AssertionOperator::NotExists),
            self::assertion(AssertionType::XPath, '//m:x', AssertionOperator::Equals, '1'),
            self::assertion(AssertionType::XPath, '//q:x', AssertionOperator::Exists),
            self::assertion(AssertionType::JsonPath, '$.a', AssertionOperator::Exists),
        ], $response);

        self::assertSame([true, true, true, false, false, false], array_column($results, 'passed'));
        self::assertSame([null, null, null, 'no_match', 'invalid_expression', 'not_json'], array_column($results, 'error'));

        $wide = new AssertionResponse(200, [], '<r>' . str_repeat('<i/>', 10_001) . '</r>', 1);
        self::assertSame('too_large', $evaluator->evaluate([self::assertion(AssertionType::XPath, '//i', AssertionOperator::Exists)], $wide)[0]['error']);
        self::assertSame('too_many_nodes', (new AssertionEvaluator(maxXmlNodes: 20_000))->evaluate([self::assertion(AssertionType::XPath, '//i', AssertionOperator::Exists)], $wide)[0]['error']);
        $doctype = new AssertionResponse(200, [], '<!DOCTYPE r><r/>', 1);
        self::assertSame('dtd_refused', $evaluator->evaluate([self::assertion(AssertionType::XPath, '/r', AssertionOperator::Exists)], $doctype)[0]['error']);
    }

    public function testLimitsAndNoAnswer(): void
    {
        $evaluator = new AssertionEvaluator();
        $huge      = new AssertionResponse(200, [], str_repeat('a', AssertionEvaluator::MAX_PARSE_BYTES + 1), 1);
        $results   = $evaluator->evaluate([
            self::assertion(AssertionType::Body, null, AssertionOperator::Contains, 'a'),
            self::assertion(AssertionType::JsonSchema, null, AssertionOperator::Valid, '{}'),
            self::assertion(AssertionType::JsonPath, '$', AssertionOperator::Exists),
            self::assertion(AssertionType::XPath, '/r', AssertionOperator::Exists),
        ], $huge);
        self::assertSame(['too_large', 'too_large', 'too_large', 'too_large'], array_column($results, 'error'));

        $wide = new AssertionResponse(200, [], '[' . str_repeat('1,', 10_000) . '1]', 1);
        self::assertSame('too_many_nodes', $evaluator->evaluate([self::assertion(AssertionType::JsonPath, '$[*]', AssertionOperator::Exists)], $wide)[0]['error']);

        $none = new AssertionResponse(null, [], null, 0, false);
        $all  = $evaluator->evaluate([self::assertion(AssertionType::Status, null, AssertionOperator::Equals, '200')], $none);
        self::assertSame([false, 'no_response'], [$all[0]['passed'], $all[0]['error']]);
    }

    public function testTheEvaluationDeadlineAndCostlyXPath(): void
    {
        // Audit ZIC-1: a quadratic XPath never runs.
        $xml = new AssertionResponse(200, [], self::XML, 1);
        self::assertSame('too_complex', (new AssertionEvaluator())->evaluate([self::assertion(AssertionType::XPath, '//m:i[following::m:i]', AssertionOperator::Exists)], $xml)[0]['error']);

        // A 1 ms budget: parsing the large body alone spends it, the assertion in progress and the next ones stop.
        $evaluator = new AssertionEvaluator(timeLimitMs: 1);
        $json      = new AssertionResponse(200, [], '[' . str_repeat('{"a":1},', 200_000) . '{"a":2}]', 1);
        $results   = $evaluator->evaluate([
            self::assertion(AssertionType::JsonPath, '$[0].a', AssertionOperator::Equals, '1'),
            self::assertion(AssertionType::Status, null, AssertionOperator::Equals, '200'),
        ], $json);
        self::assertSame([[false, 'too_complex'], [false, 'too_complex']], [[$results[0]['passed'], $results[0]['error']], [$results[1]['passed'], $results[1]['error']]]);
        self::assertSame('schema_too_complex', $evaluator->evaluate([self::assertion(AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"type":"array"}')], $json)[0]['error']);
        $bigXml = new AssertionResponse(200, [], '<r>' . str_repeat('<i>1</i>', 200_000) . '</r>', 1);
        self::assertSame('too_complex', $evaluator->evaluate([self::assertion(AssertionType::XPath, '/r/i[1]', AssertionOperator::Equals, '1')], $bigXml)[0]['error']);

        // 0 = no deadline: the same assertions pass.
        $unbounded = new AssertionEvaluator(timeLimitMs: 0, maxXmlNodes: 1_000_000);
        self::assertTrue($unbounded->evaluate([self::assertion(AssertionType::JsonPath, '$[0].a', AssertionOperator::Equals, '1')], $json)[0]['passed']);
        self::assertTrue($unbounded->evaluate([self::assertion(AssertionType::XPath, '/r/i[1]', AssertionOperator::Equals, '1')], $bigXml)[0]['passed']);
    }

    public function testXPathIsNotEvaluatedOnADocumentAboveTheNodeCap(): void
    {
        // Audit ZIH-1: the input is bounded, whatever the expression costs.
        $xml = new AssertionResponse(200, [], '<r>' . str_repeat('<a>1</a>', 3_000) . '</r>', 1);
        $one = [self::assertion(AssertionType::XPath, '/r/a[1]', AssertionOperator::Equals, '1')];
        self::assertSame([false, 'too_large'], [($r = (new AssertionEvaluator())->evaluate($one, $xml)[0])['passed'], $r['error']]);
        self::assertTrue((new AssertionEvaluator(maxXmlNodes: 6_001))->evaluate($one, $xml)[0]['passed']);
        self::assertSame('too_large', (new AssertionEvaluator(maxXmlNodes: 6_000))->evaluate($one, $xml)[0]['error']);
        // Audit ZIH-8: and its text.
        self::assertSame('too_large', (new AssertionEvaluator(maxXmlNodes: 6_001, maxXmlBytes: 2_999))->evaluate($one, $xml)[0]['error']);
        self::assertTrue((new AssertionEvaluator(maxXmlNodes: 6_001, maxXmlBytes: 3_000))->evaluate($one, $xml)[0]['passed']);
        // Audit ZIH-7: namespaces, refused when the body is parsed.
        $namespaces = new AssertionResponse(200, [], '<r' . str_repeat(' xmlns:p="urn:p"', 1) . '></r>', 1);
        self::assertTrue((new AssertionEvaluator())->evaluate([self::assertion(AssertionType::XPath, '/r', AssertionOperator::Exists)], $namespaces)[0]['passed']);
        $many = '<r';
        for ($i = 0; $i <= 64; ++$i) {
            $many .= ' xmlns:p' . $i . '="urn:p"';
        }
        $namespaces = new AssertionResponse(200, [], $many . '/>', 1);
        self::assertSame('too_large', (new AssertionEvaluator())->evaluate([self::assertion(AssertionType::XPath, '/r', AssertionOperator::Exists)], $namespaces)[0]['error']);
    }

    public function testExcerptsAreMaskedAndCapped(): void
    {
        $body     = '{"token":"s3cr3t-value","long":"' . str_repeat('x', 300) . '"}';
        $response = new AssertionResponse(200, [], $body, 1);
        $results  = (new AssertionEvaluator())->evaluate([
            self::assertion(AssertionType::JsonPath, '$.token', AssertionOperator::Equals, 's3cr3t-value-2'),
            self::assertion(AssertionType::JsonPath, '$.long', AssertionOperator::Equals, 'y'),
            self::assertion(AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"properties":{"token":{"const":"s3cr3t-value"}},"required":["s3cr3t-value"]}'),
        ], $response, ['s3cr3t-value']);

        self::assertStringNotContainsString('s3cr3t-value', (string) $results[0]['actual']);
        self::assertStringNotContainsString('s3cr3t-value', (string) $results[0]['expected']);
        self::assertSame(AssertionEvaluator::EXCERPT_LENGTH + 1, mb_strlen((string) $results[1]['actual']));
        self::assertStringEndsWith('…', (string) $results[1]['actual']);
        self::assertNull($results[2]['expected'], 'the schema is not repeated in the report');
        self::assertStringNotContainsString('s3cr3t-value', (string) $results[2]['detail']);
        self::assertSame([0, 3], AssertionEvaluator::counts($results));
        self::assertSame([1, 1], AssertionEvaluator::counts([['passed' => true], ['passed' => 'yes']]));
    }

    public function testParsedBodyAndResponse(): void
    {
        $parsed = new ParsedBody('null');
        self::assertInstanceOf(JsonValue::class, $parsed->json());
        self::assertSame($parsed->json(), $parsed->json(), 'parsed once');
        self::assertInstanceOf(ParseFailure::class, (new ParsedBody(null))->xml());

        $response = new AssertionResponse(201, ['X-A' => '1'], 'b', 3);
        self::assertSame('1', $response->header('x-a'));
        self::assertNull($response->header('x-b'));

        $result   = new ApiExecutionResult('https://93.184.215.14/a', 'GET', [], null, null, [], null, 4, false, 'refused');
        $recorded = new RecordedExecution(1, 'refused', null, [], ['X-B' => '2'], 'masked');
        $answer   = AssertionResponse::fromRecorded($result, $recorded);
        self::assertSame([null, ['X-B' => '2'], 'masked', 4, false], [$answer->status, $answer->headers, $answer->body, $answer->durationMs, $answer->answered]);
    }

    public static function assertion(AssertionType $type, ?string $target, AssertionOperator $operator, ?string $expected = null): ApiAssertion
    {
        return (new ApiAssertion($type, $operator))->setTarget($target)->setExpected($expected);
    }
}
