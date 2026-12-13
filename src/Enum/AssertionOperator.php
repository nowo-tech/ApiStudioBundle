<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Enum;

/**
 * How an assertion compares the actual value with the expected one (1.27.0). `matches` takes a PCRE pattern without
 * delimiters; `count_equals` compares the number of matched values / nodes; `valid` is the JSON Schema check.
 */
enum AssertionOperator: string
{
    case Equals      = 'equals';
    case NotEquals   = 'not_equals';
    case Contains    = 'contains';
    case NotContains = 'not_contains';
    case Matches     = 'matches';
    case Exists      = 'exists';
    case NotExists   = 'not_exists';
    case LessThan    = 'less_than';
    case GreaterThan = 'greater_than';
    case CountEquals = 'count_equals';
    case Valid       = 'valid';

    /**
     * Whether the operator compares with an expected value (exists / not_exists / valid without one: the JSON Schema
     * is the expected value of `valid`, see {@see AssertionType::JsonSchema}).
     */
    public function needsExpected(): bool
    {
        return $this !== self::Exists && $this !== self::NotExists;
    }
}
