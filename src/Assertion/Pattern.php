<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use function preg_last_error;
use function preg_match;
use function str_replace;
use function strlen;

use const PREG_NO_ERROR;

/**
 * The `matches` operator (1.27.0): a PCRE pattern written without delimiters (`^v\d+$`), compiled as `~…~u`. A pattern
 * that does not compile, is longer than {@see self::MAX_LENGTH} or hits the PCRE backtrack / recursion limits never
 * matches (and never raises a PHP warning). Stateless.
 */
final class Pattern
{
    public const MAX_LENGTH = 256;

    /**
     * Whether `$pattern` compiles.
     */
    public static function isValid(string $pattern): bool
    {
        return strlen($pattern) <= self::MAX_LENGTH && self::run($pattern, '') !== null;
    }

    /**
     * True / false when it ran, null when the pattern is invalid or a PCRE limit was hit.
     */
    public static function matches(string $pattern, string $subject): ?bool
    {
        return strlen($pattern) > self::MAX_LENGTH ? null : self::run($pattern, $subject);
    }

    private static function run(string $pattern, string $subject): ?bool
    {
        $regex = '~' . str_replace('~', '\~', $pattern) . '~u';
        // A pattern typed by an editor: its compile warning is an answer (null), not an error of the request (no
        // process-wide error handler: FrankenPHP workers keep it).
        $matched = @preg_match($regex, $subject);

        return $matched === false || preg_last_error() !== PREG_NO_ERROR ? null : $matched === 1;
    }
}
