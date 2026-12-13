<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use InvalidArgumentException;
use LengthException;

use function array_is_list;
use function array_key_exists;
use function array_keys;
use function count;
use function ctype_digit;
use function is_array;
use function preg_match;
use function preg_replace;
use function strlen;
use function substr;

/**
 * A small JSONPath evaluator (1.27.0, spec 004 FR-TEST-002) over a decoded JSON document (`json_decode(…, true)`):
 *
 * - `$` the root; `.name` / `['name']` / `["name"]` a member; `[n]` an index (negative from the end);
 * - `.*` / `[*]` every member or element; `..name` / `..*` recursive descent.
 *
 * No filters, slices, unions or script expressions (nothing is evaluated). Limits: expressions of at most
 * {@see self::MAX_LENGTH} characters, at most {@see self::MAX_NODES} nodes visited per evaluation (a recursive descent
 * over a huge document stops with {@see LengthException}), and the caller's {@see EvaluationDeadline} (1.27.1, checked per
 * segment and per descended container). Stateless.
 */
final class JsonPath
{
    public const MAX_LENGTH = 256;

    public const MAX_NODES = 10_000;

    /**
     * Parses `$expression` into its segments.
     *
     * @throws InvalidArgumentException when the expression is not supported
     *
     * @return list<array{0: string, 1: int|string|null}> `['member', name]`, `['index', n]`, `['all', null]`,
     *                                                    `['deep', name|null]`
     */
    public static function parse(string $expression): array
    {
        $length = strlen($expression);
        if ($length === 0 || $length > self::MAX_LENGTH || $expression[0] !== '$') {
            throw new InvalidArgumentException('A JSONPath starts with $ and has at most 256 characters.');
        }

        $segments = [];
        $offset   = 1;
        while ($offset < $length) {
            $rest = substr($expression, $offset);
            if (preg_match('/^\.\.(\*|[^.\[\]\s]+)/u', $rest, $m) === 1) {
                $segments[] = ['deep', $m[1] === '*' ? null : $m[1]];
            } elseif (preg_match('/^\.(\*|[^.\[\]\s]+)/u', $rest, $m) === 1) {
                $segments[] = $m[1] === '*' ? ['all', null] : ['member', $m[1]];
            } elseif (preg_match('/^\[\s*(\*|-?\d+|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*\]/u', $rest, $m) === 1) {
                $token      = $m[1];
                $segments[] = match (true) {
                    $token === '*'                          => ['all', null],
                    $token[0] === '\'' || $token[0] === '"' => ['member', self::unquote($token)],
                    default                                 => ['index', (int) $token],
                };
            } else {
                throw new InvalidArgumentException('Unsupported JSONPath syntax.');
            }
            $offset += strlen($m[0]);
        }

        return $segments;
    }

    /**
     * The values `$expression` selects in `$document`, in document order.
     *
     * @throws InvalidArgumentException when the expression is not supported
     * @throws LengthException when more than {@see self::MAX_NODES} nodes would be visited, or past `$deadline`
     *                         ({@see EvaluationTooComplexException})
     *
     * @return list<mixed>
     */
    public static function select(mixed $document, string $expression, ?EvaluationDeadline $deadline = null): array
    {
        $deadline ??= EvaluationDeadline::none();
        $nodes   = [$document];
        $visited = 0;
        foreach (self::parse($expression) as [$kind, $key]) {
            $deadline->check();
            $next = [];
            foreach ($nodes as $node) {
                if ($kind === 'deep') {
                    self::descend($node, $key, $next, $visited, $deadline);

                    continue;
                }
                if (!is_array($node)) {
                    continue;
                }
                if ($kind === 'all') {
                    foreach ($node as $child) {
                        $next[] = $child;
                    }
                } elseif ($kind === 'index') {
                    $index = (int) $key;
                    if (array_is_list($node)) {
                        $index = $index < 0 ? count($node) + $index : $index;
                        if ($index >= 0 && $index < count($node)) {
                            $next[] = $node[$index];
                        }
                    }
                } elseif (!array_is_list($node) || ctype_digit((string) $key)) {
                    if (array_key_exists((string) $key, $node)) {
                        $next[] = $node[(string) $key];
                    }
                }
            }
            $visited += count($next);
            if ($visited > self::MAX_NODES) {
                throw new LengthException('The JSONPath selects too many nodes.');
            }
            $nodes = $next;
        }

        return $nodes;
    }

    /**
     * Recursive descent: every value under `$node` (itself included) whose member name is `$name` (every member and
     * element when null).
     *
     * @param list<mixed> $out
     */
    private static function descend(mixed $node, int|string|null $name, array &$out, int &$visited, EvaluationDeadline $deadline): void
    {
        if (!is_array($node)) {
            return;
        }
        $deadline->check();
        foreach (array_keys($node) as $key) {
            if (++$visited > self::MAX_NODES) {
                throw new LengthException('The JSONPath selects too many nodes.');
            }
            if ($name === null || (!array_is_list($node) && (string) $key === (string) $name)) {
                $out[] = $node[$key];
            }
            self::descend($node[$key], $name, $out, $visited, $deadline);
        }
    }

    private static function unquote(string $token): string
    {
        $inner = substr($token, 1, -1);

        return (string) preg_replace('/\\\\(.)/su', '$1', $inner);
    }
}
