<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Enum;

use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;

/**
 * State of a collection run (1.27.0, spec 004).
 */
enum RunStatus: string
{
    /** Started, not finished (a run whose process died stays here until the run purge removes it). */
    case Running = 'running';
    /** Every request was sent and every assertion passed. */
    case Passed = 'passed';
    /** At least one request failed or one assertion did not pass. */
    case Failed = 'failed';
    /** The host's run check ({@see ApiRequestRunCheckEvent}) refused a request: the run stopped there. */
    case Denied = 'denied';

    public function isFinished(): bool
    {
        return $this !== self::Running;
    }
}
