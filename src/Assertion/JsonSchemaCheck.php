<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use JsonException;
use LengthException;
use stdClass;

use function abs;
use function array_is_list;
use function array_key_exists;
use function array_values;
use function count;
use function explode;
use function fmod;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function ksort;
use function mb_strlen;
use function rawurldecode;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use const JSON_BIGINT_AS_STRING;
use const JSON_THROW_ON_ERROR;

/**
 * The `json_schema` assertion (1.27.0, spec 004 FR-TEST-002): a self-contained validator of the JSON Schema
 * (draft 2020-12) validation vocabulary, with no dependency and nothing ever loaded from outside the schema.
 *
 * Supported keywords: `type`, `enum`, `const`, `properties`, `required`, `additionalProperties`, `patternProperties`,
 * `propertyNames`, `minProperties`, `maxProperties`, `items`, `prefixItems`, `contains`, `minItems`, `maxItems`,
 * `uniqueItems`, `minLength`, `maxLength`, `pattern`, `minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum`,
 * `multipleOf`, `allOf`, `anyOf`, `oneOf`, `not`, `if` / `then` / `else`, `dependentRequired`, and `$ref` to a
 * fragment of the schema itself (`#`, `#/$defs/…`, `#/definitions/…`). Annotations are accepted and ignored (`title`,
 * `description`, `$schema`, `$id`, `$comment`, `$defs`, `definitions`, `examples`, `default`, `format`, `deprecated`,
 * `readOnly`, `writeOnly`). Any other keyword, and a `$ref` that is not a fragment, is refused when the assertion is
 * saved (and again before each evaluation), so a schema never silently checks less than it says.
 *
 * Limits: schemas of at most {@see self::MAX_SCHEMA_BYTES}, documents and schemas parsed to a depth of
 * {@see self::MAX_DEPTH}, `$ref` chains of at most {@see self::MAX_REF_DEPTH}, at most {@see self::MAX_STEPS} schema
 * checks per evaluation (`schema_too_complex` beyond; every object member, `patternProperties` test, `enum` candidate and
 * `uniqueItems` comparison counts as one since 1.27.1) and the caller's {@see EvaluationDeadline}. Patterns go through
 * {@see Pattern}. Stateless.
 */
final class JsonSchemaCheck
{
    public const MAX_SCHEMA_BYTES = 65_536;

    public const MAX_DEPTH = 128;

    public const MAX_REF_DEPTH = 32;

    public const MAX_STEPS = 100_000;

    private const ANNOTATIONS = ['title', 'description', '$schema', '$id', '$comment', '$defs', 'definitions', 'examples', 'default', 'format', 'deprecated', 'readOnly', 'writeOnly', '$anchor'];

    private const KEYWORDS = [
        'type', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'patternProperties', 'propertyNames',
        'minProperties', 'maxProperties', 'items', 'prefixItems', 'contains', 'minItems', 'maxItems', 'uniqueItems',
        'minLength', 'maxLength', 'pattern', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentRequired', '$ref',
    ];

    /** Keywords whose value is a schema. */
    private const SCHEMA_KEYWORDS = ['additionalProperties', 'propertyNames', 'items', 'contains', 'not', 'if', 'then', 'else'];

    /** Keywords whose value is a map of schemas. */
    private const SCHEMA_MAP_KEYWORDS = ['properties', 'patternProperties', '$defs', 'definitions'];

    /** Keywords whose value is a list of schemas. */
    private const SCHEMA_LIST_KEYWORDS = ['prefixItems', 'allOf', 'anyOf', 'oneOf'];

    private const TYPES = ['null', 'boolean', 'object', 'array', 'number', 'integer', 'string'];

