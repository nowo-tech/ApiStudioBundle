<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use Nowo\ApiStudioBundle\Assertion\AssertionDefinition;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class AssertionDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{0: AssertionType, 1: string|null, 2: AssertionOperator, 3: string|null, 4: string|null}>
     */
    public static function definitions(): iterable
    {
        yield 'status' => [AssertionType::Status, null, AssertionOperator::Equals, '200', null];
        yield 'status not numeric' => [AssertionType::Status, null, AssertionOperator::Equals, 'ok', 'assertion.error.number'];
        yield 'operator of another type' => [AssertionType::Status, null, AssertionOperator::Contains, '2', 'assertion.error.operator'];
        yield 'target required' => [AssertionType::Header, '  ', AssertionOperator::Exists, null, 'assertion.error.target_required'];
        yield 'target too long' => [AssertionType::Header, str_repeat('a', ApiAssertion::MAX_TARGET_LENGTH + 1), AssertionOperator::Exists, null, 'assertion.error.too_long'];
        yield 'expected too long' => [AssertionType::Body, null, AssertionOperator::Contains, str_repeat('a', ApiAssertion::MAX_EXPECTED_LENGTH + 1), 'assertion.error.too_long'];
        yield 'header name' => [AssertionType::Header, 'X Bad', AssertionOperator::Exists, null, 'assertion.error.header'];
        yield 'header ok' => [AssertionType::Header, 'X-Request-Id', AssertionOperator::Exists, null, null];
        yield 'json path' => [AssertionType::JsonPath, '$.items[?(@.a)]', AssertionOperator::Exists, null, 'assertion.error.json_path'];
        yield 'json path ok' => [AssertionType::JsonPath, '$.items[0]', AssertionOperator::CountEquals, '1', null];
        yield 'xpath' => [AssertionType::XPath, '//[', AssertionOperator::Exists, null, 'assertion.error.xpath'];
        yield 'xpath ok' => [AssertionType::XPath, '//soap:Body', AssertionOperator::Exists, null, null];
        yield 'xpath too costly' => [AssertionType::XPath, '//a[following::b]', AssertionOperator::Exists, null, 'assertion.error.xpath_complex'];
        yield 'schema ok' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"type":"object"}', null];
        yield 'schema missing' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, null, 'assertion.error.schema_invalid'];
        yield 'schema remote ref' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"$ref":"https://x.test/s"}', 'assertion.error.schema_ref'];
        yield 'schema unsupported' => [AssertionType::JsonSchema, null, AssertionOperator::Valid, '{"unevaluatedItems":false}', 'assertion.error.schema_unsupported'];
        yield 'expected required' => [AssertionType::Body, null, AssertionOperator::Contains, null, 'assertion.error.expected_required'];
        yield 'pattern' => [AssertionType::Body, null, AssertionOperator::Matches, '(', 'assertion.error.pattern'];
        yield 'pattern ok' => [AssertionType::Body, null, AssertionOperator::Matches, '^\{', null];
        yield 'number' => [AssertionType::ResponseTime, null, AssertionOperator::LessThan, 'fast', 'assertion.error.number'];
        yield 'number ok' => [AssertionType::ResponseTime, null, AssertionOperator::LessThan, ' 500 ', null];
        yield 'count' => [AssertionType::XPath, '//i', AssertionOperator::CountEquals, 'x', 'assertion.error.number'];
        yield 'text' => [AssertionType::Body, null, AssertionOperator::Equals, 'anything', null];
    }

    #[DataProvider('definitions')]
    public function testError(AssertionType $type, ?string $target, AssertionOperator $operator, ?string $expected, ?string $error): void
    {
        self::assertSame($error, AssertionDefinition::error((new ApiAssertion($type, $operator))->setTarget($target)->setExpected($expected)));
    }

    public function testEnums(): void
    {
        foreach (AssertionType::cases() as $type) {
            self::assertNotSame([], $type->operators());
        }
        self::assertTrue(AssertionType::XPath->hasTarget());
        self::assertFalse(AssertionType::Body->hasTarget());
        self::assertFalse(AssertionOperator::Exists->needsExpected());
        self::assertTrue(AssertionOperator::Equals->needsExpected());
    }
}
