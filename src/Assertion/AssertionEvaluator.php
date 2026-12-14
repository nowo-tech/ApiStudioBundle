<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use InvalidArgumentException;
use JsonException;
use LengthException;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\ApiStudioBundle\Service\HistorySanitizer;

use function array_is_list;
use function count;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function mb_substr;
use function str_contains;
use function strlen;
use function trim;

use const JSON_BIGINT_AS_STRING;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Evaluates the declarative assertions of an endpoint on a masked answer (1.27.0, spec 004 FR-TEST-002). Each result
 * is a plain array (stored as JSON in run results, sent to the console):
 *
 * `{id, type, target, operator, expected, passed, actual, error, detail}` — `expected` and `actual` are excerpts of
 * at most {@see self::EXCERPT_LENGTH} characters with every secret value masked (the JSON Schema itself is not
 * repeated), `error` a stable code when the assertion could not be evaluated (`no_response`, `header_missing`,
 * `no_match`, `not_json`, `not_xml`, `dtd_refused`, `too_large`, `too_many_nodes`, `invalid_expression`,
 * `invalid_pattern`, `not_number`, `schema_invalid`, `schema_ref`, `schema_unsupported`, `schema_mismatch`,
 * `schema_too_complex`, `too_complex`).
 *
 * Bodies above {@see self::MAX_PARSE_BYTES} are not parsed (`too_large`), XPath is not evaluated on a document of more
 * than `runner.assertion_max_xml_nodes` nodes or `runner.assertion_max_xml_bytes` bytes, nor with more than
 * {@see XmlXPath::MAX_NAMESPACES_IN_SCOPE} namespaces in scope on an element (`too_large`, 1.28.0). One call has a wall-clock budget of
 * `runner.assertion_time_limit_ms` (1.28.0, audit ZIC-1, {@see EvaluationDeadline}): checked before each assertion
 * and inside the JSON Schema, JSONPath and XPath loops; past it the assertion in progress and the ones left answer
 * `too_complex` (`schema_too_complex` for a JSON Schema). Stateless (worker-safe): the parsed body and the deadline
 * are held for one call only.
 */
