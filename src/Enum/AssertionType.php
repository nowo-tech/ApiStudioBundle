<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Enum;

/**
 * What a declarative assertion of an endpoint looks at (1.27.0, spec 004 FR-TEST-001). The operators each type accepts
 * are {@see self::operators()}; the target is the header name, the JSONPath or the XPath expression (null for the
 * others).
 */
enum AssertionType: string
{
    /** The response status code. */
    case Status = 'status';
    /** A response header (target: its name, case-insensitive). */
    case Header = 'header';
    /** The response body as text. */
    case Body = 'body';
    /** Values of a JSON body selected by a JSONPath expression (target). */
    case JsonPath = 'json_path';
    /** Nodes of an XML / SOAP body selected by an XPath 1.0 expression (target). */
    case XPath = 'xpath';
    /** The JSON body validated against a JSON Schema (expected: the schema, a subset of draft 2020-12). */
    case JsonSchema = 'json_schema';
    /** The response time in milliseconds. */
    case ResponseTime = 'response_time';

    /**
     * Operators this type accepts, in the order the form lists them.
     *
     * @return list<AssertionOperator>
     */
    public function operators(): array
    {
        return match ($this) {
            self::Status       => [AssertionOperator::Equals, AssertionOperator::NotEquals, AssertionOperator::LessThan, AssertionOperator::GreaterThan],
            self::Header       => [AssertionOperator::Exists, AssertionOperator::NotExists, AssertionOperator::Equals, AssertionOperator::NotEquals, AssertionOperator::Contains, AssertionOperator::Matches],
            self::Body         => [AssertionOperator::Contains, AssertionOperator::NotContains, AssertionOperator::Matches, AssertionOperator::Equals],
            self::JsonPath     => [AssertionOperator::Exists, AssertionOperator::NotExists, AssertionOperator::Equals, AssertionOperator::NotEquals, AssertionOperator::Contains, AssertionOperator::Matches, AssertionOperator::CountEquals, AssertionOperator::LessThan, AssertionOperator::GreaterThan],
            self::XPath        => [AssertionOperator::Exists, AssertionOperator::NotExists, AssertionOperator::Equals, AssertionOperator::NotEquals, AssertionOperator::Contains, AssertionOperator::Matches, AssertionOperator::CountEquals],
            self::JsonSchema   => [AssertionOperator::Valid],
            self::ResponseTime => [AssertionOperator::LessThan],
        };
    }

    /**
     * Whether the type reads a target (header name, JSONPath, XPath).
     */
    public function hasTarget(): bool
    {
        return $this === self::Header || $this === self::JsonPath || $this === self::XPath;
    }
}
