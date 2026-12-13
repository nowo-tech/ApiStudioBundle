<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use Nowo\ApiStudioBundle\Assertion\Pattern;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class PatternTest extends TestCase
{
    public function testPatterns(): void
    {
        self::assertTrue(Pattern::isValid('^v\d+$'));
        self::assertTrue(Pattern::isValid('a~b'), 'the delimiter is escaped');
        self::assertFalse(Pattern::isValid('('));
        self::assertFalse(Pattern::isValid(str_repeat('a', Pattern::MAX_LENGTH + 1)));

        self::assertTrue(Pattern::matches('^v\d+$', 'v12'));
        self::assertTrue(Pattern::matches('a~b', 'xa~by'));
        self::assertFalse(Pattern::matches('^v\d+$', 'w12'));
        self::assertNull(Pattern::matches('(', 'x'));
        self::assertNull(Pattern::matches(str_repeat('a', Pattern::MAX_LENGTH + 1), 'a'));
        // Invalid UTF-8 subject: a PCRE error, never a match.
        self::assertNull(Pattern::matches('a', "\xff"));
    }
}
