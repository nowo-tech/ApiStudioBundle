<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use Nowo\ApiStudioBundle\Assertion\EvaluationDeadline;
use Nowo\ApiStudioBundle\Assertion\JsonSchemaCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_fill;
use function json_encode;
use function str_repeat;
use function usleep;

final class JsonSchemaCheckTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string|null}>
     */
    public static function schemas(): iterable
    {
        yield 'empty object' => ['{}', null];
        yield 'true' => ['true', null];
        yield 'false' => ['false', null];
        yield 'annotations' => ['{"title":"t","description":"d","$schema":"https://json-schema.org/draft/2020-12/schema","$id":"x","$comment":"c","examples":[1],"default":1,"format":"email","deprecated":false,"readOnly":true,"writeOnly":false,"$anchor":"a"}', null];
        yield 'defs and local refs' => ['{"$defs":{"id":{"type":"integer"}},"definitions":{"n":{"type":"string"}},"properties":{"a":{"$ref":"#/$defs/id"},"b":{"$ref":"#/definitions/n"},"c":{"$ref":"#"}}}', null];
        yield 'every keyword' => ['{"type":["object","null"],"enum":[{}],"const":{},"required":["a"],"additionalProperties":false,"patternProperties":{"^x":true},"propertyNames":{"maxLength":3},"minProperties":0,"maxProperties":3,"items":{},"prefixItems":[{}],"contains":{},"minItems":0,"maxItems":1,"uniqueItems":true,"minLength":0,"maxLength":1,"pattern":"^a","minimum":0,"maximum":1.5,"exclusiveMinimum":0,"exclusiveMaximum":2,"multipleOf":1,"allOf":[{}],"anyOf":[{}],"oneOf":[{}],"not":false,"if":{},"then":{},"else":{},"dependentRequired":{"a":["b"]}}', null];
        yield 'not json' => ['{', 'schema_invalid'];
        yield 'a list' => ['[1]', 'schema_invalid'];
        yield 'a string' => ['"x"', 'schema_invalid'];
        yield 'too large' => ['{"description":"' . str_repeat('x', JsonSchemaCheck::MAX_SCHEMA_BYTES) . '"}', 'schema_invalid'];
        yield 'unknown keyword' => ['{"unevaluatedProperties":false}', 'schema_unsupported'];
        yield 'nested unknown keyword' => ['{"properties":{"a":{"dependentSchemas":{}}}}', 'schema_unsupported'];
        yield 'remote ref' => ['{"$ref":"https://example.test/schema.json"}', 'schema_ref'];
        yield 'relative ref' => ['{"$ref":"other.json#/a"}', 'schema_ref'];
        yield 'dangling ref' => ['{"$ref":"#/$defs/missing"}', 'schema_ref'];
        yield 'anchor ref' => ['{"$ref":"#anchor"}', 'schema_ref'];
        yield 'ref to a scalar' => ['{"$defs":{"a":1},"$ref":"#/$defs/a"}', 'schema_invalid'];
        yield 'ref not a string' => ['{"$ref":1}', 'schema_ref'];
        yield 'bad pattern' => ['{"pattern":"("}', 'schema_invalid'];
        yield 'bad pattern property' => ['{"patternProperties":{"(":{}}}', 'schema_invalid'];
        yield 'bad type' => ['{"type":"float"}', 'schema_invalid'];
        yield 'empty type list' => ['{"type":[]}', 'schema_invalid'];
        yield 'type object' => ['{"type":{"a":"string"}}', 'schema_invalid'];
        yield 'required not strings' => ['{"required":[1]}', 'schema_invalid'];
        yield 'required not a list' => ['{"required":"a"}', 'schema_invalid'];
        yield 'enum not a list' => ['{"enum":{"a":1}}', 'schema_invalid'];
        yield 'dependentRequired not a map' => ['{"dependentRequired":1}', 'schema_invalid'];
        yield 'dependentRequired not strings' => ['{"dependentRequired":{"a":[1]}}', 'schema_invalid'];
        yield 'minimum not a number' => ['{"minimum":"1"}', 'schema_invalid'];
        yield 'negative minLength' => ['{"minLength":-1}', 'schema_invalid'];
        yield 'uniqueItems not a bool' => ['{"uniqueItems":1}', 'schema_invalid'];
        yield 'properties a list' => ['{"properties":[{}]}', 'schema_invalid'];
        yield 'properties a scalar' => ['{"properties":1}', 'schema_invalid'];
        yield 'allOf empty' => ['{"allOf":[]}', 'schema_invalid'];
        yield 'allOf a map' => ['{"allOf":{"a":{}}}', 'schema_invalid'];
        yield 'allOf member invalid' => ['{"allOf":[{"type":"x"}]}', 'schema_invalid'];
        yield 'items invalid' => ['{"items":1}', 'schema_invalid'];
    }

    #[DataProvider('schemas')]
    public function testSchemaError(string $schema, ?string $error): void
    {
        self::assertSame($error, JsonSchemaCheck::schemaError($schema));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array{0: string, 1: string|null}|null}>
     */
    public static function documents(): iterable
    {
        $mismatch = static fn (string $detail): array => ['schema_mismatch', $detail];

        yield 'true accepts' => ['true', '1', null];
        yield 'false refuses' => ['false', '1', $mismatch('/: false')];
        yield 'empty accepts' => ['{}', '[1]', null];
        yield 'invalid schema' => ['{"type":"x"}', '1', ['schema_invalid', null]];
        yield 'not json' => ['{}', '{', ['not_json', null]];
        yield 'types' => ['{"type":["null","boolean","string","array"]}', 'null', null];
        yield 'type boolean' => ['{"type":"boolean"}', 'false', null];
        yield 'type array' => ['{"type":"array"}', '[]', null];
        yield 'type number' => ['{"type":"number"}', '1.5', null];
        yield 'type integer from float' => ['{"type":"integer"}', '2.0', null];
        yield 'type integer refuses' => ['{"type":"integer"}', '2.5', $mismatch('/: type')];
        yield 'type object refuses' => ['{"type":"object"}', '[]', $mismatch('/: type')];
        yield 'enum' => ['{"enum":[{"b":1,"a":[1,2]},"x"]}', '{"a":[1,2],"b":1.0}', null];
        yield 'enum refuses' => ['{"enum":["x"]}', '"y"', $mismatch('/: enum')];
        yield 'const refuses' => ['{"const":1}', '2', $mismatch('/: const')];
        yield 'string lengths' => ['{"minLength":2,"maxLength":3,"pattern":"^é"}', '"éa"', null];
        yield 'minLength' => ['{"minLength":2}', '"a"', $mismatch('/: minLength')];
        yield 'maxLength' => ['{"maxLength":1}', '"ab"', $mismatch('/: maxLength')];
        yield 'pattern' => ['{"pattern":"^a"}', '"b"', $mismatch('/: pattern')];
        yield 'numbers' => ['{"minimum":1,"maximum":3,"exclusiveMinimum":0,"exclusiveMaximum":4,"multipleOf":0.5}', '2.5', null];
        yield 'minimum' => ['{"minimum":1}', '0', $mismatch('/: minimum')];
        yield 'maximum' => ['{"maximum":1}', '2', $mismatch('/: maximum')];
        yield 'exclusiveMinimum' => ['{"exclusiveMinimum":1}', '1', $mismatch('/: exclusiveMinimum')];
        yield 'exclusiveMaximum' => ['{"exclusiveMaximum":1}', '1', $mismatch('/: exclusiveMaximum')];
        yield 'multipleOf' => ['{"multipleOf":2}', '3', $mismatch('/: multipleOf')];
        yield 'multipleOf zero' => ['{"multipleOf":0}', '3', $mismatch('/: multipleOf')];
        yield 'object ok' => ['{"required":["a"],"properties":{"a":{"type":"string"}},"patternProperties":{"^x-":{"type":"integer"}},"additionalProperties":{"type":"boolean"},"propertyNames":{"maxLength":4},"minProperties":1,"maxProperties":3,"dependentRequired":{"a":["x-1"]}}', '{"a":"v","x-1":1,"b":true}', null];
        yield 'minProperties' => ['{"minProperties":1}', '{}', $mismatch('/: minProperties')];
        yield 'maxProperties' => ['{"maxProperties":0}', '{"a":1}', $mismatch('/: maxProperties')];
        yield 'required' => ['{"required":["a/b"]}', '{}', $mismatch('/a~1b: required')];
        yield 'dependentRequired' => ['{"dependentRequired":{"a":["b~"]}}', '{"a":1}', $mismatch('/b~0: dependentRequired')];
        yield 'dependentRequired absent' => ['{"dependentRequired":{"a":["b"]}}', '{"c":1}', null];
        yield 'property' => ['{"properties":{"a":{"type":"string"}}}', '{"a":1}', $mismatch('/a: type')];
        yield 'pattern property' => ['{"patternProperties":{"^x":{"type":"string"}}}', '{"xa":1}', $mismatch('/xa: type')];
        yield 'additional property' => ['{"additionalProperties":false}', '{"a":1}', $mismatch('/a: false')];
        yield 'property name' => ['{"propertyNames":{"maxLength":1}}', '{"ab":1}', $mismatch('/ab: propertyNames')];
        yield 'array ok' => ['{"minItems":1,"maxItems":3,"uniqueItems":true,"prefixItems":[{"type":"string"}],"items":{"type":"integer"},"contains":{"const":2}}', '["a",1,2]', null];
        yield 'minItems' => ['{"minItems":1}', '[]', $mismatch('/: minItems')];
        yield 'maxItems' => ['{"maxItems":0}', '[1]', $mismatch('/: maxItems')];
        yield 'uniqueItems' => ['{"uniqueItems":true}', '[{"a":1},{"a":1.0}]', $mismatch('/: uniqueItems')];
        yield 'prefixItems' => ['{"prefixItems":[{"type":"string"}]}', '[1]', $mismatch('/0: type')];
        yield 'items' => ['{"items":{"type":"string"}}', '["a",1]', $mismatch('/1: type')];
        yield 'contains' => ['{"contains":{"const":3}}', '[1,2]', $mismatch('/: contains')];
        yield 'allOf' => ['{"allOf":[{"type":"integer"},{"minimum":5}]}', '3', $mismatch('/: minimum')];
        yield 'anyOf ok' => ['{"anyOf":[{"type":"string"},{"type":"integer"}]}', '3', null];
        yield 'anyOf' => ['{"anyOf":[{"type":"string"},{"type":"boolean"}]}', '3', $mismatch('/: anyOf')];
        yield 'oneOf ok' => ['{"oneOf":[{"type":"string"},{"type":"integer"}]}', '3', null];
        yield 'oneOf twice' => ['{"oneOf":[{"type":"number"},{"type":"integer"}]}', '3', $mismatch('/: oneOf')];
        yield 'not' => ['{"not":{"type":"integer"}}', '3', $mismatch('/: not')];
        yield 'not ok' => ['{"not":{"type":"string"}}', '3', null];
        yield 'if then' => ['{"if":{"type":"integer"},"then":{"minimum":5},"else":{"type":"string"}}', '3', $mismatch('/: minimum')];
        yield 'if else' => ['{"if":{"type":"integer"},"then":{"minimum":5},"else":{"type":"string"}}', 'true', $mismatch('/: type')];
        yield 'if without branch' => ['{"if":{"type":"integer"}}', 'true', null];
        yield 'ref' => ['{"$defs":{"pos":{"minimum":0}},"properties":{"n":{"$ref":"#/$defs/pos"}}}', '{"n":-1}', $mismatch('/n: minimum')];
        yield 'escaped ref' => ['{"$defs":{"a/b":{"type":"string"},"c%25":{"type":"string"}},"items":[{"$ref":"#/$defs/a~1b"}]}', '[]', ['schema_invalid', null]];
        yield 'escaped ref ok' => ['{"$defs":{"a/b":{"type":"string"},"c%":{"type":"integer"}},"properties":{"x":{"$ref":"#/$defs/a~1b"},"y":{"$ref":"#/$defs/c%25"}}}', '{"x":"s","y":1}', null];
        yield 'recursive ref' => ['{"type":"object","properties":{"child":{"$ref":"#"}},"additionalProperties":false}', '{"child":{"child":{"x":1}}}', $mismatch('/child/child/x: false')];
        yield 'endless ref' => ['{"$defs":{"a":{"$ref":"#/$defs/a"}},"$ref":"#/$defs/a"}', '1', ['schema_too_complex', null]];
    }

    /**
     * @param array{0: string, 1: string|null}|null $expected
     */
    #[DataProvider('documents')]
    public function testValidate(string $schema, string $body, ?array $expected): void
    {
        self::assertSame($expected, JsonSchemaCheck::validate($schema, $body));
    }

    public function testTooManyStepsStop(): void
    {
        $items = [];
        for ($i = 0; $i < 600; ++$i) {
            $items[] = $i;
        }
        // uniqueItems compares every pair: 600 items = ~180,000 comparisons, past the step cap.
        self::assertSame(['schema_too_complex', null], JsonSchemaCheck::validate('{"uniqueItems":true}', (string) json_encode($items)));

        $deep = str_repeat('{"anyOf":[{"not":', 30) . '{}' . str_repeat('}]}', 30);
        self::assertNull(JsonSchemaCheck::schemaError($deep));
    }

    public function testMembersPatternTestsAndEnumCandidatesCountAsSteps(): void
    {
        // Audit ZIC-1: 20,000 members x 5 patternProperties tests each = 120,000 steps, past the cap.
        $members = [];
        for ($i = 0; $i < 20_000; ++$i) {
            $members['k' . $i] = 1;
        }
        $body   = (string) json_encode($members);
        $schema = '{"patternProperties":{"^a":{},"^b":{},"^c":{},"^d":{},"^e":{}}}';
        self::assertSame(['schema_too_complex', null], JsonSchemaCheck::validate($schema, $body));
        self::assertNull(JsonSchemaCheck::validate('{"patternProperties":{"^k":{"type":"integer"}}}', '{"k1":1,"k2":2}'));

        // Each enum candidate is a step: 20 items matching the last of 6,000 candidates = 120,000 steps.
        $enum = [];
        for ($i = 1; $i <= 6_000; ++$i) {
            $enum[] = $i;
        }
        self::assertSame(['schema_too_complex', null], JsonSchemaCheck::validate((string) json_encode(['items' => ['enum' => $enum]]), (string) json_encode(array_fill(0, 20, 6_000))));
        self::assertNull(JsonSchemaCheck::validate('{"enum":[{"b":2,"a":1},3]}', '{"a":1,"b":2}'));
        self::assertSame(['schema_mismatch', '/: enum'], JsonSchemaCheck::validate('{"enum":[1,2]}', '3'));
    }

    public function testTheDeadlineStopsTheCheck(): void
    {
        self::assertNull(JsonSchemaCheck::validate('{"type":"object"}', '{}', EvaluationDeadline::in(60_000)));

        $deadline = EvaluationDeadline::in(1);
        usleep(3_000);
        self::assertSame(['schema_too_complex', null], JsonSchemaCheck::validate('{"type":"object"}', '{}', $deadline));
    }
}
