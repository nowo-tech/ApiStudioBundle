<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use function hrtime;

/**
 * The wall-clock budget of one {@see AssertionEvaluator::evaluate()} call (1.28.0, audit ZIC-1), on the monotonic
 * clock (`hrtime`): checked before each assertion and inside the JSON Schema, JSONPath and XPath loops, so a costly
 * assertion stops with `too_complex` / `schema_too_complex` instead of holding the worker. Immutable, created per
 * evaluation (worker-safe).
 */
final readonly class EvaluationDeadline
{
    private function __construct(
        /** `hrtime(true)` value past which the evaluation stops; null = no deadline. */
        private ?int $at,
    ) {
    }

    /**
     * No deadline (the step and node limits still apply).
     */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * A deadline `$milliseconds` from now; 0 or less = none.
     */
    public static function in(int $milliseconds): self
    {
        return new self($milliseconds > 0 ? (int) hrtime(true) + $milliseconds * 1_000_000 : null);
    }

    public function expired(): bool
    {
        return $this->at !== null && hrtime(true) > $this->at;
    }

    /**
     * @throws EvaluationTooComplexException once the deadline passed
     */
    public function check(): void
    {
        if ($this->expired()) {
            throw new EvaluationTooComplexException();
        }
    }
}