final readonly class AssertionEvaluator
{
    public const EXCERPT_LENGTH = 200;

    /** Largest body parsed for a body, JSONPath, XPath or JSON Schema assertion. */
    public const MAX_PARSE_BYTES = 2_097_152;

    /** Default wall-clock budget of one evaluation (`runner.assertion_time_limit_ms`). */
    public const DEFAULT_TIME_LIMIT_MS = 2_000;

    public function __construct(
        private HistorySanitizer $sanitizer = new HistorySanitizer(),
        /** Wall-clock budget of one {@see self::evaluate()} call in milliseconds (1.28.0); 0 = none. */
        private int $timeLimitMs = self::DEFAULT_TIME_LIMIT_MS,
        /** Largest XML document an XPath assertion is evaluated on, in nodes (1.28.0, audit ZIH-1). */
        private int $maxXmlNodes = XmlXPath::DEFAULT_MAX_DOCUMENT_NODES,
        /** Most bytes of text, attribute, comment and PI values of an XML document an XPath assertion is evaluated on (1.28.0, audit ZIH-8). */
        private int $maxXmlBytes = XmlXPath::DEFAULT_MAX_DOCUMENT_BYTES,
    ) {
    }

    /**
     * @param iterable<ApiAssertion> $assertions
     * @param list<string> $secretValues masked again in every excerpt
     *
     * @return list<array<string, mixed>>
     */
    public function evaluate(iterable $assertions, AssertionResponse $response, array $secretValues = []): array
    {
        $parsed   = new ParsedBody($response->body);
        $deadline = EvaluationDeadline::in($this->timeLimitMs);
        $results  = [];
        foreach ($assertions as $assertion) {
            [$passed, $actual, $error, $detail] = match (true) {
                !$response->answered => [false, null, 'no_response', null],
                $deadline->expired() => [false, null, 'too_complex', null],
                default              => $this->check($assertion, $response, $parsed, $deadline),
            };

            $expected  = $assertion->getType() === AssertionType::JsonSchema ? null : $assertion->getExpected();
            $results[] = [
                'id'       => $assertion->getId(),
                'type'     => $assertion->getType()->value,
                'target'   => $assertion->getTarget(),
                'operator' => $assertion->getOperator()->value,
                'expected' => $this->excerpt($expected, $secretValues),
                'passed'   => $passed,
                'actual'   => $this->excerpt($actual, $secretValues),
                'error'    => $error,
                'detail'   => $this->excerpt($detail, $secretValues),
            ];
        }

        return $results;
    }

    /**
     * Counts of passed and failed results.
     *
     * @param list<array<string, mixed>> $results
     *
     * @return array{0: int, 1: int}
     */
    public static function counts(array $results): array
    {
        $passed = 0;
        foreach ($results as $result) {
            if (($result['passed'] ?? false) === true) {
                ++$passed;
            }
        }

        return [$passed, count($results) - $passed];
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null} passed, actual, error, detail
     */
    private function check(ApiAssertion $assertion, AssertionResponse $response, ParsedBody $parsed, EvaluationDeadline $deadline): array
    {
        $operator = $assertion->getOperator();
        $expected = $assertion->getExpected();
        $target   = (string) $assertion->getTarget();

        switch ($assertion->getType()) {
            case AssertionType::Status:
                return self::compare($operator, (string) $response->status, $expected);
            case AssertionType::ResponseTime:
                return self::compare($operator, (string) $response->durationMs, $expected);
            case AssertionType::Header:
                $value = $response->header($target);

                return self::values($operator, $value === null ? [] : [$value], $expected, 'header_missing');
            case AssertionType::Body:
                $body = (string) $response->body;
                if (strlen($body) > self::MAX_PARSE_BYTES) {
                    return [false, null, 'too_large', null];
                }

                return self::compare($operator, $body, $expected);
            case AssertionType::JsonSchema:
                if (strlen((string) $response->body) > self::MAX_PARSE_BYTES) {
                    return [false, null, 'too_large', null];
                }
                $failure = JsonSchemaCheck::validate((string) $expected, (string) $response->body, $deadline);

                return $failure === null ? [true, null, null, null] : [false, null, $failure[0], $failure[1]];
            case AssertionType::JsonPath:
                return $this->jsonPath($operator, $target, $expected, $parsed, $deadline);
            default: // AssertionType::XPath
                return $this->xpath($operator, $target, $expected, $parsed, $deadline);
        }
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private function jsonPath(AssertionOperator $operator, string $target, ?string $expected, ParsedBody $parsed, EvaluationDeadline $deadline): array
    {
        $document = $parsed->json();
        if ($document instanceof ParseFailure) {
            return [false, null, $document->code, null];
        }
        try {
            $values = JsonPath::select($document->value, $target, $deadline);
        } catch (EvaluationTooComplexException) {
            return [false, null, 'too_complex', null];
        } catch (LengthException) {
            return [false, null, 'too_many_nodes', null];
        } catch (InvalidArgumentException) {
            return [false, null, 'invalid_expression', null];
        }
        // `count_equals` on one selected array counts its items (`$.items` and `$.items[*]` count the same).
        if ($operator === AssertionOperator::CountEquals && count($values) === 1 && is_array($values[0])) {
            return self::compareCount(count($values[0]), $expected);
        }

        return self::values($operator, $values, $expected, 'no_match');
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private function xpath(AssertionOperator $operator, string $target, ?string $expected, ParsedBody $parsed, EvaluationDeadline $deadline): array
    {
        $document = $parsed->xml();
        if ($document instanceof ParseFailure) {
            return [false, null, $document->code, null];
        }
        try {
            $values = XmlXPath::evaluate($document, $target, false, $deadline, $this->maxXmlNodes, $this->maxXmlBytes);
        } catch (EvaluationTooComplexException) {
            return [false, null, 'too_complex', null];
        } catch (LengthException) {
            return [false, null, 'too_many_nodes', null];
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage();

            return [false, null, $code === 'too_complex' || $code === 'too_large' ? $code : 'invalid_expression', null];
        }

        return self::values($operator, $values, $expected, 'no_match');
    }

    /**
     * An operator on a list of selected values: existence and count on the list, the others on its first value.
     *
     * @param list<mixed> $values
     *
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private static function values(AssertionOperator $operator, array $values, ?string $expected, string $missing): array
    {
        if ($operator === AssertionOperator::Exists || $operator === AssertionOperator::NotExists) {
            $found = $values !== [];

            return [$found === ($operator === AssertionOperator::Exists), $found ? self::stringify($values[0]) : null, null, null];
        }
        if ($operator === AssertionOperator::CountEquals) {
            return self::compareCount(count($values), $expected);
        }
        if ($values === []) {
            return [false, null, $missing, null];
        }

        $first  = $values[0];
        $result = self::compare($operator, self::stringify($first), $expected);
        // `equals` of a JSON object / array: compared as JSON values, not as text.
        if (!$result[0] && $result[2] === null && is_array($first) && ($operator === AssertionOperator::Equals || $operator === AssertionOperator::NotEquals)) {
            $same = self::jsonEquals($first, (string) $expected);

            return [$operator === AssertionOperator::Equals ? $same : !$same, $result[1], null, null];
        }

        return $result;
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private static function compareCount(int $count, ?string $expected): array
    {
        $want = trim((string) $expected);
        if (!is_numeric($want)) {
            return [false, (string) $count, 'not_number', null];
        }

        return [$count === (int) $want, (string) $count, null, null];
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private static function compare(AssertionOperator $operator, string $actual, ?string $expected): array
    {
        $want = (string) $expected;

        return match ($operator) {
            AssertionOperator::Equals                                   => [$actual === $want, $actual, null, null],
            AssertionOperator::NotEquals                                => [$actual !== $want, $actual, null, null],
            AssertionOperator::Contains                                 => [str_contains($actual, $want), $actual, null, null],
            AssertionOperator::NotContains                              => [!str_contains($actual, $want), $actual, null, null],
            AssertionOperator::Matches                                  => self::matches($actual, $want),
            AssertionOperator::LessThan, AssertionOperator::GreaterThan => self::compareNumbers($operator, $actual, $want),
            // Not offered for scalars by AssertionType::operators(); a hand-written row fails.
            default => [false, $actual, 'invalid_expression', null],
        };
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private static function matches(string $actual, string $pattern): array
    {
        $matched = Pattern::matches($pattern, $actual);

        return $matched === null ? [false, $actual, 'invalid_pattern', null] : [$matched, $actual, null, null];
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string|null, 3: string|null}
     */
    private static function compareNumbers(AssertionOperator $operator, string $actual, string $expected): array
    {
        $expected = trim($expected);
        if (!is_numeric($actual) || !is_numeric($expected)) {
            return [false, $actual, 'not_number', null];
        }
        $passed = $operator === AssertionOperator::LessThan ? (float) $actual < (float) $expected : (float) $actual > (float) $expected;

        return [$passed, $actual, null, null];
    }

    /**
     * @param array<mixed> $actual
     */
    private static function jsonEquals(array $actual, string $expected): bool
    {
        try {
            $decoded = json_decode($expected, true, JsonSchemaCheck::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return false;
        }

        return is_array($decoded) && array_is_list($decoded) === array_is_list($actual) && $decoded == $actual;
    }

    /**
     * A JSON value as text: strings as they are, `true` / `false` / `null`, numbers, arrays as compact JSON.
     */
    private static function stringify(mixed $value): string
    {
        return match (true) {
            is_string($value)                => $value,
            is_bool($value)                  => $value ? 'true' : 'false',
            $value === null                  => 'null',
            is_int($value), is_float($value) => (string) $value,
            default                          => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * @param list<string> $secretValues
     */
    private function excerpt(?string $value, array $secretValues): ?string
    {
        if ($value === null) {
            return null;
        }
        $masked = (string) $this->sanitizer->maskValues($value, $secretValues);

        return mb_substr($masked, 0, self::EXCERPT_LENGTH) . (mb_strlen($masked) > self::EXCERPT_LENGTH ? '…' : '');
    }
}
