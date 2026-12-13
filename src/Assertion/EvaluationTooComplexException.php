<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use LengthException;

/**
 * An assertion stopped at the evaluation deadline ({@see EvaluationDeadline}) or a complexity cap (1.27.1, audit
 * ZIC-1): reported as `too_complex` (`schema_too_complex` for a JSON Schema). A {@see LengthException}, so callers of
 * 1.27.0 that catch the node / step limits also catch it.
 */
final class EvaluationTooComplexException extends LengthException
{
    public function __construct()
    {
        parent::__construct('too_complex');
    }
}
