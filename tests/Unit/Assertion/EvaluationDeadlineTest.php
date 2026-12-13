<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use LengthException;
use Nowo\ApiStudioBundle\Assertion\EvaluationDeadline;
use Nowo\ApiStudioBundle\Assertion\EvaluationTooComplexException;
use PHPUnit\Framework\TestCase;

use function usleep;

/**
 * 1.28.0 (audit ZIC-1): the wall-clock budget of one assertion evaluation.
 */
final class EvaluationDeadlineTest extends TestCase
{
    public function testNoDeadlineNeverExpires(): void
    {
        foreach ([EvaluationDeadline::none(), EvaluationDeadline::in(0), EvaluationDeadline::in(-5)] as $deadline) {
            usleep(1_000);
            self::assertFalse($deadline->expired());
            $deadline->check();
        }
        self::assertFalse(EvaluationDeadline::in(60_000)->expired());
    }

    public function testAPassedDeadlineStops(): void
    {
        $deadline = EvaluationDeadline::in(1);
        usleep(3_000);
        self::assertTrue($deadline->expired());

        try {
            $deadline->check();
            self::fail('a passed deadline stops');
        } catch (LengthException $e) {
            // Callers of 1.27.0 that catch the node / step limits catch it too.
            self::assertInstanceOf(EvaluationTooComplexException::class, $e);
            self::assertSame('too_complex', $e->getMessage());
        }
    }
}
