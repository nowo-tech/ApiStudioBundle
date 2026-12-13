<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use InvalidArgumentException;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;

use function in_array;
use function is_numeric;
use function preg_match;
use function strlen;
use function trim;

/**
 * Checks an assertion before it is saved (1.27.0, spec 004 US1 scenario 2): the operator fits the type, the target
 * and the expected value are there when needed and parse (JSONPath, XPath, pattern, number, JSON Schema without
 * external references). Answers the translation key (domain NowoApiStudioBundle) of the first problem, null when the
 * assertion is valid. Stateless.
 */
final class AssertionDefinition
{
    public static function error(ApiAssertion $assertion): ?string
    {
        $type     = $assertion->getType();
        $operator = $assertion->getOperator();
        $target   = (string) $assertion->getTarget();
        $expected = $assertion->getExpected();

        if (!in_array($operator, $type->operators(), true)) {
            return 'assertion.error.operator';
        }
        if ($type->hasTarget() && trim($target) === '') {
            return 'assertion.error.target_required';
        }
        if (strlen($target) > ApiAssertion::MAX_TARGET_LENGTH || strlen((string) $expected) > ApiAssertion::MAX_EXPECTED_LENGTH) {
            return 'assertion.error.too_long';
        }
        $targetError = match ($type) {
            AssertionType::Header   => preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $target) === 1 ? null : 'assertion.error.header',
            AssertionType::JsonPath => self::jsonPathError($target),
            AssertionType::XPath    => XmlXPath::isValid($target) ? null : (XmlXPath::isTooComplex($target) ? 'assertion.error.xpath_complex' : 'assertion.error.xpath'),
            default                 => null,
        };
        if ($targetError !== null) {
            return $targetError;
        }
        if ($type === AssertionType::JsonSchema) {
            $schemaError = JsonSchemaCheck::schemaError((string) $expected);

            return $schemaError === null ? null : 'assertion.error.' . $schemaError;
        }
        if (!$operator->needsExpected()) {
            return null;
        }
        if ($expected === null) {
            return 'assertion.error.expected_required';
        }
        if ($operator === AssertionOperator::Matches) {
            return Pattern::isValid($expected) ? null : 'assertion.error.pattern';
        }
        $numeric = in_array($operator, [AssertionOperator::LessThan, AssertionOperator::GreaterThan, AssertionOperator::CountEquals], true)
            || $type === AssertionType::Status;

        return $numeric && !is_numeric(trim($expected)) ? 'assertion.error.number' : null;
    }

    private static function jsonPathError(string $target): ?string
    {
        try {
            JsonPath::parse($target);

            return null;
        } catch (InvalidArgumentException) {
            return 'assertion.error.json_path';
        }
    }
}