    /**
     * Null when `$schema` is a usable schema, else the error code (`schema_invalid`, `schema_ref`,
     * `schema_unsupported`).
     */
    public static function schemaError(string $schema): ?string
    {
        if (strlen($schema) > self::MAX_SCHEMA_BYTES) {
            return 'schema_invalid';
        }
        try {
            $decoded = json_decode($schema, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'schema_invalid';
        }

        return self::check($decoded, $decoded);
    }

    /**
     * Validates `$body` against `$schema`: null when valid, else `[code, detail]` (`not_json`, `schema_invalid`,
     * `schema_ref`, `schema_unsupported`, `schema_too_complex`, or `schema_mismatch` with the JSON pointer of the
     * first failing value and the keyword).
     *
     * @return array{0: string, 1: string|null}|null
     */
    public static function validate(string $schema, string $body, ?EvaluationDeadline $deadline = null): ?array
    {
        $deadline ??= EvaluationDeadline::none();
        $error = self::schemaError($schema);
        if ($error !== null) {
            return [$error, null];
        }
        try {
            $data = json_decode($body, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return ['not_json', null];
        }

        /** @var array<string, mixed>|bool $root */
        $root  = json_decode($schema, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        $steps = 0;
        try {
            $failure = self::validateValue($data, $root, $root, '', $steps, 0, $deadline);
        } catch (LengthException) {
            return ['schema_too_complex', null];
        }

        return $failure === null ? null : ['schema_mismatch', $failure];
    }

    /**
     * Whether a decoded schema (and everything under it) only uses the supported keywords and local `$ref`s.
     *
     * @param array<mixed>|bool $root
     */
    private static function check(mixed $node, mixed $root): ?string
    {
        if (is_bool($node)) {
            return null;
        }
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            return 'schema_invalid';
        }
        foreach ($node as $keyword => $value) {
            $keyword = (string) $keyword;
            if (in_array($keyword, self::ANNOTATIONS, true) && !in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                continue;
            }
            if (!in_array($keyword, self::KEYWORDS, true) && !in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                return 'schema_unsupported';
            }
            $error = match (true) {
                $keyword === '$ref'                                                                                            => is_string($value) && str_starts_with($value, '#') ? (self::resolve($root, $value) === null ? 'schema_ref' : null) : 'schema_ref',
                in_array($keyword, self::SCHEMA_KEYWORDS, true)                                                                => self::check($value, $root),
                in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)                                                            => self::checkMap($value, $root, $keyword === 'patternProperties'),
                in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true)                                                           => self::checkList($value, $root),
                $keyword === 'pattern'                                                                                         => is_string($value) && Pattern::isValid($value) ? null : 'schema_invalid',
                $keyword === 'type'                                                                                            => self::checkType($value),
                $keyword === 'required'                                                                                        => self::stringList($value) ? null : 'schema_invalid',
                $keyword === 'enum'                                                                                            => is_array($value) && array_is_list($value) ? null : 'schema_invalid',
                $keyword === 'dependentRequired'                                                                               => self::checkDependentRequired($value),
                in_array($keyword, ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'], true)         => is_int($value) || is_float($value) ? null : 'schema_invalid',
                in_array($keyword, ['minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties'], true) => is_int($value) && $value >= 0 ? null : 'schema_invalid',
                $keyword === 'uniqueItems'                                                                                     => is_bool($value) ? null : 'schema_invalid',
                default                                                                                                        => null, // const: any value
            };
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function checkMap(mixed $value, mixed $root, bool $patternKeys): ?string
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return 'schema_invalid';
        }
        foreach ($value as $name => $schema) {
            if ($patternKeys && !Pattern::isValid((string) $name)) {
                return 'schema_invalid';
            }
            $error = self::check($schema, $root);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function checkList(mixed $value, mixed $root): ?string
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return 'schema_invalid';
        }
        foreach ($value as $schema) {
            $error = self::check($schema, $root);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function checkType(mixed $value): ?string
    {
        $types = is_string($value) ? [$value] : $value;
        if (!is_array($types) || $types === [] || !array_is_list($types)) {
            return 'schema_invalid';
        }
        foreach ($types as $type) {
            if (!in_array($type, self::TYPES, true)) {
                return 'schema_invalid';
            }
        }

        return null;
    }

    private static function checkDependentRequired(mixed $value): ?string
    {
        if (!is_array($value)) {
            return 'schema_invalid';
        }
        foreach ($value as $names) {
            if (!self::stringList($names)) {
                return 'schema_invalid';
            }
        }

        return null;
    }

    private static function stringList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The schema a local `$ref` (`#`, `#/a/b`, with `~0` / `~1` and %-escapes) points at, null when it points nowhere.
     */
    private static function resolve(mixed $root, string $ref): mixed
    {
        if ($ref === '#') {
            return $root;
        }
        if (!str_starts_with($ref, '#/')) {
            return null;
        }
        $node = $root;
        foreach (explode('/', substr($ref, 2)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
            if (!is_array($node) || !array_key_exists($token, $node)) {
                return null;
            }
            $node = $node[$token];
        }

        return is_array($node) || is_bool($node) ? $node : null;
    }

    /**
     * The first failure of `$data` against `$schema` (`<pointer>: <keyword>`), null when it is valid.
     *
     * @throws LengthException past {@see self::MAX_STEPS} checks, {@see self::MAX_REF_DEPTH} nested `$ref`s or the deadline
     */
    private static function validateValue(mixed $data, mixed $schema, mixed $root, string $pointer, int &$steps, int $refDepth, EvaluationDeadline $deadline): ?string
    {
        if ($refDepth > self::MAX_REF_DEPTH) {
            throw new LengthException('schema_too_complex');
        }
        self::step($steps, $deadline);
        if ($schema === true || $schema === []) {
            return null;
        }
        if ($schema === false) {
            return self::fail($pointer, 'false');
        }
        /** @var array<string, mixed> $schema */
        if (isset($schema['$ref'])) {
            $failure = self::validateValue($data, self::resolve($root, (string) $schema['$ref']), $root, $pointer, $steps, $refDepth + 1, $deadline);
            if ($failure !== null) {
                return $failure;
            }
        }

        if (array_key_exists('type', $schema) && !self::matchesType($data, $schema['type'])) {
            return self::fail($pointer, 'type');
        }
        if (array_key_exists('enum', $schema) && is_array($schema['enum']) && !self::inEnum($data, $schema['enum'], $steps, $deadline)) {
            return self::fail($pointer, 'enum');
        }
        if (array_key_exists('const', $schema) && !self::equal($data, $schema['const'])) {
            return self::fail($pointer, 'const');
        }

        $failure = match (true) {
            is_string($data)                 => self::validateString($data, $schema, $pointer),
            is_int($data) || is_float($data) => self::validateNumber($data, $schema, $pointer),
            $data instanceof stdClass        => self::validateObject($data, $schema, $root, $pointer, $steps, $refDepth, $deadline),
            is_array($data)                  => self::validateArray(array_values($data), $schema, $root, $pointer, $steps, $refDepth, $deadline),
            default                          => null,
        };
        if ($failure !== null) {
            return $failure;
        }

        return self::validateCombinators($data, $schema, $root, $pointer, $steps, $refDepth, $deadline);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function validateString(string $data, array $schema, string $pointer): ?string
    {
        $length = mb_strlen($data);
        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            return self::fail($pointer, 'minLength');
        }
        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            return self::fail($pointer, 'maxLength');
        }
        if (isset($schema['pattern']) && is_string($schema['pattern']) && Pattern::matches($schema['pattern'], $data) !== true) {
            return self::fail($pointer, 'pattern');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function validateNumber(int|float $data, array $schema, string $pointer): ?string
    {
        $checks = [
            'minimum'          => static fn (float $limit): bool => $data >= $limit,
            'maximum'          => static fn (float $limit): bool => $data <= $limit,
            'exclusiveMinimum' => static fn (float $limit): bool => $data > $limit,
            'exclusiveMaximum' => static fn (float $limit): bool => $data < $limit,
            'multipleOf'       => static fn (float $limit): bool => $limit > 0 && abs(fmod((float) $data, $limit)) < 1e-9,
        ];
        foreach ($checks as $keyword => $check) {
            if (isset($schema[$keyword]) && is_numeric($schema[$keyword]) && !$check((float) $schema[$keyword])) {
                return self::fail($pointer, $keyword);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function validateObject(stdClass $data, array $schema, mixed $root, string $pointer, int &$steps, int $refDepth, EvaluationDeadline $deadline): ?string
    {
        $members = get_object_vars($data);
        if (isset($schema['minProperties']) && count($members) < $schema['minProperties']) {
            return self::fail($pointer, 'minProperties');
        }
        if (isset($schema['maxProperties']) && count($members) > $schema['maxProperties']) {
            return self::fail($pointer, 'maxProperties');
        }
        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (!array_key_exists((string) $name, $members)) {
                return self::fail($pointer . '/' . self::escape((string) $name), 'required');
            }
        }
        foreach (is_array($schema['dependentRequired'] ?? null) ? $schema['dependentRequired'] : [] as $name => $needed) {
            if (array_key_exists((string) $name, $members)) {
                foreach (is_array($needed) ? $needed : [] as $other) {
                    if (!array_key_exists((string) $other, $members)) {
                        return self::fail($pointer . '/' . self::escape((string) $other), 'dependentRequired');
                    }
                }
            }
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $patterns   = is_array($schema['patternProperties'] ?? null) ? $schema['patternProperties'] : [];
        foreach ($members as $name => $value) {
            // 1.27.1 (audit ZIC-1): every member and every patternProperties test counts against the budget.
            self::step($steps, $deadline);
            $name  = (string) $name;
            $path  = $pointer . '/' . self::escape($name);
            $known = false;
            if (array_key_exists($name, $properties)) {
                $known   = true;
                $failure = self::validateValue($value, $properties[$name], $root, $path, $steps, $refDepth, $deadline);
                if ($failure !== null) {
                    return $failure;
                }
            }
            foreach ($patterns as $pattern => $patternSchema) {
                self::step($steps, $deadline);
                if (Pattern::matches((string) $pattern, $name) === true) {
                    $known   = true;
                    $failure = self::validateValue($value, $patternSchema, $root, $path, $steps, $refDepth, $deadline);
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
            if (!$known && array_key_exists('additionalProperties', $schema)) {
                $failure = self::validateValue($value, $schema['additionalProperties'], $root, $path, $steps, $refDepth, $deadline);
                if ($failure !== null) {
                    return $failure;
                }
            }
            if (array_key_exists('propertyNames', $schema) && self::validateValue($name, $schema['propertyNames'], $root, $path, $steps, $refDepth, $deadline) !== null) {
                return self::fail($path, 'propertyNames');
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $data
     * @param array<string, mixed> $schema
     */
    private static function validateArray(array $data, array $schema, mixed $root, string $pointer, int &$steps, int $refDepth, EvaluationDeadline $deadline): ?string
    {
        if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
            return self::fail($pointer, 'minItems');
        }
        if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
            return self::fail($pointer, 'maxItems');
        }
        if (($schema['uniqueItems'] ?? false) === true) {
            foreach ($data as $i => $item) {
                for ($j = $i + 1, $n = count($data); $j < $n; ++$j) {
                    self::step($steps, $deadline);
                    if (self::equal($item, $data[$j])) {
                        return self::fail($pointer, 'uniqueItems');
                    }
                }
            }
        }

        $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
        foreach ($data as $index => $item) {
            $itemSchema = $prefix[$index] ?? ($schema['items'] ?? true);
            $failure    = self::validateValue($item, $itemSchema, $root, $pointer . '/' . $index, $steps, $refDepth, $deadline);
            if ($failure !== null) {
                return $failure;
            }
        }
        if (array_key_exists('contains', $schema)) {
            foreach ($data as $index => $item) {
                if (self::validateValue($item, $schema['contains'], $root, $pointer . '/' . $index, $steps, $refDepth, $deadline) === null) {
                    return null;
                }
            }

            return self::fail($pointer, 'contains');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function validateCombinators(mixed $data, array $schema, mixed $root, string $pointer, int &$steps, int $refDepth, EvaluationDeadline $deadline): ?string
    {
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $sub) {
            $failure = self::validateValue($data, $sub, $root, $pointer, $steps, $refDepth, $deadline);
            if ($failure !== null) {
                return $failure;
            }
        }
        if (is_array($schema['anyOf'] ?? null)) {
            $any = false;
            foreach ($schema['anyOf'] as $sub) {
                if (self::validateValue($data, $sub, $root, $pointer, $steps, $refDepth, $deadline) === null) {
                    $any = true;

                    break;
                }
            }
            if (!$any) {
                return self::fail($pointer, 'anyOf');
            }
        }
        if (is_array($schema['oneOf'] ?? null)) {
            $matches = 0;
            foreach ($schema['oneOf'] as $sub) {
                if (self::validateValue($data, $sub, $root, $pointer, $steps, $refDepth, $deadline) === null) {
                    ++$matches;
                }
            }
            if ($matches !== 1) {
                return self::fail($pointer, 'oneOf');
            }
        }
        if (array_key_exists('not', $schema) && self::validateValue($data, $schema['not'], $root, $pointer, $steps, $refDepth, $deadline) === null) {
            return self::fail($pointer, 'not');
        }
        if (array_key_exists('if', $schema)) {
            $branch = self::validateValue($data, $schema['if'], $root, $pointer, $steps, $refDepth, $deadline) === null ? 'then' : 'else';
            if (array_key_exists($branch, $schema)) {
                return self::validateValue($data, $schema[$branch], $root, $pointer, $steps, $refDepth, $deadline);
            }
        }

        return null;
    }

    private static function matchesType(mixed $data, mixed $type): bool
    {
        foreach (is_array($type) ? $type : [$type] as $candidate) {
            $matches = match ($candidate) {
                'null'    => $data === null,
                'boolean' => is_bool($data),
                'object'  => $data instanceof stdClass,
                'array'   => is_array($data),
                'string'  => is_string($data),
                'number'  => is_int($data) || is_float($data),
                'integer' => is_int($data) || (is_float($data) && $data === (float) (int) $data),
                // Type names were checked when the schema was validated.
                default => false, // @codeCoverageIgnore
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $enum
     */
    private static function inEnum(mixed $data, array $enum, int &$steps, EvaluationDeadline $deadline): bool
    {
        $normalised = self::normalise($data);
        foreach ($enum as $candidate) {
            self::step($steps, $deadline);
            if ($normalised === self::normalise($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One unit of work: past {@see self::MAX_STEPS} or the evaluation deadline the check stops (`schema_too_complex`).
     *
     * @throws LengthException
     */
    private static function step(int &$steps, EvaluationDeadline $deadline): void
    {
        if (++$steps > self::MAX_STEPS) {
            throw new LengthException('schema_too_complex');
        }
        $deadline->check();
    }

    /**
     * JSON equality of a document value (objects as stdClass) and a schema value (objects as arrays).
     */
    private static function equal(mixed $a, mixed $b): bool
    {
        return self::normalise($a) === self::normalise($b);
    }

    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_float($value) && $value === (float) (int) $value) {
            return (int) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $normalised = [];
        foreach ($value as $key => $item) {
            $normalised[$key] = self::normalise($item);
        }
        if (!array_is_list($normalised)) {
            ksort($normalised);
        }

        return $normalised;
    }

    private static function escape(string $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    private static function fail(string $pointer, string $keyword): string
    {
        return sprintf('%s: %s', $pointer === '' ? '/' : $pointer, $keyword);
    }
}
